<?php declare(strict_types=1);

namespace Local\LaravelNats\Tests\Unit;

use LogicException;
use RuntimeException;
use Basis\Nats\Client;
use Basis\Nats\Message\Msg;
use InvalidArgumentException;
use Basis\Nats\Message\Payload;
use PHPUnit\Framework\TestCase;
use Illuminate\Container\Container;
use Local\LaravelNats\Queue\NatsJob;
use PHPUnit\Framework\Attributes\Test;
use Local\LaravelNats\Queue\NatsQueue;
use PHPUnit\Framework\Attributes\Group;
use Local\LaravelNats\NatsClientFactory;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\CoversClass;

#[Group('NatsQueue')]
#[CoversClass(NatsJob::class)]
#[CoversClass(NatsQueue::class)]
final class NatsQueueTest extends TestCase
{
    #[Test]
    public function reusesPublishIdAfterLostAcknowledgement(): void
    {
        $first = $this->createMock(Client::class);
        $second = $this->createMock(Client::class);
        $this->allowTopology($first);
        $this->allowTopology($second);

        $messageId = null;
        $first->expects(self::once())
            ->method('dispatch')
            ->willReturnCallback(static function (string $subject, Payload $payload) use (&$messageId): void {
                $messageId = $payload->getHeader('Nats-Msg-Id');

                throw new LogicException('Lost PubAck');
            });

        $second->expects(self::once())->method('dispatch')->willReturnCallback(static function (string $subject, Payload $payload) use (&$messageId): Payload {
            self::assertNotNull($messageId);
            self::assertSame($messageId, $payload->getHeader('Nats-Msg-Id'));

            return new Payload('{"stream":"TEST_default","seq":1,"duplicate":true}');
        });

        $first->expects(self::never())->method('disconnect');
        $second->expects(self::never())->method('disconnect');

        $factory = $this->createMock(NatsClientFactory::class);
        $factory->expects(self::exactly(2))->method('make')->willReturnOnConsecutiveCalls($first, $second);

        self::assertSame('job-uuid', $this->queue($factory)->pushRaw('{"uuid":"job-uuid"}'));
    }

    #[Test]
    #[TestWith(['{"error":{"description":"storage full"}}'])]
    #[TestWith(['{"stream":"WRONG","seq":1}'])]
    #[TestWith(['{"stream":"TEST_default","seq":0}'])]
    #[TestWith([''])]
    public function rejectsUnpersistedJobs(string $acknowledgement): void
    {
        $client = $this->createMock(Client::class);
        $this->allowTopology($client);

        $client->method('dispatch')->willReturn(new Payload($acknowledgement));

        $factory = $this->createMock(NatsClientFactory::class);
        $factory->method('make')->willReturn($client);

        $this->expectException(RuntimeException::class);

        $this->queue($factory)->pushRaw('{"uuid":"job-uuid"}');
    }

    #[Test]
    #[TestWith(['{"uuid":123,"job":"LegacyHandler@handle"}'])]
    #[TestWith(['{"uuid":"","job":"LegacyHandler@handle"}'])]
    #[TestWith(['[]'])]
    public function rejectsInvalidRawPayloadsBeforePublishing(string $payload): void
    {
        $factory = $this->createMock(NatsClientFactory::class);
        $factory->expects(self::never())->method('make');

        $this->expectException(InvalidArgumentException::class);

        $this->queue($factory)->pushRaw($payload);
    }

    #[Test]
    #[TestWith(['{"success":false,"purged":0}'])]
    #[TestWith(['{"success":true}'])]
    public function rejectsAnUnconfirmedPurge(string $response): void
    {
        $client = $this->createMock(Client::class);
        $client->method('api')->willReturn(
            new Payload('{"config":{"allow_msg_schedules":true,"allow_msg_ttl":true}}'),
            new Payload('{"name":"default"}'),
            new Payload($response),
        );

        $factory = $this->createMock(NatsClientFactory::class);
        $factory->method('make')->willReturn($client);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('purge');

        $this->queue($factory)->clear(null);
    }

    #[Test]
    public function refusesServersWithoutSchedulingSupport(): void
    {
        $client = $this->createMock(Client::class);
        $client->method('api')->willReturn(new Payload('{"config":{}}'));
        $client->expects(self::never())->method('dispatch');

        $factory = $this->createMock(NatsClientFactory::class);
        $factory->method('make')->willReturn($client);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('message scheduling');

        $this->queue($factory)->pushRaw('{"uuid":"job-uuid"}');
    }

    #[Test]
    #[TestWith(['$JS.ACK.STREAM.worker.3.15.8.1700000000000000000.0', 3])]
    #[TestWith(['$JS.ACK.DOMAIN.ACCOUNT.STREAM.worker.4.15.8.1700000000000000000.0.token', 4])]
    #[TestWith(['$JS.ACK.DOMAIN.ACCOUNT.STREAM.worker.4.15.8.1700000000000000000.0', 4])]
    public function countsDeliveriesInBothAckFormats(string $replyTo, int $attempts): void
    {
        $factory = $this->createMock(NatsClientFactory::class);
        $factory->expects(self::never())->method('make');

        self::assertSame($attempts, $this->job($factory, $replyTo)->attempts());
    }

    #[Test]
    public function doesNotMarkDeletedWhenAckConfirmationIsLost(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::once())
            ->method('dispatch')
            ->with('$JS.ACK.STREAM.worker.1.15.8.1700000000000000000.0', '+ACK')
            ->willThrowException(new LogicException('Lost ACK confirmation'));

        $client->expects(self::never())->method('disconnect');

        $factory = $this->createMock(NatsClientFactory::class);
        $factory->method('make')->willReturn($client);
        $job = $this->job($factory);

        try {
            $job->delete();
            self::fail('Expected acknowledgement failure');
        } catch (LogicException $exception) {
            self::assertSame('Lost ACK confirmation', $exception->getMessage());
            self::assertFalse($job->isDeleted());
        }
    }

    #[Test]
    public function rejectsMissingAckResponder(): void
    {
        $client = $this->createMock(Client::class);
        $client->method('dispatch')->willReturn(new Payload('', ['Status-Code' => '503']));

        $factory = $this->createMock(NatsClientFactory::class);
        $factory->method('make')->willReturn($client);
        $job = $this->job($factory);

        try {
            $job->delete();
            self::fail('Expected missing ACK responder failure');
        } catch (RuntimeException $exception) {
            self::assertSame('NATS did not confirm job acknowledgement', $exception->getMessage());
            self::assertFalse($job->isDeleted());
        }
    }

    #[Test]
    public function doesNotMarkReleasedWhenReleaseCannotBeFlushed(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::once())
            ->method('publish')
            ->with('$JS.ACK.STREAM.worker.1.15.8.1700000000000000000.0', '-NAK {"delay":2000000000}')
            ->willReturnSelf();

        $client->expects(self::once())->method('ping')->willReturn(false);
        $client->expects(self::never())->method('disconnect');

        $factory = $this->createMock(NatsClientFactory::class);
        $factory->method('make')->willReturn($client);
        $job = $this->job($factory);

        try {
            $job->release(2);
            self::fail('Expected release failure');
        } catch (RuntimeException $exception) {
            self::assertSame('NATS did not confirm job release', $exception->getMessage());
            self::assertFalse($job->isReleased());
        }
    }

    #[Test]
    public function closesTheSocketWithoutSendingUnsubscribeAfterPubAck(): void
    {
        $connection = $this->createMock(\Basis\Nats\Connection::class);
        $connection->expects(self::once())->method('close');

        $client = $this->createMock(Client::class);
        $client->connection = $connection;
        $this->allowTopology($client);
        $client->expects(self::never())->method('disconnect');
        $client->expects(self::once())
            ->method('dispatch')
            ->willReturn(new Payload('{"stream":"TEST_default","seq":1}'));

        $factory = $this->createMock(NatsClientFactory::class);
        $factory->method('make')->willReturn($client);

        self::assertSame('job-uuid', $this->queue($factory)->pushRaw('{"uuid":"job-uuid"}'));
    }

    #[Test]
    public function preservesTheOriginalErrorWhileClosingTheSocket(): void
    {
        $connection = $this->createMock(\Basis\Nats\Connection::class);
        $connection->expects(self::once())->method('close');

        $client = $this->createMock(Client::class);
        $client->connection = $connection;
        $client->expects(self::never())->method('disconnect');
        $client->method('dispatch')->willThrowException(new LogicException('ACK request failed'));

        $factory = $this->createMock(NatsClientFactory::class);
        $factory->method('make')->willReturn($client);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('ACK request failed');

        $this->job($factory)->delete();
    }

    #[Test]
    #[TestWith(['retry_after', 0])]
    #[TestWith(['retry_after', -1])]
    #[TestWith(['timeout', 0])]
    #[TestWith(['timeout', -0.5])]
    public function rejectsInvalidTimeoutsBeforeOpeningAConnection(string $key, int|float $value): void
    {
        $factory = $this->createMock(NatsClientFactory::class);
        $factory->expects(self::never())->method('make');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($key);

        new NatsQueue($factory, [
            'queue' => 'default',
            'stream_prefix' => 'TEST',
            'subject_prefix' => 'test.jobs',
            'replicas' => 1,
            'retry_after' => 900,
            'timeout' => 1,
            $key => $value,
        ]);
    }

    #[Test]
    #[TestWith(['$JS.ACK.STREAM.worker.3oops.15.8.1700000000000000000.0'])]
    #[TestWith(['$JS.ACK.STREAM.worker.1.15.2.3.4.extra'])]
    #[TestWith(['$JS.ACK.STREAM.worker.0.15.8.1700000000000000000.0'])]
    public function rejectsInvalidAcknowledgementMetadata(string $replyTo): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid NATS job acknowledgement subject');

        $this->job($this->createMock(NatsClientFactory::class), $replyTo);
    }

    #[Test]
    #[TestWith(['{"job":"LegacyHandler@handle","data":[]}'])]
    #[TestWith(['{"job":"LegacyHandler@handle","data":[],"uuid":123}'])]
    public function identifiesARawMessageWithoutAUsableUuidOrTransportId(string $payload): void
    {
        $factory = $this->createMock(NatsClientFactory::class);
        $first = $this->job($factory, '$JS.ACK.STREAM.worker.1.15.8.1700000000000000000.0', $payload);
        $second = $this->job($factory, '$JS.ACK.STREAM.worker.2.15.9.1700000000000000000.0', $payload);

        self::assertSame('STREAM:15', $first->getJobId());
        self::assertSame($first->getJobId(), $second->getJobId());
    }

    #[Test]
    public function refusesAnUnconfirmedConsumer(): void
    {
        $client = $this->createMock(Client::class);
        $client->method('api')->willReturn(new Payload('{"config":{"allow_msg_schedules":true,"allow_msg_ttl":true}}'));
        $client->expects(self::never())->method('dispatch');

        $factory = $this->createMock(NatsClientFactory::class);
        $factory->method('make')->willReturn($client);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('consumer creation');

        $this->queue($factory)->pushRaw('{"uuid":"job-uuid"}');
    }

    private function allowTopology(Client $client): void
    {
        $client->method('api')
            ->willReturn(new Payload('{"name":"default","config":{"allow_msg_schedules":true,"allow_msg_ttl":true}}'));
    }

    private function queue(NatsClientFactory $factory): NatsQueue
    {
        $queue = new NatsQueue($factory, [
            'queue' => 'default',
            'stream_prefix' => 'TEST',
            'subject_prefix' => 'test.jobs',
            'replicas' => 1,
            'retry_after' => 900,
        ]);
        $queue->setContainer(new Container());
        $queue->setConnectionName('nats');

        return $queue;
    }

    private function job(
        NatsClientFactory $factory,
        string $replyTo = '$JS.ACK.STREAM.worker.1.15.8.1700000000000000000.0',
        string $payload = '{"uuid":"job-uuid"}',
    ): NatsJob {
        $message = new Msg([
            'replyTo' => $replyTo,
            'payload' => new Payload($payload),
        ]);

        return new NatsJob(new Container(), $this->queue($factory), $message, 'nats', 'default');
    }
}

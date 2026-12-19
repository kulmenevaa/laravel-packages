<?php declare(strict_types=1);

namespace Local\LaravelNats\Tests\Integration;

use Exception;
use RuntimeException;
use Illuminate\Support\Str;
use Basis\Nats\Message\Payload;
use Illuminate\Queue\QueueManager;
use Local\LaravelNats\Queue\NatsJob;
use Local\LaravelNats\Tests\TestCase;
use Illuminate\Queue\Events\JobFailed;
use PHPUnit\Framework\Attributes\Test;
use Local\LaravelNats\Queue\NatsQueue;
use PHPUnit\Framework\Attributes\Group;
use Local\LaravelNats\NatsClientFactory;
use PHPUnit\Framework\Attributes\TestWith;
use Local\LaravelNats\NatsServiceProvider;
use Local\LaravelNats\Queue\NatsConnector;
use PHPUnit\Framework\Attributes\CoversClass;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Local\LaravelNats\Tests\Fixtures\Jobs\NatsQueueProbeJob;

#[Group('NatsQueue')]
#[CoversClass(NatsJob::class)]
#[CoversClass(NatsQueue::class)]
#[CoversClass(NatsServiceProvider::class)]
final class NatsQueueTest extends TestCase
{
    private NatsQueue $queue;

    private string $streamPrefix;

    protected function setUp(): void
    {
        if (!getenv('NATS_QUEUE_TEST_PORT')) {
            self::markTestSkipped('Set NATS_QUEUE_TEST_PORT to an isolated NATS 2.15+ server with JetStream enabled.');
        }

        parent::setUp();

        $this->streamPrefix = 'TEST_JOBS_' . bin2hex(random_bytes(6));

        config([
            'queue.connections.nats.host' => getenv('NATS_QUEUE_TEST_HOST') ?: '127.0.0.1',
            'queue.connections.nats.port' => (int) getenv('NATS_QUEUE_TEST_PORT'),
            'queue.connections.nats.user' => null,
            'queue.connections.nats.pass' => null,
            'queue.connections.nats.timeout' => 1.0,
            'queue.default' => 'nats',
            'queue.connections.nats.stream_prefix' => $this->streamPrefix,
            'queue.connections.nats.subject_prefix' => 'test.jobs.' . bin2hex(random_bytes(6)),
            'queue.connections.nats.retry_after' => 1,
        ]);

        NatsQueueProbeJob::$attempts = [];
        NatsQueueProbeJob::$failures = 0;
        $this->queue = $this->app->make(QueueManager::class)->connection('nats');
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->streamPrefix)) {
                $client = $this->app->make(NatsClientFactory::class)
                    ->make(config('queue.connections.nats'));

                try {
                    foreach ($client->getApi()->getStreamNames() as $name) {
                        if (str_starts_with($name, $this->streamPrefix . '_')) {
                            $client->api('STREAM.DELETE.' . $name);
                        }
                    }
                } finally {
                    $client->disconnect();
                }
            }
        } finally {
            parent::tearDown();
        }
    }

    #[Test]
    public function routesAndAcknowledgesAllApplicationQueues(): void
    {
        foreach (['default', 'notifications', 'sync'] as $name) {
            $this->queue->push(new NatsQueueProbeJob(), queue: $name);
            self::assertSame(1, $this->queue->size($name));

            $job = $this->queue->pop($name);
            self::assertNotNull($job);
            self::assertTrue(Str::isUuid($job->getJobId()));
            self::assertSame($name, $job->getQueue());
            self::assertSame('nats', $job->getConnectionName());
            self::assertSame(1, $job->attempts());
            $job->delete();

            self::assertTrue($job->isDeleted());
            self::assertSame(0, $this->queue->size($name));
            self::assertNull($this->queue->pop($name));
        }
    }

    #[Test]
    #[TestWith(['default', 'default'])]
    #[TestWith(['notifications', 'notifications'])]
    #[TestWith(['sync', 'sync'])]
    #[TestWith(['emails.urgent', 'emails%2Eurgent'])]
    #[TestWith(['emails/urgent', 'emails%2Furgent'])]
    #[TestWith(['emails urgent', 'emails%20urgent'])]
    #[TestWith(['emails%2Eurgent', 'emails%252Eurgent'])]
    #[TestWith(['jobs*>\\archive', 'jobs%2A%3E%5Carchive'])]
    public function exposesReadableStreamAndConsumerNames(string $queue, string $name): void
    {
        self::assertSame(0, $this->queue->size($queue));
        $client = $this->app->make(NatsClientFactory::class)
            ->make(config('queue.connections.nats'));

        try {
            $streamName = $this->streamPrefix . '_' . $name;
            $stream = $client->api('STREAM.INFO.' . $streamName);
            $consumer = $client->api('CONSUMER.INFO.' . $streamName . '.' . $name);

            self::assertSame($streamName, $stream->config->name);
            self::assertSame($name, $consumer->name);
            self::assertSame($name, $consumer->config->durable_name);
            self::assertSame(
                config('queue.connections.nats.subject_prefix') . '.' . bin2hex($queue) . '.ready',
                $consumer->config->filter_subject,
            );
        } finally {
            $client->disconnect();
        }
    }

    #[Test]
    public function keepsQueuesWithEscapedNamesSeparate(): void
    {
        $queues = ['emails.urgent', 'emails%2Eurgent', 'emails_urgent'];

        foreach ($queues as $name) {
            $this->queue->push(new NatsQueueProbeJob(), queue: $name);
        }

        foreach ($queues as $name) {
            self::assertSame(1, $this->queue->size($name));
            $job = $this->queue->pop($name);

            self::assertNotNull($job);
            self::assertSame($name, $job->getQueue());
            $job->delete();

            self::assertSame(0, $this->queue->size($name));
        }
    }

    #[Test]
    public function delaysInitialDeliveryWithoutConsumingAttempts(): void
    {
        $this->queue->later(now()->addSeconds(2), new NatsQueueProbeJob());

        self::assertSame(1, $this->queue->size());
        self::assertNull($this->queue->pop());

        $job = $this->awaitJob();
        self::assertSame(1, $job->attempts());

        $client = $this->app->make(NatsClientFactory::class)->make(config('queue.connections.nats'));

        try {
            $stored = $client->api('STREAM.MSG.GET.' . $this->streamPrefix . '_default', [
                'last_by_subj' => config('queue.connections.nats.subject_prefix') . '.' . bin2hex('default') . '.ready',
            ]);

            self::assertInstanceOf(Payload::class, $stored);
            self::assertSame('never', $stored->getHeader('Nats-TTL'));
        } finally {
            $client->disconnect();
        }

        $job->delete();
        self::assertSame(0, $this->queue->size());
    }

    #[Test]
    public function delaysReleaseAndCountsRedelivery(): void
    {
        $this->queue->push(new NatsQueueProbeJob());
        $job = $this->queue->pop();
        $id = $job->getJobId();
        $job->release(1);

        self::assertTrue($job->isReleased());
        self::assertNull($this->queue->pop());

        $retried = $this->awaitJob();
        self::assertSame($id, $retried->getJobId());
        self::assertSame(2, $retried->attempts());
        $retried->delete();
    }

    #[Test]
    public function redeliversAnUnacknowledgedJobAfterWorkerDisappears(): void
    {
        $this->queue->push(new NatsQueueProbeJob());
        $abandoned = $this->queue->pop();

        self::assertNull($this->queue->pop());

        $retried = $this->awaitJob();
        self::assertSame($abandoned->getJobId(), $retried->getJobId());
        self::assertSame(2, $retried->attempts());
        $retried->delete();
    }

    #[Test]
    public function sharesOneDurableConsumerBetweenWorkers(): void
    {
        $this->queue->push(new NatsQueueProbeJob());
        $manager = new QueueManager($this->app);
        $manager->addConnector('nats', fn (): NatsConnector => $this->app->make(NatsConnector::class));
        $secondWorker = $manager->connection('nats');

        $job = $secondWorker->pop();

        self::assertNotNull($job);
        self::assertNull($this->queue->pop());
        $job->delete();
        self::assertSame(0, $this->queue->size());
    }

    #[Test]
    public function keepsQueuesWithDifferentProjectPrefixesSeparate(): void
    {
        $otherName = 'nats-other-project';
        config(['queue.connections.' . $otherName => array_replace(config('queue.connections.nats'), [
            'stream_prefix' => $this->streamPrefix . '_OTHER',
            'subject_prefix' => config('queue.connections.nats.subject_prefix') . '.other',
        ])]);
        $otherQueue = $this->app->make(QueueManager::class)->connection($otherName);
        $this->queue->push(new NatsQueueProbeJob());

        self::assertNull($otherQueue->pop());
        self::assertSame(1, $this->queue->size());
        self::assertSame(0, $otherQueue->size());
    }

    #[Test]
    public function publishesOnlyAfterCommit(): void
    {
        $transactions = new DatabaseTransactionsManager();
        $this->app->instance('db.transactions', $transactions);
        $transactions->begin('queue_test', 1);

        $this->queue->push(new NatsQueueProbeJob());
        self::assertSame(0, $this->queue->size());

        $transactions->commit('queue_test', 1, 0);

        self::assertSame(1, $this->queue->size());
    }

    #[Test]
    public function discardsDispatchOnRollback(): void
    {
        $transactions = new DatabaseTransactionsManager();
        $this->app->instance('db.transactions', $transactions);
        $transactions->begin('queue_test', 1);

        $this->queue->push(new NatsQueueProbeJob());
        $transactions->rollback('queue_test', 0);

        self::assertSame(0, $this->queue->size());
    }

    #[Test]
    public function clearsDelayedJobsWithoutTouchingOtherQueues(): void
    {
        $this->queue->later(60, new NatsQueueProbeJob(), queue: 'notifications');
        $this->queue->push(new NatsQueueProbeJob(), queue: 'notifications');
        $this->queue->push(new NatsQueueProbeJob(), queue: 'sync');

        self::assertSame(2, $this->queue->clear('notifications'));
        self::assertSame(0, $this->queue->size('notifications'));
        self::assertSame(1, $this->queue->size('sync'));
    }

    #[Test]
    public function executesAJobThroughTheLaravelWorker(): void
    {
        $this->queue->push(new NatsQueueProbeJob(), queue: 'sync');

        $this->runWorker();

        self::assertSame([1], NatsQueueProbeJob::$attempts);
        self::assertSame(0, $this->queue->size('sync'));
    }

    #[Test]
    public function logsFailureOnlyAfterTheLastLaravelAttempt(): void
    {
        $failed = [];
        $this->app['events']->listen(JobFailed::class, static function (JobFailed $event) use (&$failed): void {
            $failed[] = $event;
        });
        $failer = $this->createMock(FailedJobProviderInterface::class);
        $failer->expects(self::once())
            ->method('log')
            ->with('nats', 'sync', self::isType('string'), self::isInstanceOf(RuntimeException::class));

        $this->app->instance('queue.failer', $failer);
        $this->queue->push(new NatsQueueProbeJob(shouldFail: true), queue: 'sync');

        $this->runWorker();
        self::assertCount(0, $failed);
        usleep(100_000);

        $this->runWorker();
        self::assertCount(0, $failed);
        usleep(100_000);

        $this->runWorker();

        self::assertSame([1, 2, 3], NatsQueueProbeJob::$attempts);
        self::assertSame(1, NatsQueueProbeJob::$failures);
        self::assertCount(1, $failed);
        self::assertSame(0, $this->queue->size('sync'));
    }

    #[Test]
    public function acceptsRetriedPayloadWithTheSameUuid(): void
    {
        $payload = json_encode(['uuid' => Str::uuid()->toString()], JSON_THROW_ON_ERROR);
        $this->queue->pushRaw($payload);
        $this->queue->pop()->delete();

        $this->queue->pushRaw($payload);

        self::assertSame(1, $this->queue->size());
        self::assertSame(1, $this->queue->pop()->attempts());
    }

    #[Test]
    public function preservesTheRawJobIdAcrossRedelivery(): void
    {
        $id = $this->queue->pushRaw('{"job":"LegacyHandler@handle","data":[]}');
        $job = $this->queue->pop();

        self::assertSame($id, $job->getJobId());
        $job->release();

        $retried = $this->awaitJob();
        self::assertSame($id, $retried->getJobId());
        $retried->delete();
    }

    #[Test]
    public function recoversOnTheNextPollAfterAConsumerIsDeleted(): void
    {
        $this->queue->push(new NatsQueueProbeJob());
        $client = $this->app->make(NatsClientFactory::class)
            ->make(config('queue.connections.nats'));

        try {
            $client->api('CONSUMER.DELETE.' . $this->streamPrefix . '_default.default');
        } finally {
            $client->disconnect();
        }

        $failure = null;

        try {
            $this->queue->pop();
        } catch (RuntimeException $exception) {
            $failure = $exception;
        }

        self::assertInstanceOf(RuntimeException::class, $failure);

        $job = $this->awaitJob();
        self::assertSame(1, $job->attempts());
        $job->delete();
    }

    #[Test]
    public function doesNotPublishToAnUnexpectedStreamAfterTheQueueStreamIsReplaced(): void
    {
        self::assertSame(0, $this->queue->size());
        $client = $this->app->make(NatsClientFactory::class)
            ->make(config('queue.connections.nats'));
        $replacement = $this->streamPrefix . '_replacement';

        try {
            $client->api('STREAM.DELETE.' . $this->streamPrefix . '_default');
            $client->api('STREAM.CREATE.' . $replacement, [
                'name' => $replacement,
                'subjects' => [config('queue.connections.nats.subject_prefix') . '.*.ready'],
            ]);

            $error = null;

            try {
                $this->queue->push(new NatsQueueProbeJob());
            } catch (Exception $exception) {
                $error = $exception;
            }

            self::assertNotNull($error);
            self::assertSame(0, $client->api('STREAM.INFO.' . $replacement)->state->messages);
        } finally {
            $client->disconnect();
        }
    }

    #[Test]
    public function keepsReadyJobsAvailableBehindManyDelayedRetries(): void
    {
        $this->queue->size();
        $client = $this->app->make(NatsClientFactory::class)
            ->make(config('queue.connections.nats'));

        $stream = $client->getApi()->getStream($this->streamPrefix . '_default');
        $subject = config('queue.connections.nats.subject_prefix') . '.' . bin2hex('default') . '.ready';

        try {
            for ($index = 0; $index <= 1000; $index++) {
                $client->dispatch($subject, json_encode(['uuid' => 'backoff-job-' . $index], JSON_THROW_ON_ERROR));
            }

            $consumer = $stream->getConsumer('default');
            $consumer->setBatching(1000)->setExpires(0);
            $subscription = $consumer->getQueue();
            $messages = $subscription->fetchAll(1000);
            self::assertCount(1000, $messages);

            foreach ($messages as $message) {
                $message->nack(60);
            }

            self::assertTrue($client->ping());
        } finally {
            $client->disconnect();
        }

        $job = $this->queue->pop();
        self::assertNotNull($job);
        self::assertSame('backoff-job-1000', $job->getJobId());
        $job->delete();
    }

    private function runWorker(): void
    {
        $this->artisan('queue:work', [
            'connection' => 'nats',
            '--queue' => 'sync',
            '--once' => true,
            '--tries' => 3,
            '--timeout' => 0,
            '--sleep' => 0,
        ])->assertSuccessful();
    }

    private function awaitJob(): NatsJob
    {
        $deadline = microtime(true) + 5;

        do {
            $job = $this->queue->pop();

            if ($job !== null) {
                return $job;
            }

            usleep(100_000);
        } while (microtime(true) < $deadline);

        self::fail('JetStream did not deliver the expected job within 5 seconds');
    }
}

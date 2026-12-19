<?php declare(strict_types=1);

namespace Local\LaravelNats\Queue;

use Throwable;
use RuntimeException;
use Basis\Nats\Client;
use Illuminate\Queue\Queue;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Basis\Nats\Message\Payload;
use Local\LaravelNats\NatsClientFactory;
use Illuminate\Contracts\Queue\ClearableQueue;
use Illuminate\Contracts\Queue\Queue as QueueContract;

final class NatsQueue extends Queue implements QueueContract, ClearableQueue
{
    private const NANOSECONDS = 1_000_000_000;

    /** @var array<string, true> */
    private array $initializedQueues = [];

    /**
     * Validates the connection settings and configures dispatch after commit.
     *
     * @param NatsClientFactory $clientFactory Creates a separate connection for each queue operation.
     * @param array<string, scalar|null> $connectionConfig Connection and job storage settings.
     * @throws InvalidArgumentException If retry_after or timeout is not positive.
     */
    public function __construct(
        private readonly NatsClientFactory $clientFactory,
        private readonly array $connectionConfig,
    ) {
        if ((int) $connectionConfig['retry_after'] < 1) {
            throw new InvalidArgumentException(
                'NATS retry_after must be a positive number of seconds',
            );
        }

        $timeout = (float) ($connectionConfig['timeout'] ?? 1);

        if (!is_finite($timeout) || $timeout <= 0) {
            throw new InvalidArgumentException(
                'NATS timeout must be a positive number of seconds',
            );
        }

        $this->dispatchAfterCommit = (bool) ($connectionConfig['after_commit'] ?? true);
    }

    /**
     * Returns the total number of ready, delayed, and reserved jobs.
     *
     * @param string|null $queue Queue name; null selects the connection's default queue.
     * @return int Number of messages stored in the queue stream.
     */
    public function size($queue = null): int
    {
        $queue = $this->getQueue($queue);

        return $this->withQueue($queue, fn (Client $client): int => (int) $client->api(
            'STREAM.INFO.' . $this->streamName($queue),
        )->state->messages);
    }

    /**
     * Serializes a Laravel job and dispatches it according to the transaction policy.
     *
     * @param object|string $job Job instance or Laravel handler name.
     * @param array|object|scalar|null $data Data passed to the job handler.
     * @param string|null $queue Queue name; null selects the connection's default queue.
     * @return string|null Job ID, or null when Laravel dispatches through transaction callbacks.
     */
    public function push($job, $data = '', $queue = null): ?string
    {
        return $this->enqueueUsing(
            job: $job,
            payload: $this->createPayload($job, $this->getQueue($queue), $data),
            queue: $queue,
            delay: null,
            callback: fn (string $payload, ?string $queue): string => $this->pushRaw($payload, $queue),
        );
    }

    /**
     * Publishes a prepared job payload without serializing it again.
     *
     * @param string $payload Laravel job payload encoded as JSON.
     * @param string|null $queue Queue name; null selects the connection's default queue.
     * @param array $options Laravel contract options; this driver does not use them.
     * @return string UUID from the payload, or the NATS message ID.
     */
    public function pushRaw($payload, $queue = null, array $options = []): string
    {
        return $this->publishPayload($payload, $this->getQueue($queue));
    }

    /**
     * Schedules the first delivery of a job after the specified delay.
     *
     * @param \DateTimeInterface|\DateInterval|int $delay Delivery time, interval, or delay in seconds.
     * @param object|string $job Job instance or Laravel handler name.
     * @param array|object|scalar|null $data Data passed to the job handler.
     * @param string|null $queue Queue name; null selects the connection's default queue.
     * @return string|null Job ID, or null when Laravel dispatches through transaction callbacks.
     */
    public function later($delay, $job, $data = '', $queue = null): ?string
    {
        return $this->enqueueUsing(
            job: $job,
            payload: $this->createPayload($job, $this->getQueue($queue), $data, $delay),
            queue: $queue,
            delay: $delay,
            callback: fn (string $payload, ?string $queue, $delay): string => $this->publishPayload(
                $payload, $this->getQueue($queue), $this->availableAt($delay),
            ),
        );
    }

    /**
     * Dispatches multiple jobs while preserving their individual delays.
     *
     * @param iterable<object|string> $jobs Jobs to dispatch.
     * @param array|object|scalar|null $data Shared data passed to the job handlers.
     * @param string|null $queue Queue name; null selects the connection's default queue.
     * @return void
     */
    public function bulk($jobs, $data = '', $queue = null): void
    {
        foreach ($jobs as $job) {
            if (isset($job->delay)) {
                $this->later($job->delay, $job, $data, $queue);
            } else {
                $this->push($job, $data, $queue);
            }
        }
    }

    /**
     * Reserves one ready job without waiting for new messages.
     *
     * @param string|null $queue Queue name; null selects the connection's default queue.
     * @return NatsJob|null Reserved job, or null when no ready jobs are available.
     * @throws RuntimeException If JetStream does not respond or reports a delivery error.
     */
    public function pop($queue = null): ?NatsJob
    {
        $queue = $this->getQueue($queue);

        return $this->withQueue($queue, function (Client $client) use ($queue): ?NatsJob {
            $consumer = $client->getApi()
                ->getStream($this->streamName($queue))
                ->getConsumer($this->queueName($queue));

            $consumer->setBatching(1)->setExpires(0);
            $message = $consumer->getQueue()->fetch();

            if ($message === null) {
                throw new RuntimeException(
                    "NATS queue [$queue] did not respond to a pull request",
                );
            }

            $status = $message->payload->getHeader('Status-Code');
            $description = $message->payload->getHeader('Status-Message');

            if (($status === '404' && $description === 'No Messages') || $status === '408') {
                return null;
            }

            if ($status !== null) {
                throw new RuntimeException(
                    "NATS queue [$queue] returned [$status]: $description",
                );
            }

            return new NatsJob($this->container, $this, $message, $this->connectionName, $queue);
        });
    }

    /**
     * Deletes all jobs from the selected queue, including delayed jobs.
     *
     * @param string|null $queue Queue name; null selects the connection's default queue.
     * @return int Number of deleted messages.
     * @throws RuntimeException If JetStream does not confirm the purge.
     */
    public function clear($queue): int
    {
        $queue = $this->getQueue($queue);

        return $this->withQueue($queue, function (Client $client) use ($queue): int {
            $result = $client->api('STREAM.PURGE.' . $this->streamName($queue));
            $purged = $result->purged ?? null;

            if (($result->success ?? false) !== true || !is_int($purged) || $purged < 0) {
                throw new RuntimeException("NATS did not confirm purge of queue [$queue]");
            }

            return $purged;
        });
    }

    /**
     * Acknowledges job completion and waits for JetStream to confirm the ACK.
     *
     * @param string $replyTo Acknowledgement subject of the delivered message.
     * @return void
     * @throws RuntimeException If JetStream does not confirm the ACK.
     */
    public function acknowledge(string $replyTo): void
    {
        $this->withClient(static function (Client $client) use ($replyTo): void {
            // Double ACK: do not mark a job deleted until JetStream confirms it.
            $ack = $client->dispatch($replyTo, '+ACK');

            if ($ack->getHeader('Status-Code') !== null) {
                throw new RuntimeException(
                    'NATS did not confirm job acknowledgement',
                );
            }
        });
    }

    /**
     * Schedules message redelivery with a delayed NAK.
     *
     * @param string $replyTo Acknowledgement subject of the delivered message.
     * @param int $delay Delay in seconds; negative values are treated as zero.
     * @return void
     * @throws RuntimeException If a ping cannot confirm that the NAK was sent.
     */
    public function releaseMessage(string $replyTo, int $delay): void
    {
        $this->withClient(static function (Client $client) use ($replyTo, $delay): void {
            $client->publish($replyTo, '-NAK ' . json_encode([
                'delay' => max(0, $delay) * self::NANOSECONDS,
            ], JSON_THROW_ON_ERROR));

            if (!$client->ping()) {
                throw new RuntimeException(
                    'NATS did not confirm job release',
                );
            }
        });
    }

    /**
     * Prepares immediate or scheduled delivery with a stable ID for publish retries.
     *
     * @param string $payload Laravel job payload encoded as JSON.
     * @param string $queue Queue name.
     * @param int $availableAt Unix timestamp of the first delivery; zero requests immediate delivery.
     * @throws InvalidArgumentException If the payload is not an object or contains an invalid UUID.
     * @return string UUID from the payload, or the NATS message ID.
     */
    private function publishPayload(string $payload, string $queue, int $availableAt = 0): string
    {
        $decoded = json_decode($payload, flags: JSON_THROW_ON_ERROR);
        $uuid = $decoded->uuid ?? null;

        if (!is_object($decoded) || ($uuid !== null && (!is_string($uuid) || $uuid === ''))) {
            throw new InvalidArgumentException('A NATS job payload must be a JSON object with an optional non-empty string UUID');
        }

        $messageId = Str::uuid()->toString();
        $subject = $this->subject($queue) . '.ready';
        $headers = [
            'Nats-Msg-Id' => $messageId,
            'Nats-Expected-Stream' => $this->streamName($queue),
        ];

        if ($availableAt > $this->currentTime()) {
            $headers += [
                'Nats-Schedule' => '@at ' . gmdate('Y-m-d\TH:i:s\Z', $availableAt),
                'Nats-Schedule-Target' => $subject,
                // Scheduled jobs must survive an offline worker, just like immediate jobs.
                'Nats-Schedule-TTL' => 'never',
            ];
            $subject = $this->subject($queue) . '.scheduled.' . $messageId;
        }

        $message = new Payload($payload, $headers);
        retry(2, fn () => $this->publishMessage($queue, $subject, $message));

        return $uuid ?? $messageId;
    }

    /**
     * Publishes a message and verifies that the expected stream persisted it.
     *
     * @param string $queue Queue name.
     * @param string $subject Subject for immediate delivery or scheduling.
     * @param Payload $message Message body and JetStream headers.
     * @return void
     * @throws RuntimeException If PubAck does not confirm persistence.
     */
    private function publishMessage(string $queue, string $subject, Payload $message): void
    {
        $this->withQueue($queue, function (Client $client) use ($queue, $subject, $message): void {
            $ack = $client->dispatch($subject, $message);

            if ($ack->error !== null || $ack->stream !== $this->streamName($queue) || ($ack->seq ?? 0) < 1) {
                throw new RuntimeException(
                    'NATS did not persist job: ' . ($ack->error->description ?? 'invalid PubAck'),
                );
            }
        });
    }

    /**
     * Idempotently declares the file-backed stream and shared durable consumer.
     *
     * @param Client $client Connection used for the current operation.
     * @param string $queue Queue name.
     * @return void
     * @throws RuntimeException If scheduling is unsupported or consumer creation is not confirmed.
     */
    private function ensureQueue(Client $client, string $queue): void
    {
        if (isset($this->initializedQueues[$queue])) {
            return;
        }

        $stream = $this->streamName($queue);
        $result = $client->api('STREAM.CREATE.' . $stream, [
            'name' => $stream,
            'subjects' => [$this->subject($queue) . '.>'],
            'retention' => 'workqueue',
            'storage' => 'file',
            'num_replicas' => (int) $this->connectionConfig['replicas'],
            'allow_msg_schedules' => true,
            'allow_msg_ttl' => true,
        ]);

        if (!($result->config->allow_msg_schedules ?? false) || !($result->config->allow_msg_ttl ?? false)) {
            throw new RuntimeException(
                'NATS queue requires JetStream message scheduling and message TTL support (NATS 2.15+)',
            );
        }

        $consumerName = $this->queueName($queue);
        $consumer = $client->api('CONSUMER.DURABLE.CREATE.' . $stream . '.' . $consumerName, [
            'stream_name' => $stream,
            'config' => [
                'durable_name' => $consumerName,
                'filter_subject' => $this->subject($queue) . '.ready',
                'ack_policy' => 'explicit',
                'deliver_policy' => 'all',
                'ack_wait' => (int) $this->connectionConfig['retry_after'] * self::NANOSECONDS,
                // Laravel decides when to fail a job and records it in failed_jobs.
                'max_deliver' => -1,
                // Delayed NAKs remain pending; they must not block unrelated ready jobs.
                'max_ack_pending' => -1,
            ],
        ]);

        if (($consumer->name ?? null) !== $consumerName) {
            throw new RuntimeException(
                'NATS did not confirm queue consumer creation',
            );
        }

        $this->initializedQueues[$queue] = true;
    }

    /**
     * Uses the connection's default queue when no explicit name is provided.
     *
     * @param string|null $queue Requested queue name.
     * @return string Queue name for the current operation.
     */
    private function getQueue(?string $queue): string
    {
        return $queue ?? $this->connectionConfig['queue'];
    }

    /**
     * Builds the stream name from the project prefix and the readable queue name.
     *
     * @param string $queue Queue name.
     * @return string JetStream stream name.
     */
    private function streamName(string $queue): string
    {
        return $this->connectionConfig['stream_prefix'] . '_' . $this->queueName($queue);
    }

    /**
     * Keeps ordinary names readable and escapes characters reserved by JetStream.
     *
     * @param string $queue Queue name.
     * @return string JetStream stream suffix and durable consumer name.
     */
    private function queueName(string $queue): string
    {
        return str_replace('.', '%2E', rawurlencode($queue));
    }

    /**
     * Builds the common subject prefix for messages in the selected queue.
     *
     * @param string $queue Queue name.
     * @return string Prefix for ready and scheduled subjects.
     */
    private function subject(string $queue): string
    {
        return $this->connectionConfig['subject_prefix'] . '.' . bin2hex($queue);
    }

    /**
     * Runs an operation on a separate connection and always closes its socket.
     *
     * @template TResult
     * @param callable(Client): TResult $callback Operation performed with the NATS client.
     * @return TResult Callback result; operation failures propagate to the caller.
     */
    private function withClient(callable $callback)
    {
        // No idle socket is kept while a long job is running.
        $client = $this->clientFactory->make($this->connectionConfig);

        try {
            return $callback($client);
        } finally {
            // Closing the socket removes its subscriptions without another fallible network write.
            ($client->connection ?? null)?->close();
        }
    }

    /**
     * Prepares the queue and invalidates the topology cache if the operation fails.
     *
     * @template TResult
     * @param string $queue Queue name.
     * @param callable(Client): TResult $callback Operation performed with the prepared queue.
     * @return TResult Callback result.
     */
    private function withQueue(string $queue, callable $callback)
    {
        return $this->withClient(function (Client $client) use ($queue, $callback) {
            try {
                $this->ensureQueue($client, $queue);

                return $callback($client);
            } catch (Throwable $exception) {
                // A deleted stream/consumer or interrupted setup must be re-created on the next operation.
                unset($this->initializedQueues[$queue]);

                throw $exception;
            }
        });
    }
}

<?php declare(strict_types=1);

namespace Local\LaravelNats\Queue;

use RuntimeException;
use Basis\Nats\Message\Msg;
use Illuminate\Queue\Jobs\Job;
use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\Job as JobContract;

final class NatsJob extends Job implements JobContract
{
    private readonly string $replyTo;

    private readonly int $deliveryCount;

    private readonly string $payload;

    private readonly string $fallbackJobId;

    /**
     * Stores the job payload and delivery metadata without retaining an open connection.
     *
     * @param Container $container Laravel container used to resolve the job handler.
     * @param NatsQueue $natsQueue Queue connection used for acknowledgement and redelivery.
     * @param Msg $message Message delivered by the durable consumer.
     * @param string $connectionName Laravel connection name.
     * @param string $queue Queue name.
     * @throws RuntimeException If the acknowledgement subject is missing or its metadata is invalid.
     */
    public function __construct(
        Container $container,
        private readonly NatsQueue $natsQueue,
        Msg $message,
        string $connectionName,
        string $queue,
    ) {
        $this->container = $container;
        $this->connectionName = $connectionName;
        $this->queue = $queue;
        $this->payload = $message->payload->body;
        $this->replyTo = $message->replyTo ?? throw new RuntimeException('NATS job has no acknowledgement subject');

        $metadata = $this->acknowledgementMetadata($this->replyTo);
        $this->deliveryCount = $metadata['attempts'];
        $this->fallbackJobId = $message->payload->getHeader('Nats-Msg-Id') ?? $metadata['messageId'];
    }

    /**
     * Returns an identifier that remains stable across redeliveries.
     *
     * @return string Laravel UUID, NATS message ID, or stream name combined with its message sequence.
     */
    public function getJobId(): string
    {
        $uuid = $this->uuid();

        return is_string($uuid) && $uuid !== '' ? $uuid : $this->fallbackJobId;
    }

    /**
     * Returns the original job payload without transformations.
     *
     * @return string JSON payload used by the Laravel queue handler.
     */
    public function getRawBody(): string
    {
        return $this->payload;
    }

    /**
     * Returns the delivery count, including redelivery after a worker crash.
     *
     * @return int Current attempt number, starting at one.
     */
    public function attempts(): int
    {
        return $this->deliveryCount;
    }

    /**
     * Marks the job as deleted only after the server confirms the ACK.
     *
     * @return void
     */
    public function delete(): void
    {
        $this->natsQueue->acknowledge($this->replyTo);

        parent::delete();
    }

    /**
     * Schedules redelivery and marks the job as released back to the queue.
     *
     * @param \DateTimeInterface|\DateInterval|int $delay Delivery time, interval, or delay in seconds.
     * @return void
     */
    public function release($delay = 0): void
    {
        $this->natsQueue->releaseMessage($this->replyTo, $this->secondsUntil($delay));

        parent::release($delay);
    }

    /**
     * Parses standard and domain-aware JetStream acknowledgement subjects.
     *
     * @param string $subject Acknowledgement subject of the delivered message.
     * @return array{attempts: int, messageId: string} Delivery count and stable stream message ID.
     * @throws RuntimeException If the subject format or its numeric fields are invalid.
     */
    private function acknowledgementMetadata(string $subject): array
    {
        $tokens = explode('.', $subject);

        // $JS.ACK.<stream>.<consumer>.<deliveries>.<stream-seq>.<consumer-seq>.<time>.<pending>
        // The domain-aware format adds <domain>.<account> before <stream> and an optional final token.
        [$stream, $deliveries, $sequence] = match (count($tokens)) {
            9 => [$tokens[2], $tokens[4], $tokens[5]],
            11, 12 => [$tokens[4], $tokens[6], $tokens[7]],
            default => throw new RuntimeException('Invalid NATS job acknowledgement subject'),
        };

        if (!str_starts_with($subject, '$JS.ACK.')
            || !ctype_digit($deliveries) || (int) $deliveries < 1
            || !ctype_digit($sequence) || (int) $sequence < 1) {
            throw new RuntimeException('Invalid NATS job acknowledgement subject');
        }

        return [
            'attempts' => (int) $deliveries,
            'messageId' => $stream . ':' . $sequence,
        ];
    }
}

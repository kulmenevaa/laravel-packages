<?php declare(strict_types=1);

namespace Local\LaravelNats\Tests\Fixtures\Jobs;

use RuntimeException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

final class NatsQueueProbeJob implements ShouldQueue
{
    use Queueable;

    public static array $attempts = [];

    public static int $failures = 0;

    public function __construct(private readonly bool $shouldFail = false) {}

    public function handle(): void
    {
        self::$attempts[] = $this->attempts();

        if ($this->shouldFail) {
            throw new RuntimeException('NATS queue test failure');
        }
    }

    public function failed(): void
    {
        self::$failures++;
    }
}

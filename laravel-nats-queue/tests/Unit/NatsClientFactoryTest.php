<?php declare(strict_types=1);

namespace Local\LaravelNats\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\Test;
use Local\LaravelNats\NatsClientFactory;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(NatsClientFactory::class)]
final class NatsClientFactoryTest extends TestCase
{
    #[Test]
    public function usesTheQueueConnectionConfiguration(): void
    {
        $client = (new NatsClientFactory())->make([
            'host' => 'queue.example.test',
            'port' => 4223,
            'user' => 'queue-user',
            'pass' => 'queue-password',
            'timeout' => 2.5,
        ]);

        self::assertSame('queue.example.test', $client->configuration->host);
        self::assertSame(4223, $client->configuration->port);
        self::assertSame('queue-user', $client->configuration->user);
        self::assertSame('queue-password', $client->configuration->pass);
        self::assertSame(2.5, $client->configuration->timeout);
        self::assertFalse($client->configuration->reconnect);
    }
}

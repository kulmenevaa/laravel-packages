<?php declare(strict_types=1);

namespace Local\LaravelNats\Tests\Unit;

use Illuminate\Queue\QueueManager;
use Local\LaravelNats\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use Local\LaravelNats\Queue\NatsQueue;
use Local\LaravelNats\NatsClientFactory;
use Local\LaravelNats\NatsServiceProvider;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(NatsServiceProvider::class)]
final class NatsServiceProviderTest extends TestCase
{
    #[Test]
    public function registersTheDriverWithoutChangingTheDefaultConnection(): void
    {
        self::assertSame('sync', config('queue.default'));
        self::assertInstanceOf(NatsQueue::class, $this->app->make(QueueManager::class)->connection('nats'));
    }

    #[Test]
    public function registersTheConnectorBeforeProvidersBoot(): void
    {
        $app = new \Illuminate\Foundation\Application(sys_get_temp_dir() . '/laravel-nats-register-test');
        $app->instance('config', new \Illuminate\Config\Repository(['queue' => ['default' => 'sync']]));
        $app->singleton('queue', fn (): QueueManager => new QueueManager($app));

        (new NatsServiceProvider($app))->register();

        self::assertInstanceOf(NatsQueue::class, $app->make('queue')->connection('nats'));
    }

    #[Test]
    public function mergesDefaultsForANamedConnection(): void
    {
        config([
            'queue.connections.custom-nats' => [
                'driver' => 'nats',
                'host' => 'custom.example.test',
                'port' => 4223,
                'user' => 'custom-user',
                'pass' => 'custom-password',
            ],
        ]);

        $factory = $this->createMock(NatsClientFactory::class);
        $factory->expects(self::once())
            ->method('make')
            ->with(self::callback(static function (array $config): bool {
                self::assertSame('custom.example.test', $config['host']);
                self::assertSame(4223, $config['port']);
                self::assertSame('custom-user', $config['user']);
                self::assertSame('custom-password', $config['pass']);
                self::assertSame('default', $config['queue']);
                self::assertSame(900, $config['retry_after']);

                return true;
            }))
            ->willThrowException(
                new \RuntimeException('Configured client was requested'),
            );

        $this->app->instance(NatsClientFactory::class, $factory);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Configured client was requested');

        $this->app->make(QueueManager::class)->connection('custom-nats')->size();
    }
}

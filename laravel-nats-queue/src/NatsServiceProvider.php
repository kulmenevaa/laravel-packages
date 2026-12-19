<?php declare(strict_types=1);

namespace Local\LaravelNats;

use Illuminate\Queue\QueueManager;
use Illuminate\Support\ServiceProvider;
use Local\LaravelNats\Queue\NatsConnector;

final class NatsServiceProvider extends ServiceProvider
{
    /**
     * Registers the queue configuration and connector before the boot phase.
     *
     * @return void
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/nats-queue.php', 'nats-queue');

        $config = $this->app->make('config');
        $config->set('queue.connections.nats', array_replace(
            $config->get('nats-queue', []),
            $config->get('queue.connections.nats', []),
        ));

        $this->callAfterResolving('queue', function (QueueManager $manager): void {
            $manager->addConnector('nats', fn (): NatsConnector => new NatsConnector(
                $this->app->make(NatsClientFactory::class),
                $this->app->make('config')->get('nats-queue', []),
            ));
        });
    }

    /**
     * Registers publication of the package configuration to the application's config directory.
     *
     * @return void
     */
    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/../config/nats-queue.php' => $this->app->configPath('nats-queue.php'),
        ], 'nats-queue-config');
    }
}

<?php declare(strict_types=1);

namespace Local\LaravelNats\Queue;

use Local\LaravelNats\NatsClientFactory;
use Illuminate\Queue\Connectors\ConnectorInterface;

final readonly class NatsConnector implements ConnectorInterface
{
    /**
     * Stores the client factory and shared driver settings.
     *
     * @param NatsClientFactory $clientFactory Creates NATS connections.
     * @param array<string, scalar|null> $defaults Settings from config/nats-queue.php.
     */
    public function __construct(
        private NatsClientFactory $clientFactory,
        private array $defaults = [],
    ) {}

    /**
     * Creates a queue with connection-specific settings taking precedence over defaults.
     *
     * @param array<string, scalar|null> $config Settings from queue.connections.
     * @return NatsQueue Queue connection; network connections are opened when operations run.
     */
    public function connect(array $config): NatsQueue
    {
        return new NatsQueue(
            clientFactory: $this->clientFactory,
            connectionConfig: array_replace($this->defaults, $config),
        );
    }
}

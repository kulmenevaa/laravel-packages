<?php declare(strict_types=1);

namespace Local\LaravelNats;

use Basis\Nats\Client;
use Basis\Nats\Configuration;

class NatsClientFactory
{
    /**
     * Creates a client for one connection with automatic reconnects disabled.
     *
     * @param array{host: string, port: int, user: string|null, pass: string|null, timeout: int|float} $config Connection settings.
     * @return Client New client; its socket opens on the first network operation.
     */
    public function make(array $config): Client
    {
        return new Client(
            new Configuration(
                host: (string) $config['host'],
                port: (int) $config['port'],
                user: $config['user'] ?: null,
                pass: $config['pass'] ?: null,
                // A failed operation must return control to Laravel instead of reconnecting forever.
                reconnect: false,
                timeout: (float) $config['timeout'],
            ),
        );
    }
}

<?php declare(strict_types=1);

namespace Local\LaravelNats\Tests;

use Local\LaravelNats\NatsServiceProvider;
use Orchestra\Testbench\TestCase as OrchestraTestCase;

abstract class TestCase extends OrchestraTestCase
{
    protected function getPackageProviders($app): array
    {
        return [NatsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('queue.failed.driver', 'null');
        $app['config']->set('logging.default', 'null');
        $app['config']->set('app.key', 'base64:dGVzdGluZy1rZXktZm9yLXBocHVuaXQtb25seS0wMDA=');
    }
}

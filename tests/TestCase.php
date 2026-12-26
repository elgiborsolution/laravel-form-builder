<?php

namespace ESolution\DataSources\Tests;

use ElgiborSolution\Support\SupportServiceProvider;
use ESolution\DataSources\Providers\DataSourcesServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        return [SupportServiceProvider::class, DataSourcesServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        // DB_CONNECTION=pgsql|mysql runs against a real server (CI type checks); default is in-memory SQLite.
        $driver = env('DB_CONNECTION');
        $app['config']->set('database.connections.testing', ! in_array($driver, ['pgsql', 'mysql'], true) ? [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ] : array_merge($app['config']->get("database.connections.{$driver}"), [
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT'),
            'database' => env('DB_DATABASE', 'testing'),
            'username' => env('DB_USERNAME'),
            'password' => env('DB_PASSWORD', ''),
        ]));
    }
}

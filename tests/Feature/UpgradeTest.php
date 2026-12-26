<?php

namespace ESolution\DataSources\Tests\Feature;

use ElgiborSolution\Support\Exceptions\LegacyConfigException;
use ESolution\DataSources\Providers\DataSourcesServiceProvider;
use ESolution\DataSources\Tests\TestCase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

/** 3.0 breaks: removed keys fail loudly, routes config shape, config aliases, install command. */
class UpgradeTest extends TestCase
{
    /** @param  string  $command  artisan command in argv (LegacyConfig only warns in maintenance commands) */
    private function bootProviderAgain(bool $console, string $command = 'package:discover'): void
    {
        $property = new \ReflectionProperty($this->app, 'isRunningInConsole');
        $before = [$property->getValue($this->app), $_SERVER['argv'] ?? null];
        $property->setValue($this->app, $console);
        $_SERVER['argv'] = ['artisan', $command];
        try {
            (new DataSourcesServiceProvider($this->app))->boot();
        } finally {
            $property->setValue($this->app, $before[0]);
            $_SERVER['argv'] = $before[1];
        }
    }

    public function test_untouched_old_values_are_inert(): void
    {
        config([
            'datasources.routes.management.middleware' => ['api', 'auth:api'],
            'datasources.tenancy.user_tenant_attribute' => 'tenant_id',
        ]);

        $this->bootProviderAgain(console: false);
        $this->addToAssertionCount(1);
    }

    public function test_customized_removed_keys_fail_except_in_maintenance_commands(): void
    {
        config([
            'datasources.routes.management.middleware' => ['api', 'auth:sanctum'],
            'datasources.tenancy.user_tenant_attribute' => 'organization_id',
        ]);

        try {
            $this->bootProviderAgain(console: false);
            $this->fail('expected LegacyConfigException');
        } catch (LegacyConfigException $e) {
            $this->assertStringContainsString('datasources.routes.management.middleware: renamed to routes.middleware', $e->getMessage());
            $this->assertStringContainsString('datasources.tenancy.user_tenant_attribute', $e->getMessage());
        }

        // Only our own install command warns: another package's *:install throws like any other command.
        foreach (['passport:install', 'approval:install', 'queue:work', 'route:cache', 'config:cache'] as $command) {
            try {
                $this->bootProviderAgain(console: true, command: $command);
                $this->fail("expected LegacyConfigException in {$command}");
            } catch (LegacyConfigException) {
            }
        }

        Log::spy();
        $this->bootProviderAgain(console: true, command: 'datasources:install');
        $this->bootProviderAgain(console: true, command: 'package:discover');
        Log::shouldHaveReceived('warning')->twice();
    }

    public function test_old_published_routes_block_without_prefix_fails_route_cache(): void
    {
        // route:cache must not write a route table without the package routes (silent 404s in production).
        config(['datasources.routes' => ['management' => ['middleware' => ['api']]]]);

        $this->expectException(LegacyConfigException::class);
        $this->bootProviderAgain(console: true, command: 'route:cache');
    }

    public function test_routes_can_be_disabled_and_management_middleware_comes_from_routes_middleware(): void
    {
        config(['datasources.routes.prefix' => 'x', 'datasources.routes.middleware' => ['api', 'auth:sanctum']]);
        $this->bootProviderAgain(console: true);
        $route = collect(Route::getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === 'x/form-builder' && in_array('GET', $r->methods(), true));
        $this->assertSame('datasources.management.form-builder.index', $route->getName());
        $this->assertSame(['api', 'auth:sanctum'], array_slice($route->gatherMiddleware(), 0, 2));

        $before = count(Route::getRoutes());
        config(['datasources.routes' => ['enabled' => false]]);
        $this->bootProviderAgain(console: false);
        $this->assertSame($before, count(Route::getRoutes()));
    }

    public function test_config_is_no_longer_merged_under_the_old_aliases(): void
    {
        $this->assertNotNull(config('datasources.routes'));
        $this->assertNull(config('laravel-form-builder'));
        $this->assertNull(config('data-sources'));
    }

    public function test_install_is_idempotent_and_force_overwrites_the_config_only(): void
    {
        $config = config_path('datasources.php');
        $registry = app_path('Runtime/AppRuntimeVariableRegistry.php');
        File::delete([$config, $registry]);

        try {
            $this->artisan('datasources:install')
                ->expectsOutputToContain('FormBuilder.DataSources.View')
                ->expectsOutputToContain('LARAVEL_FORM_BUILDER_QUERY_CONNECTION')
                ->assertSuccessful();
            $this->assertFileExists($config);
            $this->assertFileExists($registry);

            file_put_contents($config, "<?php return ['edited' => true];\n");
            file_put_contents($registry, "<?php // edited\n");
            $this->artisan('datasources:install')->assertSuccessful();
            $this->assertStringContainsString('edited', (string) file_get_contents($config));

            $this->artisan('datasources:install', ['--force' => true])->assertSuccessful();
            $this->assertStringNotContainsString('edited', (string) file_get_contents($config));
            $this->assertStringContainsString('edited', (string) file_get_contents($registry));
        } finally {
            File::delete([$config, $registry]);
        }
    }
}

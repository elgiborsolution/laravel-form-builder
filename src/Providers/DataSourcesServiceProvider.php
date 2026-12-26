<?php
namespace ESolution\DataSources\Providers;

use ESolution\DataSources\Console\InstallDatasourcesCommand;
use ESolution\DataSources\Controllers\ApiController;
use ESolution\DataSources\Controllers\DataAPIBuilderController;
use ESolution\DataSources\Controllers\DataPickerController;
use ESolution\DataSources\Controllers\DataSourceController;
use ESolution\DataSources\Controllers\DataTableBuilderController;
use ESolution\DataSources\Controllers\ImportBuilderController;
use ESolution\DataSources\Controllers\FormBuilderController;
use ESolution\DataSources\Controllers\UploadBuilderController;
use ESolution\DataSources\Controllers\RuntimeVariableController;
use ESolution\DataSources\Events\AfterRunnerApiBuiderEvent;
use ESolution\DataSources\Contracts\RuntimeVariableRegistryInterface;
use ESolution\DataSources\Http\Middleware\ForceDatabaseConnection;
use ESolution\DataSources\Runtime\RuntimeVariableRegistryResolver;
use ESolution\DataSources\Services\AfterHitApiDispatcher;
use ESolution\DataSources\Support\DatabaseDriverResolver;
use ESolution\DataSources\Support\DatabaseMetadataProvider;
use ElgiborSolution\Support\Config\LegacyConfig;
use ElgiborSolution\Support\Http\PackageRoutes;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class DataSourcesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../../config/datasources.php', 'datasources');
        // Stale config only warns while our own install command runs (any other command throws).
        LegacyConfig::installCommand('datasources', 'datasources:install');

        $this->app->singleton(RuntimeVariableRegistryResolver::class, RuntimeVariableRegistryResolver::class);
        $this->app->singleton(DatabaseDriverResolver::class, DatabaseDriverResolver::class);
        $this->app->singleton(DatabaseMetadataProvider::class, function ($app) {
            return new DatabaseMetadataProvider($app->make(DatabaseDriverResolver::class));
        });
        $this->app->singleton(AfterHitApiDispatcher::class, function ($app) {
            return new AfterHitApiDispatcher($app->make('events'));
        });
        $this->app->bind(RuntimeVariableRegistryInterface::class, function ($app) {
            return $app->make(RuntimeVariableRegistryResolver::class)->resolveInstance();
        });
    }

    public function boot(): void
    {
        // Removed in 3.0 (UPGRADE.md): customized values fail loudly; untouched old defaults are inert.
        LegacyConfig::assertAbsent('elgibor-solution/laravel-form-builder', 'datasources', [
            'routes.management.middleware' => ['renamed to routes.middleware', ['api', 'auth:api']],
            'tenancy.user_tenant_attribute' => ['set ELGIBOR_TENANT_USER_ATTRIBUTE (config elgibor.tenancy.user_attribute) instead', 'tenant_id'],
        ]);

        if (! class_exists(\App\Events\AfterRunnerApiBuiderEvent::class)) {
            class_alias(AfterRunnerApiBuiderEvent::class, \App\Events\AfterRunnerApiBuiderEvent::class);
        }

        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations');

        if (! $this->app->routesAreCached()) {
            $this->registerRoutes();
        }

        if ($this->app->runningInConsole()) {
            $this->commands([
                InstallDatasourcesCommand::class,
            ]);
        }

        $this->publishes([
            __DIR__ . '/../../config/datasources.php' => config_path('datasources.php'),
        ], 'datasources-config');

        $this->publishes([
            __DIR__ . '/../../database/migrations' => database_path('migrations'),
        ], 'datasources-migrations');
    }

    protected function registerRoutes(): void
    {
        $this->registerManagementRoutes();
        $this->registerTenantRoutes();
        $this->registerDynamicRoutes();
    }

    protected function registerManagementRoutes(): void
    {
        // Auth runs first; the tenant switch then goes through the scope check.
        PackageRoutes::api('datasources', function (): void {
            Route::get('data-source/tables', [DataSourceController::class, 'listTables'])
                ->middleware($this->can('data_sources_view'))
                ->name('management.data-source.tables');
            Route::get('data-source/tables/{table}/columns', [DataSourceController::class, 'listColumns'])
                ->middleware($this->can('data_sources_view'))
                ->name('management.data-source.columns');
            Route::post('data-source/query/validate', [DataSourceController::class, 'validateQuery'])
                ->middleware($this->can('data_sources_run'))
                ->name('management.data-source.query.validate');
            Route::post('data-source/query/columns', [DataSourceController::class, 'extractQueryColumns'])
                ->middleware($this->can('data_sources_run'))
                ->name('management.data-source.query.columns');
            // Runtime execution of a saved data source: authenticated users
            // plus the data source's own middlewares (no builder permission).
            Route::get('data-source/{id}/query', [DataSourceController::class, 'executeQuery'])
                ->name('management.data-source.query');
            Route::get('data-source/{id}/{routePath}', [DataSourceController::class, 'executeQuery'])
                ->where('routePath', '.+')
                ->name('management.data-source.route');
            // Non-numeric only, so GET data-source/{numeric id} reaches the resource show route.
            Route::get('data-source/{id}', [DataSourceController::class, 'executeQuery'])
                ->where('id', '.*[^0-9].*')
                ->name('management.data-source.api');
            Route::post('data-source/export', [DataSourceController::class, 'export'])
                ->middleware($this->can('data_sources_view'))
                ->name('management.data-source.export');
            Route::post('data-source/import', [DataSourceController::class, 'import'])
                ->middleware($this->can('data_sources_create'))
                ->name('management.data-source.import');
            Route::post('data-api-builder/export', [DataAPIBuilderController::class, 'export'])
                ->middleware($this->can('apis_view'))
                ->name('management.data-api-builder.export');
            Route::post('data-api-builder/import', [DataAPIBuilderController::class, 'import'])
                ->middleware($this->can('apis_create'))
                ->name('management.data-api-builder.import');
            Route::post('data-api-builder/bundle-crud', [DataAPIBuilderController::class, 'bundleCrud'])
                ->middleware($this->can('apis_create'))
                ->name('management.data-api-builder.bundle-crud');
            Route::get('data-api-builder/defaults', [DataAPIBuilderController::class, 'defaults'])
                ->middleware($this->can('apis_view'))
                ->name('management.data-api-builder.defaults');
            Route::get('import-builder/defaults', [ImportBuilderController::class, 'defaults'])
                ->middleware($this->can('imports_view'))
                ->name('management.import-builder.defaults');
            Route::post('import-builder/preview', [ImportBuilderController::class, 'preview'])
                ->middleware($this->can('imports_create'))
                ->name('management.import-builder.preview');
            Route::get('upload-builder/defaults', [UploadBuilderController::class, 'defaults'])
                ->middleware($this->can('uploads_view'))
                ->name('management.upload-builder.defaults');
            Route::post('upload-builder/export', [UploadBuilderController::class, 'export'])
                ->middleware($this->can('uploads_view'))
                ->name('management.upload-builder.export');
            Route::post('upload-builder/import', [UploadBuilderController::class, 'import'])
                ->middleware($this->can('uploads_create'))
                ->name('management.upload-builder.import');
            Route::patch('upload-builder/{id}/status', [UploadBuilderController::class, 'updateStatus'])
                ->whereNumber('id')
                ->middleware($this->can('uploads_edit'))
                ->name('management.upload-builder.status');
            Route::get('runtime-variables', [RuntimeVariableController::class, 'index'])
                ->middleware($this->can('data_sources_view'))
                ->name('management.runtime-variables.index');
            Route::prefix('form-builder')
                ->as('management.form-builder.')
                ->group(function (): void {
                    Route::get('/', [FormBuilderController::class, 'index'])
                        ->middleware($this->can('forms_view'))->name('index');
                    Route::post('/', [FormBuilderController::class, 'store'])
                        ->middleware($this->can('forms_create'))->name('store');
                    Route::post('export', [FormBuilderController::class, 'export'])
                        ->middleware($this->can('forms_view'))->name('export');
                    Route::get('export-all', [FormBuilderController::class, 'exportAll'])
                        ->middleware($this->can('forms_view'))->name('export-all');
                    Route::post('import', [FormBuilderController::class, 'import'])
                        ->middleware($this->can('forms_create'))->name('import');
                    Route::get('docs', [FormBuilderController::class, 'docs'])
                        ->middleware($this->can('forms_view'))->name('docs');
                    Route::get('postman', [FormBuilderController::class, 'postman'])
                        ->middleware($this->can('forms_view'))->name('postman');
                    Route::get('id/{id}', [FormBuilderController::class, 'showById'])
                        ->whereNumber('id')
                        ->middleware($this->can('forms_view'))->name('show-by-id');
                    Route::get('{code}', [FormBuilderController::class, 'showByCode'])
                        ->where('code', '[A-Za-z0-9._-]+')
                        ->middleware($this->can('forms_view'))->name('show-by-code');
                    Route::put('{id}', [FormBuilderController::class, 'update'])
                        ->whereNumber('id')
                        ->middleware($this->can('forms_edit'))->name('update');
                    Route::patch('{id}/status', [FormBuilderController::class, 'updateStatus'])
                        ->whereNumber('id')
                        ->middleware($this->can('forms_edit'))->name('status');
                    Route::delete('{id}', [FormBuilderController::class, 'destroy'])
                        ->whereNumber('id')
                        ->middleware($this->can('forms_delete'))->name('destroy');
                });

            $this->resource('data-source', DataSourceController::class, 'management.data-source', 'data_sources');
            $this->resource('data-picker', DataPickerController::class, 'management.data-picker', 'pickers');
            Route::post('table-builder/custom-api/test', [DataTableBuilderController::class, 'testCustomApi'])
                ->middleware($this->can('tables_run'))
                ->name('management.table-builder.custom-api.test');
            Route::post('table-builder/custom-api/execute', [DataTableBuilderController::class, 'executeCustomApi'])
                ->middleware($this->can('tables_run'))
                ->name('management.table-builder.custom-api.execute');
            Route::post('table-builder/export', [DataTableBuilderController::class, 'export'])
                ->middleware($this->can('tables_view'))
                ->name('management.table-builder.export');
            Route::post('table-builder/import', [DataTableBuilderController::class, 'import'])
                ->middleware($this->can('tables_create'))
                ->name('management.table-builder.import');
            $this->resource('table-builder', DataTableBuilderController::class, 'management.table-builder', 'tables');
            $this->resource('api-config', DataAPIBuilderController::class, 'management.api-config', 'apis');
            $this->resource('import-builder', ImportBuilderController::class, 'management.import-builder', 'imports');
            $this->resource('upload-builder', UploadBuilderController::class, 'management.upload-builder', 'uploads');
        }, $this->groupAttributes(
            config('datasources.routes.middleware', ['api', 'auth:api']),
            config('datasources.routes.name', 'datasources.'),
        ));
    }

    /**
     * Register an apiResource whose actions require `<permissionPrefix>_view|create|edit|delete`.
     */
    protected function resource(string $uri, string $controller, string $namePrefix, string $permissionPrefix): void
    {
        $registration = Route::apiResource($uri, $controller)->names($this->resourceRouteNames($namePrefix));

        foreach (['index' => 'view', 'show' => 'view', 'store' => 'create', 'update' => 'edit', 'destroy' => 'delete'] as $method => $action) {
            if ($can = $this->can($permissionPrefix . '_' . $action)) {
                $registration->middlewareFor($method, $can);
            }
        }
    }

    /**
     * Route middleware enforcing a configured ability (empty when the key is null).
     *
     * @return array<int, string>
     */
    protected function can(string $key): array
    {
        $ability = config('datasources.permissions.' . $key);

        return is_string($ability) && $ability !== '' ? [Authorize::class . ':' . $ability] : [];
    }

    protected function registerTenantRoutes(): void
    {
        if (! config('datasources.routes.tenant.enabled', true)) {
            return;
        }

        if (! class_exists(\Stancl\Tenancy\Tenancy::class)) {
            return;
        }

        // No stancl InitializeTenancyByRequestData here: the tenant is selected
        // after auth through DataSourceConnectionScope (authorization check).
        PackageRoutes::api('datasources', function (): void {
            Route::get('data-source-tenant/tables', [DataSourceController::class, 'listTables'])
                ->middleware($this->can('data_sources_view'))
                ->name('data-source-tenant.tables');
            Route::get('data-source-tenant/tables/{table}/columns', [DataSourceController::class, 'listColumns'])
                ->middleware($this->can('data_sources_view'))
                ->name('data-source-tenant.columns');
            Route::post('data-source-tenant/query/validate', [DataSourceController::class, 'validateQuery'])
                ->middleware($this->can('data_sources_run'))
                ->name('data-source-tenant.query.validate');
            Route::post('data-source-tenant/query/columns', [DataSourceController::class, 'extractQueryColumns'])
                ->middleware($this->can('data_sources_run'))
                ->name('data-source-tenant.query.columns');
            Route::get('data-source-tenant/{id}/query', [DataSourceController::class, 'executeQuery'])
                ->name('data-source-tenant.query');
            Route::get('data-source-tenant/{id}/{routePath}', [DataSourceController::class, 'executeQuery'])
                ->where('routePath', '.+')
                ->name('data-source-tenant.route');
            // Non-numeric only, so GET data-source-tenant/{numeric id} reaches the resource show route.
            Route::get('data-source-tenant/{id}', [DataSourceController::class, 'executeQuery'])
                ->where('id', '.*[^0-9].*')
                ->name('data-source-tenant.api');
            $this->resource('data-source-tenant', DataSourceController::class, 'data-source-tenant', 'data_sources');
        }, $this->groupAttributes(
            config('datasources.routes.tenant.middleware', ['api', 'auth:api']),
            config('datasources.routes.name', 'datasources.') . 'tenant.',
        ));
    }

    protected function registerDynamicRoutes(): void
    {
        // Everything here, including the catch-all dispatcher, runs behind the
        // dynamic middleware (auth by default) before any lookup or tenant switch.
        // With the envelope on, unknown URLs under this prefix answer an envelope 404 (catch-all below).
        PackageRoutes::api('datasources', function (): void {
            Route::middleware([ForceDatabaseConnection::class])
                ->group(function (): void {
                    // Keep Import Builder routes ahead of the generic API
                    // dispatcher below. The fixed /import suffix makes a
                    // multi-segment import path unambiguous.
                    Route::get('{endpoint}/import/template', [ImportBuilderController::class, 'downloadTemplate'])
                        ->where('endpoint', '.*')
                        ->name('import.template');
                    Route::post('{endpoint}/import/test', [ImportBuilderController::class, 'test'])
                        ->where('endpoint', '.*')
                        ->name('import.test');
                    Route::get('{endpoint}/import/temporary/{importUuid}', [ImportBuilderController::class, 'temporary'])
                        ->where('endpoint', '.*')
                        ->whereUuid('importUuid')
                        ->name('import.temporary');
                    Route::post('{endpoint}/import/stage', [ImportBuilderController::class, 'stage'])
                        ->where('endpoint', '.*')
                        ->name('import.stage');
                    Route::post('{endpoint}/import', [ImportBuilderController::class, 'import'])
                        ->where('endpoint', '.*')
                        ->name('import.execute');
                });
            Route::any('{dynamicPath}', [ApiController::class, 'handleRequest'])
                ->where('dynamicPath', '.*')
                ->name('dispatch')
                ->fallback();
        }, [
            'prefix' => $this->buildPrefix(config('datasources.routes.dynamic.prefix')),
            'as' => config('datasources.routes.name', 'datasources.') . 'dynamic.',
            'middleware' => array_values(array_filter(config('datasources.routes.dynamic.middleware', ['api', 'auth:api']))),
        ]);
    }

    /**
     * Management/tenant group: configured stack + ForceDatabaseConnection (always last, after auth).
     *
     * @param  array<int, string>  $middleware
     * @return array<string, mixed>
     */
    protected function groupAttributes(array $middleware, string $name): array
    {
        return [
            'prefix' => $this->buildPrefix(),
            'as' => $name,
            'middleware' => array_values(array_filter(array_merge($middleware, [ForceDatabaseConnection::class]))),
        ];
    }

    protected function buildPrefix(?string $extraPrefix = null): string
    {
        $segments = [
            trim((string) config('datasources.routes.prefix', 'api'), '/'),
            trim((string) config('datasources.routes.version'), '/'),
            trim((string) $extraPrefix, '/'),
        ];

        return implode('/', array_values(array_filter($segments, static fn ($segment) => $segment !== '')));
    }

    protected function resourceRouteNames(string $prefix): array
    {
        return [
            'index' => $prefix . '.index',
            'store' => $prefix . '.store',
            'show' => $prefix . '.show',
            'update' => $prefix . '.update',
            'destroy' => $prefix . '.destroy',
        ];
    }
}

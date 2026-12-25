# Installation

## Table of Contents

- [Requirements](#requirements)
- [Install Package](#install-package)
- [Install Runtime Registry](#install-runtime-registry)
- [Publish Assets](#publish-assets)
- [Run Migrations](#run-migrations)
- [Configure Routes](#configure-routes)
- [Verify Installation](#verify-installation)

## Requirements

- PHP 8.2+
- Laravel 10 or 11
- Database connection configured

## Install Package

```bash
composer require elgibor-solution/laravel-form-builder
```

The package is Laravel auto-discoverable. In most projects you do not need to register the service provider manually.

## Install Runtime Registry

Generate the default application registry stub:

```bash
php artisan datasources:install
```

This creates `app/Runtime/AppRuntimeVariableRegistry.php` only if the file does not already exist.
No `AppServiceProvider` changes or manual registry binding are needed.

If you want the config file published during the same step, add:

```bash
php artisan datasources:install --publish-config
```

## Publish Assets

Publish the package configuration:

```bash
php artisan vendor:publish --provider="ESolution\DataSources\Providers\DataSourcesServiceProvider" --tag=datasources-config
```

The published config includes the database connection setting:

```php
return [
    'database_connection' => env('LARAVEL_FORM_BUILDER_DB_CONNECTION', env('DB_CONNECTION')),
];
```

The package reads that value from:

```php
config('datasources.database_connection')
```

Publish the package migrations:

```bash
php artisan vendor:publish --provider="ESolution\DataSources\Providers\DataSourcesServiceProvider" --tag=datasources-migrations
```

## Run Migrations

```bash
php artisan migrate
```

The migrations create the tables used by the builders, including:

- `data_sources`
- `data_source_parameters`
- `data_pickers`
- `data_table_builders`
- `api_configs`
- `api_tables`
- `api_permissions`
- `api_hooks`
- `api_listeners`

### Custom Database Connection

If you want the package to store and read its tables from a different Laravel connection, set:

```env
LARAVEL_FORM_BUILDER_DB_CONNECTION=tenant
```

The package will then use the resolved connection for Eloquent models, query builder calls, raw queries, and migrations.

## Configure Routes

Route behavior is controlled by `config/datasources.php`.

Default route settings:

```php
'routes' => [
    'prefix' => env('DATASOURCES_ROUTE_PREFIX', 'api'),
    'version' => env('DATASOURCES_ROUTE_VERSION'),
]
```

Optional environment values:

```env
DATASOURCES_ROUTE_PREFIX=api
DATASOURCES_ROUTE_VERSION=
```

If you use tenancy (stancl/tenancy), tenant routes are configured here. Tenants are
selected after authentication through `DataSourceConnectionScope` (see README "Security"):

```php
'tenant' => [
    'enabled' => true,
    'middleware' => ['api', 'auth:api'],
]
```

## Verify Installation

Check that routes are registered:

```bash
php artisan route:list | findstr data-source
php artisan route:list | findstr api-config
```

You should see management routes for data sources, data pickers, table builders, and API configs.

# Laravel Form Builder

Laravel Form Builder is a backend package for building dynamic data sources, reusable API configurations, and form-driven CRUD flows on top of Laravel.

It is designed for teams that want a configurable, JSON-friendly builder layer without writing a new controller for every use case.

## Live Demo

https://esbuilder.web.app

## GitHub Repository

https://github.com/elgiborsolution/laravel-form-builder.git

## Table of Contents

- [Features](#features)
- [Installation](#installation)
- [Quick Start](#quick-start)
- [Security](#security)
- [Permissions](#permissions)
- [Upgrading](#upgrading)
- [Documentation](#documentation)
- [Architecture](#architecture)
- [Support](#support)

## Features

- Data Source builder
- API Builder
- Form Builder
- Runtime variables
- Before execute hooks
- After execute listeners
- Parent and child table mapping
- Child update key support
- LOOP_INSERT array handling
- Route parameter expressions
- JSON field auto decoding
- Table-based and custom query data sources
- Filtering, pagination, and automatic ordering
- Import and export
- Validation rules and unique validation
- Soft delete support
- File upload field support
- Package Builder `database_scope` filtering and access validation

## Installation

Requires PHP 8.2+ and Laravel 12 or 13. Read [Security](#security) and grant the
[permissions](#permissions) before exposing the builder.

### 1. Require the package

```bash
composer require elgibor-solution/laravel-form-builder
```

### 2. Install the runtime registry scaffold

```bash
php artisan datasources:install
```

This command creates `app/Runtime/AppRuntimeVariableRegistry.php` only when it does not already exist.
No `AppServiceProvider` changes or manual registry binding are needed.

If you also want the package config published during install, use:

```bash
php artisan datasources:install --publish-config
```

### 3. Publish migrations

```bash
php artisan vendor:publish --provider="ESolution\DataSources\Providers\DataSourcesServiceProvider" --tag=datasources-migrations
```

### 4. Run migrations

```bash
php artisan migrate
```

### 5. Verify route prefix

By default, package routes are registered under the `api` prefix. You can adjust this in `config/datasources.php` or with environment variables such as:

```env
DATASOURCES_ROUTE_PREFIX=api
DATASOURCES_ROUTE_VERSION=
```

### 6. Configure the package database connection

Set the connection the package should use for its models, queries, and migrations:

```env
LARAVEL_FORM_BUILDER_DB_CONNECTION=tenant
```

The package falls back to `DB_CONNECTION` when this variable is not set (resolved in `config/datasources.php`, so `php artisan config:cache` is safe). You can also read the resolved value from config:

```php
config('datasources.database_connection')
```

## Quick Start

1. Create a data source for your table or custom SQL.
2. Create an API config if you need a public dynamic endpoint.
3. Use the form builder to define fields and bind select options.
4. Call the generated endpoint from your frontend or server-to-server integration.
5. Use `X-Tenant` to switch Package Builder scope between `central` and `tenant` records (the authenticated user must be allowed to access that tenant, see [Security](#security)).

Example runtime request:

```http
GET /api/data-source/users-list/query?page=1&per_page=10
```

## Security

Requirements: PHP 8.2+, Laravel 12 or 13. `stancl/tenancy` is optional (only needed for `X-Tenant` / tenant scope).

> **Generated CRUD endpoints have no per-record ownership check by default.** Any user who
> passes the route's auth/permission middleware can read, update or delete any row by id.
> Add a before-execute hook (see *Record ownership* below) for user-owned data.

> **Production: set `LARAVEL_FORM_BUILDER_QUERY_CONNECTION`** to a connection whose DB user has
> `SELECT`-only grants. The SQL keyword filter is defence in depth, not a sandbox.

- **Authentication by default.** Management (builder) routes use `['api', 'auth:api']`
  (`datasources.routes.management.middleware`). Generated runtime APIs (API Builder,
  Upload Builder, Import Builder and data source URLs) use `['api', 'auth:api']` plus
  each config's own `middlewares` (`datasources.routes.dynamic.middleware`). Set the
  dynamic list to `['api']` only if you intentionally publish public APIs, and then add
  auth per config.
- **Permissions.** Every management route also requires an ability (table below), checked
  with Laravel's `Authorize` (`can`) middleware.
- **Raw SQL data sources** are an admin feature (`FormBuilder.DataSources.Create/Edit/Run`).
  Queries must be a single `SELECT`; `;` (multiple statements) and a deny-list of
  keywords/functions (`INTO`, `OUTFILE`, `DUMPFILE`, `LOAD_FILE`, `pg_read_file`, `pg_file_*`,
  `pg_advisory*`, `pg_sleep`, `SLEEP`, `BENCHMARK`, `COPY`, `dblink`, `FOR UPDATE`, ...) are
  rejected on save, on validate/preview and again at runtime (also with SQL comments
  stripped). Set `LARAVEL_FORM_BUILDER_QUERY_CONNECTION` to a
  connection whose DB user only has `SELECT` grants; custom SQL runs there (central scope;
  tenant-scope requests keep the tenant connection), with a statement timeout of
  `LARAVEL_FORM_BUILDER_QUERY_TIMEOUT` seconds (default 15; pgsql `statement_timeout`,
  MySQL `max_execution_time`, MariaDB `max_statement_time`). Database error text is logged and
  replaced by a generic message unless `app.debug` is on.
- **Bound parameters.** `{route}`, `:custom` and `{{ runtime.variables }}` in custom SQL, and
  data source / API filters, are turned into `?` bindings in one pass over the stored SQL.
  A runtime variable is inlined raw only when it is registered with type `identifier` and its
  value matches `^[A-Za-z_][A-Za-z0-9_]*$` (e.g. a tenant table suffix); everything else is bound.
  `table_name`/`columns` accept only `identifier`-typed runtime variables. Request values
  (filters, `:custom` parameters) are always bound as-is and never `{{ }}`-expanded; only
  stored defaults are. `LIKE` filters escape `%` and `_`.
- **Custom API (Table Builder)** external URLs must be http(s) and may not resolve to
  loopback/private/link-local/metadata/reserved ranges (Symfony `IpUtils::PRIVATE_SUBNETS`
  plus 100.64/10, 198.18/15, 224/4, 240/4, multicast; IPv4 embedded in IPv4-mapped/compatible,
  NAT64 `64:ff9b::/96` and 6to4 `2002::/16` IPv6 addresses is checked as IPv4) unless the host is in
  `datasources.custom_api.allowed_hosts` (`LARAVEL_FORM_BUILDER_CUSTOM_API_ALLOWED_HOSTS`).
  The vetted IP is pinned, redirects are not followed, timeouts apply.
- **Error messages.** Database and PHP errors are never echoed: clients get
  `An unexpected error occurred (error id: <uuid>)` and the full error is logged with that id
  (unless `app.debug`).
- **`isDebug=1`** (SQL + EXPLAIN, cache bypass) is honored only when `app.debug` is true
  **and** the user has `FormBuilder.DataSources.Debug`.
- **`X-Tenant`** never initializes tenancy directly: the switch goes through
  `DataSourceConnectionScope`, which requires an authenticated user and is **deny by
  default**: access is granted by your `datasources.select-tenant` gate, else a Tenant
  policy `view`, else when the user's `tenant_id` (`datasources.tenancy.user_tenant_attribute`)
  equals the tenant key. Tenancy is ended after the request. Tenant routes do not use
  stancl's request-data initializer; the catch-all dynamic route sits behind the dynamic
  auth middleware, so nothing is looked up before authentication. Authentication runs before the
  tenant switch, so users/tokens must resolve on the central connection.
- The keyword deny-list is defence in depth, not a sandbox: point
  `LARAVEL_FORM_BUILDER_QUERY_CONNECTION` at a SELECT-only DB user in production.
- **Uploads** are validated against the config's `allowed_extensions`, or the default
  allow-list `datasources.upload_storage.default_allowed_extensions` (images, pdf, office,
  csv/txt). Files are stored under a random name with the extension detected from the
  MIME type, never the client file name.
- **Record ownership (not enforced by default).** Generated update/delete/restore endpoints act on the id in the URL.
  Enforce ownership in a before-execute hook: the resolved id is available as
  `$request->attributes->get('datasources.record_id')`; throw `ApiHookException(403, ...)` to deny.
- **Hook classes** must implement the package hook interface; the class name is checked
  before the container instantiates it. Writing hook/listener PHP files from the builder
  (and the related `artisan make:*` calls) is disabled unless
  `LARAVEL_FORM_BUILDER_ALLOW_HOOK_GENERATION=true` and requires `FormBuilder.Hooks.Create`.
- Runtime query logs contain ids and timings only, never SQL values or request bodies.
- **Paging.** Every `per_page` is capped at `datasources.pagination.max_per_page`
  (`LARAVEL_FORM_BUILDER_MAX_PER_PAGE`, default 100). Exports read rows in chunks.
- **Custom API logs and error responses** keep scheme, host and path only: query strings,
  fragments and `user:pass@` are removed, since any of them may hold a credential.

## Permissions

Machine-readable spec: [`docs/openapi.json`](docs/openapi.json) (OpenAPI 3.1, generated by `composer openapi`; each operation lists its required permission in `x-permission`). Paths use the default `api` prefix; `data-source-tenant/*` routes are absent at runtime unless stancl/tenancy is installed and `routes.tenant.enabled` is true. Runtime endpoints defined in API/import/upload builder rows are served by the catch-all `{dynamicPath}` and `{endpoint}/import*` routes and are not listed individually.

Ability names live in `config/datasources.php` under `permissions` (rename freely; set a key
to `null` to skip that check). With `elgibor-solution/laravel-authentication` v2 they resolve
through role permissions automatically; otherwise define Gates.

```bash
php artisan authentication:sync-permissions \
  FormBuilder.DataSources.View FormBuilder.DataSources.Create FormBuilder.DataSources.Edit \
  FormBuilder.DataSources.Delete FormBuilder.DataSources.Run FormBuilder.DataSources.Debug \
  FormBuilder.Apis.View FormBuilder.Apis.Create FormBuilder.Apis.Edit FormBuilder.Apis.Delete \
  FormBuilder.Forms.View FormBuilder.Forms.Create FormBuilder.Forms.Edit FormBuilder.Forms.Delete \
  FormBuilder.Imports.View FormBuilder.Imports.Create FormBuilder.Imports.Edit FormBuilder.Imports.Delete \
  FormBuilder.Uploads.View FormBuilder.Uploads.Create FormBuilder.Uploads.Edit FormBuilder.Uploads.Delete \
  FormBuilder.Tables.View FormBuilder.Tables.Create FormBuilder.Tables.Edit FormBuilder.Tables.Delete \
  FormBuilder.Tables.Run FormBuilder.DataPickers.View FormBuilder.DataPickers.Create \
  FormBuilder.DataPickers.Edit FormBuilder.DataPickers.Delete FormBuilder.Hooks.Create
```

| Permission | Routes (prefix `api/`) | Allows |
|---|---|---|
| `FormBuilder.DataSources.View` | `GET data-source`, `GET data-source/{id}` (show), `GET data-source/tables`, `GET data-source/tables/{table}/columns`, `POST data-source/export`, `GET runtime-variables` (+ `data-source-tenant/*` equivalents) | List data sources, inspect schema, export |
| `FormBuilder.DataSources.Create` | `POST data-source`, `POST data-source/import` | Create/import data sources (incl. raw SQL) |
| `FormBuilder.DataSources.Edit` | `PUT/PATCH data-source/{id}` | Edit data sources |
| `FormBuilder.DataSources.Delete` | `DELETE data-source/{id}` | Delete data sources |
| `FormBuilder.DataSources.Run` | `POST data-source/query/validate`, `POST data-source/query/columns` | Run/preview ad-hoc SQL |
| `FormBuilder.DataSources.Debug` | `?isDebug=1` on data source/API runtime (with `app.debug`) | See final SQL + EXPLAIN |
| `FormBuilder.Apis.View` | `GET api-config`, `GET api-config/{id}`, `GET data-api-builder/defaults`, `POST data-api-builder/export` | View API configs |
| `FormBuilder.Apis.Create` | `POST api-config`, `POST data-api-builder/import`, `POST data-api-builder/bundle-crud` | Create/import APIs |
| `FormBuilder.Apis.Edit` / `.Delete` | `PUT/PATCH api-config/{id}` / `DELETE api-config/{id}` | Edit / delete APIs |
| `FormBuilder.Forms.View` | `GET form-builder`, `GET form-builder/{code}`, `GET form-builder/id/{id}`, `POST form-builder/export`, `GET form-builder/export-all`, `GET form-builder/docs`, `GET form-builder/postman` | View forms |
| `FormBuilder.Forms.Create` | `POST form-builder`, `POST form-builder/import` | Create/import forms |
| `FormBuilder.Forms.Edit` / `.Delete` | `PUT form-builder/{id}`, `PATCH form-builder/{id}/status` / `DELETE form-builder/{id}` | Edit / delete forms |
| `FormBuilder.Imports.View` | `GET import-builder`, `GET import-builder/{id}`, `GET import-builder/defaults` | View import configs |
| `FormBuilder.Imports.Create` | `POST import-builder`, `POST import-builder/preview` | Create import configs |
| `FormBuilder.Imports.Edit` / `.Delete` | `PUT/PATCH import-builder/{id}` / `DELETE import-builder/{id}` | Edit / delete import configs |
| `FormBuilder.Uploads.View` | `GET upload-builder`, `GET upload-builder/{id}`, `GET upload-builder/defaults`, `POST upload-builder/export` | View upload configs |
| `FormBuilder.Uploads.Create` | `POST upload-builder`, `POST upload-builder/import` | Create upload configs |
| `FormBuilder.Uploads.Edit` / `.Delete` | `PUT/PATCH upload-builder/{id}`, `PATCH upload-builder/{id}/status` / `DELETE upload-builder/{id}` | Edit / delete upload configs |
| `FormBuilder.Tables.View` | `GET table-builder`, `GET table-builder/{id}`, `POST table-builder/export` | View table builders |
| `FormBuilder.Tables.Create` | `POST table-builder`, `POST table-builder/import` | Create table builders |
| `FormBuilder.Tables.Edit` / `.Delete` | `PUT/PATCH table-builder/{id}` / `DELETE table-builder/{id}` | Edit / delete table builders |
| `FormBuilder.Tables.Run` | `POST table-builder/custom-api/test`, `POST table-builder/custom-api/execute` | Call a table's custom API |
| `FormBuilder.DataPickers.View/Create/Edit/Delete` | `data-picker` resource (index+show / store / update / destroy) | Manage data pickers |
| `FormBuilder.Hooks.Create` | builder saves that generate hook/listener classes | Write hook PHP files (also needs `allow_hook_generation`) |

Runtime routes need authentication only (plus each config's middlewares, where you can add
`can:...`): `GET data-source/{id}[/query|/{path}]`, generated API Builder endpoints,
`upload/{endpoint}`, `{endpoint}/import[/test|/stage|/template|/temporary/{uuid}]`.

## Upgrading

### To 2.1

1. **Duplicate picker / table builder codes block the new migration.** It adds unique indexes on
   `data_pickers.code` and `data_table_builders.code` and stops with the duplicate codes listed
   (nothing is deleted). Find them first:
   `SELECT code, COUNT(*) FROM data_table_builders GROUP BY code HAVING COUNT(*) > 1;` (same for
   `data_pickers`), rename or remove the extras, then `php artisan migrate`.
2. `per_page` above 100 is now clamped (raise `LARAVEL_FORM_BUILDER_MAX_PER_PAGE` if needed). The
   Table Builder custom API executor clamps instead of returning 422.

### To 2.0

1. **Auth is now required everywhere.** Management, tenant and dynamic routes default to
   `['api', 'auth:api']`. If your app uses another guard (e.g. Sanctum), set
   `datasources.routes.*.middleware` in the published config.
2. **Grant the permissions** above to your admin roles
   (`php artisan authentication:sync-permissions ...`) or define Gates; otherwise builder
   routes return 403.
3. **Public generated APIs** must now be opted into by setting
   `datasources.routes.dynamic.middleware` to `['api']`.
4. **Custom SQL**: queries containing `;`, `INTO`, `SLEEP`, `COPY`, `FOR UPDATE`, etc. are now
   rejected (also at runtime). Review stored data sources. Optionally set
   `LARAVEL_FORM_BUILDER_QUERY_CONNECTION` to a read-only connection.
5. **`isDebug`** needs `app.debug=true` and `FormBuilder.DataSources.Debug`.
6. **`X-Tenant`** requires an authenticated user allowed by your `datasources.select-tenant`
   gate, a Tenant policy `view`, or a matching `tenant_id` user attribute; otherwise 403.
   Apps that authenticate tenant-local users should define that gate. Apps without
   `stancl/tenancy` get 422 when sending the header.
7. **Uploads** without `allowed_extensions` now only accept the default allow-list, and stored
   file names use the detected extension.
8. **Hook generation** from the builder is off by default; create hook classes in code, or set
   `LARAVEL_FORM_BUILDER_ALLOW_HOOK_GENERATION=true` and grant `FormBuilder.Hooks.Create`.
   Hook classes must implement the package interfaces (`DataSourceBeforeExecuteHookInterface`,
   `AfterExecuteHookInterface`, `BeforeExecuteHookInterface`, `ImportBeforeExecuteHookInterface`,
   `ImportAfterExecuteHookInterface`); duck-typed legacy import hooks are no longer called.
9. Placeholders inside quotes (`'{id}'`, `':name'`) are rejected; remove the quotes, values
   are quoted automatically.
10. Requires Laravel 12 or 13 (dropped 10/11).
11. `{{ runtime.variables }}` inside custom SQL are now bound values. If one is used as an
    identifier (table/column name), register it with type `identifier`.
12. Table Builder custom APIs pointing at internal hosts need
    `LARAVEL_FORM_BUILDER_CUSTOM_API_ALLOWED_HOSTS`.
13. Runtime variables in `table_name` / `columns` must be registered with type `identifier`;
    request values are no longer `{{ }}`-expanded.
14. The tenant route group no longer adds stancl's `InitializeTenancyByRequestData`; tenancy is
    switched by `X-Tenant` through `DataSourceConnectionScope` after authentication.
15. `GET data-source/{id}` with a numeric id is the resource *show* route
    (`FormBuilder.DataSources.View`); run a data source by its non-numeric route path.
16. Custom SQL on `query_connection` gets a statement timeout (`LARAVEL_FORM_BUILDER_QUERY_TIMEOUT`, default 15s).

## Documentation

- [OpenAPI spec](docs/openapi.json)
- [Installation](docs/installation.md)
- [Getting Started](docs/getting-started.md)
- [Runtime Variables](docs/runtime-variables.md)
- [Data Source](docs/data-source.md)
- [Data API Builder](docs/data-api-builder.md)
- [Form Builder](docs/form-builder.md)
- [Import / Export](docs/import-export.md)
- [Authentication](docs/authentication.md)
- [Examples](docs/examples.md)
- [Troubleshooting](docs/troubleshooting.md)
- [FAQ](docs/faq.md)

## Architecture

The package is organized around a small set of backend layers:

- `Controllers` accept management requests for builders and runtime API requests.
- `Models` store the configuration records such as data sources, API configs, listeners, permissions, and mappings.
- `Services` turn configuration into executable queries.
- `Support` classes resolve dynamic routes, database scope, and endpoint lookups.
- `Providers` register routes, migrations, and configuration.

High-level flow:

1. A developer creates a builder configuration.
2. The configuration is persisted in Laravel models and database tables.
3. The runtime route resolver finds the matching API config or data source.
4. The query service validates input, builds SQL or CRUD payloads, and returns the response.

## Support

If you are documenting the package for your team, start with:

1. [Getting Started](docs/getting-started.md)
2. [Data API Builder](docs/data-api-builder.md)
3. [Data Source](docs/data-source.md)
4. [Runtime Variables](docs/runtime-variables.md)

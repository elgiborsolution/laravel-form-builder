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
- [Configuration](#configuration)
- [Quick Start](#quick-start)
- [Security](#security)
- [Permissions](#permissions)
- [Events](#events)
- [Testing](#testing)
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

Requires PHP 8.3+, Laravel 12 or 13 and `elgibor-solution/laravel-support` ^1.1 (installed with the
package). Read [Security](#security) and grant the [permissions](#permissions) before exposing the builder.

### 1. Require the package

```bash
composer require elgibor-solution/laravel-form-builder
```

### 2. Install

```bash
php artisan datasources:install
```

Publishes `config/datasources.php` (kept if it exists; `--force` overwrites it), creates
`app/Runtime/AppRuntimeVariableRegistry.php` only when it does not already exist, and prints the
permissions and next steps. No `AppServiceProvider` changes or manual registry binding are needed.

### 3. Run migrations

Migrations are loaded from the package (publishing them with `--tag=datasources-migrations` is optional):

```bash
php artisan migrate
```

## Configuration

`config/datasources.php`. Routes (all sibling `PackageRoutes::api()` groups of
`elgibor-solution/laravel-support`; defaults keep the 2.x URLs, names and middleware):

```php
'routes' => [
    'enabled' => true,                                   // false: no routes at all
    'prefix' => env('DATASOURCES_ROUTE_PREFIX', 'api'),
    'version' => env('DATASOURCES_ROUTE_VERSION'),
    'name' => 'datasources.',
    'middleware' => ['api', 'auth:api'],                 // management (builder) routes
    'management' => ['reserved_paths' => [/* ... */]],
    'dynamic' => ['prefix' => null, 'middleware' => ['api', 'auth:api']], // generated runtime APIs
    'tenant' => ['enabled' => true, 'middleware' => ['api', 'auth:api']], // data-source-tenant/* (stancl only)
],
```

`ForceDatabaseConnection` is always appended to the management and tenant stacks.

**Responses (optional envelope).** Unchanged by default. With `ELGIBOR_RESPONSE_ENVELOPE=true`
(`config('elgibor.responses.envelope')`, one switch for every Elgibor package) every JSON response of
these routes, including the generated runtime APIs, uses `{status, message, data, errors}` (+ `meta` on
pages): the old body becomes `data` (a `{status, message, data}` body keeps its message), paginators
become `data` + `meta`, errors become `{message, errors}` and not-found answers become **404** (2.x
answers some of them with **400**, kept with the envelope off). Because the runtime catch-all route
answers every URL under its prefix, unknown URLs under it (default `api/...`) then get an envelope 404
instead of the host app's 404. Off (default):

```json
{"status": 200, "message": "Form updated successfully", "data": {"id": 1, "code": "F1"}}
{"error": "Data picker not found"}
```

On:

```json
{"status": 200, "message": "Form updated successfully", "data": {"id": 1, "code": "F1"}, "errors": null}
{"status": 404, "message": "Data picker not found", "data": null, "errors": null}
```

The Postman collection (`GET form-builder/postman`) still describes the 2.x (envelope-off) bodies.

**Tenancy.** `X-Tenant` / `tenant_id` select a tenant database only when laravel-support's
`TenantResolver` allows it: the Gate `elgibor.tenant-access` (`fn ($user, string $tenantId) => ...`)
when defined, else the user's `ELGIBOR_TENANT_USER_ATTRIBUTE` (default `tenant_id`) must equal the
tenant key. See `config/elgibor.php` (`php artisan vendor:publish --tag=elgibor-config`).

**Package database connection.** Set the connection the package should use for its models, queries, and migrations:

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

Requirements: PHP 8.3+, Laravel 12 or 13. `stancl/tenancy` is optional (only needed for `X-Tenant` / tenant scope).

> **Generated CRUD endpoints have no per-record ownership check by default.** Any user who
> passes the route's auth/permission middleware can read, update or delete any row by id.
> Add a before-execute hook (see *Record ownership* below) for user-owned data.

> **Production: set `LARAVEL_FORM_BUILDER_QUERY_CONNECTION`** to a connection whose DB user has
> `SELECT`-only grants. The SQL keyword filter is defence in depth, not a sandbox.

- **Authentication by default.** Management (builder) routes use `['api', 'auth:api']`
  (`datasources.routes.middleware`). Generated runtime APIs (API Builder,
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
  default**: the tenant is looked up first, then its key must pass laravel-support's
  `TenantResolver::allows()` (your `elgibor.tenant-access` gate, else the user's
  `ELGIBOR_TENANT_USER_ATTRIBUTE`, default `tenant_id`). Without a user, only a tenant your own
  service-auth middleware put in the request attribute `elgibor.trusted_tenant` is accepted. Tenancy is ended after the request. Tenant routes do not use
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

Runtime routes need authentication (plus each config's middlewares, where you can add `can:...`):
`GET data-source/{id}[/query|/{path}]`, generated API Builder endpoints, `upload/{endpoint}`,
`{endpoint}/import[/test|/stage|/template|/temporary/{uuid}]`. Generated API Builder endpoints
additionally enforce the config's own permission, described next.

A generated API Builder endpoint whose config has a `permission` (stored in `api_permissions`) also
requires that ability (`Gate::allows`, after the config's own middlewares, before any hook or query):
otherwise 403, or 401 without a user. The permission is read on every request (one indexed lookup),
so changes apply immediately. Configs without a permission are unchanged. `{id}` paths use the
permission of the config for that method; `{id}/restore` uses the POST config's permission. Internal
calls relayed by `table-builder/custom-api/*` go through the same check.

Use a 3-segment `Module.Resource.Action` name (e.g. `Sales.Customers.Create`). With
`elgibor-solution/laravel-authentication`, its `Gate::before` only grants valid 3-segment names, so a
string like `post.create` denies every user unless the app defines a Gate for it.

## Events

`ESolution\DataSources\Events\AfterRunnerApiBuiderEvent` (also aliased as
`App\Events\AfterRunnerApiBuiderEvent` when the app has no such class): dispatched after a successful
API Builder response, only when the API config names an existing listener class (registered on the fly).
Fields: `apiConfig`, `request`, `response` (the JSON response sent, enveloped when
`ELGIBOR_RESPONSE_ENVELOPE` is on), `resolvedId`, `payload`, `result`, `action`, `beforeData`.

## Testing

```bash
composer test            # PHPUnit (SQLite); DB_CONNECTION=mysql|pgsql runs against a real server
composer analyse         # PHPStan level 5 (baseline)
composer openapi:check   # docs/openapi.json up to date
```

`tests/Feature/LegacyResponsesTest.php` pins every management and generated API response of 2.2.1
(envelope off, byte for byte) and its envelope conversion (envelope on). In apps, test against the real
routes with `actingAs($user, 'api')` and grant abilities with `Gate::before` / `Gate::define`.

## Upgrading

3.0 changes the routes config shape (`routes.management.middleware` → `routes.middleware`, new
`routes.enabled`), moves tenant access to laravel-support (`elgibor.tenant-access` gate,
`ELGIBOR_TENANT_USER_ATTRIBUTE`; `tenancy` key, `datasources.select-tenant` gate and Tenant-policy
fallback removed), stops merging the config under `laravel-form-builder` / `data-sources`, drops
`datasources:install --publish-config` and requires PHP 8.3. The response envelope is opt-in. Customized
removed keys throw `LegacyConfigException` until moved. Step by step (and the 2.x notes): [UPGRADE.md](UPGRADE.md).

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

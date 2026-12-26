# elgibor-solution/laravel-form-builder

Backend builder layer for Laravel: stored data sources (table or custom SQL), generated CRUD APIs, form, table, picker, import and upload builders, all configured as JSON rows instead of hand-written controllers. Namespace `ESolution\DataSources`.

## Install

- `composer require elgibor-solution/laravel-form-builder` (PHP ^8.3, Laravel 12/13; pulls in `elgibor-solution/laravel-support` ^1.1). Provider `ESolution\DataSources\Providers\DataSourcesServiceProvider` is auto-discovered.
- `php artisan datasources:install [--force]` publishes `datasources-config` (kept unless `--force`), writes `app/Runtime/AppRuntimeVariableRegistry.php` if missing (never overwritten) and prints permissions + next steps.
- Publish tags: `datasources-config` (`config/datasources.php`), `datasources-migrations`.
- Migrations are **auto-loaded** (`loadMigrationsFrom`); publishing them is optional. Run `php artisan migrate`.
- Env: `LARAVEL_FORM_BUILDER_DB_CONNECTION` (falls back to `DB_CONNECTION`), strongly recommended in production `LARAVEL_FORM_BUILDER_QUERY_CONNECTION` (SELECT-only DB user). Optional: `DATASOURCES_ROUTE_PREFIX` (default `api`), `DATASOURCES_ROUTE_VERSION`, `LARAVEL_FORM_BUILDER_MAX_PER_PAGE`, `LARAVEL_FORM_BUILDER_QUERY_TIMEOUT`, `LARAVEL_FORM_BUILDER_CUSTOM_API_ALLOWED_HOSTS`, `LARAVEL_FORM_BUILDER_UPLOAD_DISK`, `LARAVEL_FORM_BUILDER_ALLOW_HOOK_GENERATION`.
- `stancl/tenancy` ^3.8 is optional (only for `X-Tenant` / tenant scope and the `data-source-tenant/*` routes).

## Public API

No facade. Apps mostly use HTTP routes; PHP extension points:

| Class | Purpose |
|---|---|
| `Contracts\RuntimeVariableRegistryInterface` | `all()`, `has($key)`, `get($key)`, `resolve($key)`: values for `{{ runtime.variables }}`. App implementation: `App\Runtime\AppRuntimeVariableRegistry`. |
| `Contracts\BeforeExecuteHookInterface` | `handle(array &$payload, ApiConfig $apiConfig, Request $request): void` before an API Builder operation (throw `Exceptions\ApiHookException` to deny). |
| `Contracts\DataSourceBeforeExecuteHookInterface` / `AfterExecuteHookInterface` | Before/after a data source runs (`AfterExecuteHookInterface::handle(Request, DataSource, mixed $data): mixed`). |
| `Contracts\ImportBeforeExecuteHookInterface` / `ImportAfterExecuteHookInterface` | Before/after an Import Builder run. |
| `Contracts\DatabaseDriver` | SQL dialect driver (quoting, pagination, EXPLAIN). |
| Models | `DataSource`, `DataSourceParameter`, `ApiConfig`, `ApiTable`, `ApiHook`, `ApiListener`, `ApiPermission`, `FormBuilder`, `DataPicker`, `DataTableBuilder`, `ImportConfig`, `ImportTable`, `ImportStagingBatch`, `ImportStagingRecord`, `UploadConfig` (all in `Models\`). |
| `Http\Middleware\ForceDatabaseConnection` | Route middleware: `ForceDatabaseConnection:<connection>` forces a connection; without an argument it selects the `X-Tenant` tenant through `Support\DataSourceConnectionScope`. |

Routes (prefix `{prefix}/{version}`, default `api/`), registered as sibling laravel-support `PackageRoutes::api('datasources', ...)` groups (management, tenant, dynamic). Management middleware `routes.middleware` (`['api','auth:api']`) + `ForceDatabaseConnection` (appended in code); abilities are the `permissions` config keys. Every JSON body goes through `Http\Responds` (envelope off: the legacy `JsonResponse`; on: the envelope, only on this package's routes):

| Method | Path | Ability | Purpose |
|---|---|---|---|
| apiResource | `data-source`, `data-picker`, `table-builder`, `api-config`, `import-builder`, `upload-builder` | `<Resource>.View` (index/show), `.Create` (store), `.Edit` (update), `.Delete` (destroy) | Builder CRUD |
| GET | `data-source/tables`, `data-source/tables/{table}/columns`, `runtime-variables` | `FormBuilder.DataSources.View` | Schema + runtime variable list |
| POST | `data-source/query/validate`, `data-source/query/columns` | `FormBuilder.DataSources.Run` | Preview ad-hoc SQL |
| POST | `data-source/export` / `data-source/import` | `DataSources.View` / `DataSources.Create` | Export / import |
| GET | `data-source/{id}/query`, `data-source/{id}/{path}`, and `data-source/{id}` for **non-numeric** `{id}` only | auth only (+ the data source's own middlewares) | Run a saved data source. A numeric `data-source/{id}` hits the resource `show` route instead (`FormBuilder.DataSources.View`, returns the config, not results) |
| GET/POST | `data-api-builder/defaults`, `.../export` / `.../import`, `.../bundle-crud` | `Apis.View` / `Apis.Create` | API builder helpers |
| GET/POST | `import-builder/defaults` / `import-builder/preview` | `Imports.View` / `Imports.Create` | Import builder helpers |
| GET/POST/PATCH | `upload-builder/defaults`, `.../export` / `.../import` / `upload-builder/{id}/status` | `Uploads.View` / `Uploads.Create` / `Uploads.Edit` | Upload builder helpers |
| GET/POST/PUT/PATCH/DELETE | `form-builder`, `form-builder/{code}`, `form-builder/id/{id}`, `{id}`, `{id}/status`, `export`, `export-all`, `import`, `docs`, `postman` | `Forms.View/Create/Edit/Delete` | Form builder (see README Permissions table) |
| POST | `table-builder/custom-api/test`, `.../execute` | `FormBuilder.Tables.Run` | Call a table's outbound custom API |
| POST | `table-builder/export` / `table-builder/import` | `Tables.View` / `Tables.Create` | Export / import |
| * | `data-source-tenant/*` | same as `data-source/*` (incl. numeric `{id}` → `show`) | Only when `routes.tenant.enabled` and stancl/tenancy is installed |
| * | `{endpoint}/import[/test\|/stage\|/template\|/temporary/{uuid}]`, `upload/{endpoint}`, catch-all `{dynamicPath}` | auth only (`routes.dynamic.middleware`) + each config's middlewares | Generated runtime APIs |

Full spec of every route (request/response schemas, `x-permission`): `docs/openapi.json` (default `api` prefix; generated runtime endpoints appear only as the catch-all `{dynamicPath}` / `{endpoint}/import*` routes). `GET form-builder/postman` still streams a Postman collection generated in `FormBuilderController::buildPostmanCollection()` (form-builder endpoints only; omits `GET form-builder/id/{id}` and `PATCH form-builder/{id}/status`; hard-codes `/api`, no `Authorization` header).

## Config (`config/datasources.php`, key `datasources` only)

- `database_connection`: connection for package models/queries.
- `middleware_connections.rules`: middleware signature → connection forced before it runs.
- `cache`: TTLs for dynamic API/upload config lookups.
- `default_api_middlewares`: default middlewares for API configs that set none (also returned by `data-api-builder/defaults`).
- `pagination.max_per_page`: cap for every client `per_page` (default 100).
- `upload_storage`: disk, base path, default allowed extensions.
- `routes`: `enabled`, `prefix`, `version`, `name`, `middleware` (management), `management.reserved_paths`, `dynamic.{prefix,middleware}`, `tenant.{enabled,middleware}`.
- Tenancy: none here; laravel-support `config/elgibor.php` `tenancy` (gate `elgibor.tenant-access`, `ELGIBOR_TENANT_USER_ATTRIBUTE`). Envelope: `elgibor.responses.envelope` (`ELGIBOR_RESPONSE_ENVELOPE`, default off).
- `permissions`: key → ability map (below); `null` skips that check.
- `query_connection`, `query_timeout`: connection + statement timeout for custom SQL.
- `custom_api.allowed_hosts`, `custom_api.timeout`: Table Builder outbound HTTP.
- `allow_hook_generation`: allow writing hook/listener PHP from HTTP (default false).

## Permissions

`FormBuilder.DataSources.{View,Create,Edit,Delete,Run,Debug}`, `FormBuilder.Apis.{View,Create,Edit,Delete}`, `FormBuilder.Forms.{View,Create,Edit,Delete}`, `FormBuilder.Imports.{View,Create,Edit,Delete}`, `FormBuilder.Uploads.{View,Create,Edit,Delete}`, `FormBuilder.Tables.{View,Create,Edit,Delete,Run}`, `FormBuilder.DataPickers.{View,Create,Edit,Delete}`, `FormBuilder.Hooks.Create`.
Checked by route `Authorize` middleware (`DataSourcesServiceProvider::can()`), the form-builder fallback in `ApiController`, `DataQueryService::debugAllowed()` (`Debug`) and `Support\HookGeneration::authorize()` (`Hooks.Create`). Tenant selection is authorized by laravel-support's `TenantResolver::allows()` (gate `elgibor.tenant-access`, else the user's tenant attribute).

## Events

- `Events\AfterRunnerApiBuiderEvent` (aliased to `App\Events\AfterRunnerApiBuiderEvent` if the app has none): dispatched by `Services\AfterHitApiDispatcher` after a **successful** API Builder response, only when the API config names a listener class that exists (the listener is registered on the fly). Fields: `apiConfig`, `request`, `response` (enveloped when the envelope is on), `resolvedId`, `payload`, `result`, `action` (create/update/delete...), `beforeData`.
- No webhooks/callbacks.

## Testing in apps

No fake yet. Use Orchestra Testbench / feature tests against the real routes: `actingAs($user, 'api')`, grant abilities with `Gate::before`/`Gate::define` (or laravel-authentication role permissions), run the package migrations. For Table Builder custom APIs use `Http::fake` for the external host (allow it in `custom_api.allowed_hosts` if it resolves to a private IP). This repo's `tests/Support/FakeTenancy.php` shows how to stand in for stancl tenancy.

## Invariants (do not break)

- Both envelope modes: off = byte-identical 2.2.1 bodies and status codes (incl. the HTTP 400 "not found" answers; pinned by `tests/Feature/LegacyResponsesTest.php` + `tests/Fixtures/legacy/responses.json`, never re-record to make a change pass); on = `Http\Responds` envelope. New JSON responses go through `Responds::json()` (`Responds::notFound()` for the legacy 400s).
- Never read `X-Tenant`/`tenant_id` for authorization: they only select; access is `TenantResolver::allows()` on the looked-up tenant key (resolve the scoped resolver per use, never inject it into a singleton); background work uses `TenantResolver::runAs()`.
- Tenant selection (`X-Tenant`) is authorized only through `Support\DataSourceConnectionScope`: `ForceDatabaseConnection` runs it on the management, tenant and import route groups (after auth), and `ApiController::handleRequest` runs it for the catch-all dispatcher. Controllers must not call `tenancy()->initialize()` / `end()` directly or trust the raw header.
- Every management route keeps its `permissions` ability; runtime routes stay behind `routes.dynamic.middleware` (auth by default). New routes add a config key, never a hard-coded ability string. Abilities are `Module.Resource.Action`.
- Custom SQL: single `SELECT`, keyword deny-list, all request values bound (`?`); identifiers only from allow-listed `identifier` runtime variables. No `*Raw` with request data.
- Outbound custom API goes through `Support\OutboundUrlGuard` (private ranges blocked, IP pinned, no redirects, timeouts); logs keep scheme/host/path only.
- Every `per_page` goes through `Support\PerPage` (capped). Exports read in chunks; XLSX is streamed.
- Errors to clients go through `Support\SafeError` (no SQL/PHP text unless `app.debug`).
- No runtime `env()` outside `config/datasources.php`.
- Released migrations are immutable: schema changes need a new, rerun-safe migration; never delete user data in a migration.

## Working on this repo

- `composer install`, then `composer test` (PHPUnit; `tests/Unit`, `tests/Feature`, helpers in `tests/Support`).
- `composer openapi` regenerates `docs/openapi.json` (dedoc/scramble via Testbench, `tools/openapi.php`); `composer openapi:check` fails if it is stale (CI, PHP 8.4/Laravel 13 cell). Rerun after changing routes, controllers, validation rules or models, and regenerate on Laravel 13: Laravel 12 types some untyped JSON responses differently.
- `composer analyse` (PHPStan level 5, `phpstan-baseline.neon`; fix new findings instead of baselining), `vendor/bin/esol-lint readme README.md`, `composer validate --strict`, `composer audit`.
- CI (`.github/workflows/ci.yml`): PHP 8.3/8.4 × Laravel 12/13 on SQLite (PHPStan, README lint and `openapi:check` in the 8.4/13 cell), plus `tests/Feature/DecimalFilterTest.php` on PostgreSQL 16 and MySQL 8.
- CHANGELOG.md (Keep a Changelog) entry for every change; SemVer, tags without prefix (`3.0.0`). Breaking change → major + UPGRADE.md section.

# Changelog

All notable changes to this project are documented here. Format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versions follow SemVer.

## [3.0.1] - 2026-12-28

### Security
- Generated API Builder endpoints now enforce the config's `permission` (`api_permissions`): the caller
  needs that ability, checked after the config's own middlewares and before any hook or query (403, or
  401 without a user). Configs without a permission behave as before. Applies to every way the config
  is reached (exact path, `{id}` and `{id}/restore` paths, internal `table-builder/custom-api/*` relays).
- The permission is read on every request, so changes apply immediately. New migration: index on
  `api_permissions.api_config_id` (added only where missing). See [UPGRADE.md](UPGRADE.md#from-300-to-301)
  for permission name format.

## [3.0.0] - 2026-12-26

### Breaking
See [UPGRADE.md](UPGRADE.md#from-2x-to-30).
- Requires `elgibor-solution/laravel-support` ^1.1 and PHP ^8.3 (Laravel 12/13 unchanged).
- Routes config: `routes.management.middleware` → `routes.middleware`; new `routes.enabled`. Every group
  (management, tenant, dynamic) is a sibling laravel-support `PackageRoutes::api()` group. Default URLs,
  route names and middleware are unchanged.
- Tenant selection is authorized by laravel-support's `TenantResolver` (Gate `elgibor.tenant-access`
  receiving the tenant key, else `ELGIBOR_TENANT_USER_ATTRIBUTE`). Removed: config `tenancy`
  (`user_tenant_attribute`), the `datasources.select-tenant` gate and the Tenant-policy `view` fallback.
- Customized removed keys throw `LegacyConfigException` (maintenance commands and `datasources:install` only warn).
- Config is no longer merged under the aliases `laravel-form-builder` and `data-sources`.
- `datasources:install` always publishes the config; `--publish-config` removed, `--force` added.

### Added
- Optional response envelope (`ELGIBOR_RESPONSE_ENVELOPE=true`): every JSON response of the management and
  generated runtime APIs becomes `{status, message, data, errors}` (+ `meta` on pages), errors render as
  the envelope, legacy "not found" 400s become 404, unknown URLs under the runtime prefix get an envelope
  404. Off (default) answers byte-identically to 2.2.1 (golden tests).
- Requests without a user may select the tenant set by the app in the request attribute `elgibor.trusted_tenant`.
- `datasources:install` prints the permissions and next steps.
- PHPStan level 5 with baseline (`composer analyse`), README headings lint, CI on PHP 8.3/8.4 × Laravel 12/13,
  Dependabot, CODEOWNERS, UPGRADE.md.

## [2.2.1] - 2026-12-26

### Changed
- License is Apache-2.0 everywhere: `composer.json` and the LICENSE file now agree.

## [2.2.0] - 2026-12-26

### Added
- `docs/openapi.json`: OpenAPI 3.1 spec of every package route (request/response schemas, bearer auth, required permission per operation in `x-permission`), generated with dedoc/scramble (dev-only, pinned `0.13.55`) by `tools/openapi.php`.
- `composer openapi` (regenerate) and `composer openapi:check` (fails on drift; runs in CI on PHP 8.4 / Laravel 13).
- One-line PHPDoc summaries on form, import, upload builder, runtime-variable and table-builder custom-API controller methods, and `#[BodyParameter]` attributes on form/upload builder store, update and status actions (their validation runs through manually built rule sets Scramble cannot see). Attributes are inert at runtime.

### Removed
- `docs/postman/data-sources-management.postman_collection.json` (static, covered only data picker and table builder); use `docs/openapi.json`. The `GET form-builder/postman` endpoint is unchanged.

## [2.1.1] - 2026-12-26

### Added
- `AGENTS.md`, `CLAUDE.md` and `llms.txt`: concise package reference for developers and AI agents (install, routes and abilities, config keys, events, invariants such as tenant selection only through `DataSourceConnectionScope`).

### Changed
- `docs/form-builder.md` now states what the Postman collections cover: the generated `GET form-builder/postman` collection omits `form-builder/id/{id}` and `form-builder/{id}/status`, both collections assume the `/api` prefix and need a bearer token added.

No code or config changes; the `permissions` list was checked against every ability the routes and gates use and already matches.

## [2.1.0] - 2026-12-26

### Added
- `datasources.pagination.max_per_page` (`LARAVEL_FORM_BUILDER_MAX_PER_PAGE`, default 100). Every client `per_page` (runtime data sources, form / upload / import builder lists, import staging records, Table Builder custom API) is clamped to it, so a client can no longer request an unbounded page.
- Migration adding unique indexes on `data_pickers.code` and `data_table_builders.code`. It refuses to run, listing the codes, when duplicates exist; it never deletes data. Create/update already validate `unique`.

### Fixed
- Paginated custom SQL data sources without a count query counted rows by loading the whole result set into PHP; they now run `COUNT(*)` in the database (on MySQL/MariaDB, queries whose columns share a name, e.g. `SELECT *` over a join, fall back to the previous full-read count).
- Builder exports (form, table, data source, API, upload) read rows lazily in chunks instead of loading the full table at once.
- XLSX imports stream worksheets and shared strings with `XMLReader` (one row at a time) instead of parsing each sheet into one in-memory XML document. A truncated or malformed sheet now fails instead of being partly imported.
- Table Builder custom API logs and error responses no longer contain query strings, fragments or URL credentials (previously only a few parameter names were redacted).
- `DatabaseConnection` no longer calls `env()` at runtime (returned null under `config:cache`); the `LARAVEL_FORM_BUILDER_DB_CONNECTION` / `DB_CONNECTION` fallback lives in `config/datasources.php`.
- Data Picker and Table Builder controllers no longer call `tenancy()->initialize()` / `end()` from the raw `X-Tenant` header. The tenant is selected only by the route middleware, which checks the user belongs to the tenant; the Table Builder no longer ended the middleware's tenancy mid-request.

## [2.0.2] - 2026-12-26

### Fixed
- Data source filters and custom SQL parameters of type `float` / `numeric` / `decimal` are no longer cast to float before binding (which bound e.g. `1.2345678901235E+14` and missed rows such as `123456789012345.67`). The value must be a plain decimal (optional leading `-`, digits, optional fraction; no exponent, NaN/INF or separators) and is bound as an exact string; other input returns 422. `integer` filters still cast to int.
- On PostgreSQL, decimal filter and custom SQL parameters are bound as `CAST(? AS numeric)` so they compare by value with integer columns too (`qty = '5.0'` matches 5, `'5.5'` matches nothing instead of failing with 22P02). MySQL already compares numeric strings by value.
- `LIKE`/contains filters on `float`/`numeric`/`decimal` parameters take the raw text (e.g. partial input `12.`) without number validation. Empty optional custom parameters still bind `0`.

### Added
- CI runs the decimal filter tests on PostgreSQL 16 and MySQL 8 (`DB_CONNECTION=pgsql|mysql` in the test suite).

## [2.0.1] - 2026-12-25

### Fixed
- Import custom parameters of type `decimal` are no longer cast to float (which dropped digits, e.g. `123456789012345.678901`). The value must be a plain decimal (optional leading `-`, digits, optional fraction) and is kept as a string; other input is rejected with a validation error. `float` parameters are unchanged.

## [2.0.0] - 2026-12-25

### Security
- Management, tenant and dynamic (generated API / upload / import / data source runtime)
  routes now default to `['api', 'auth:api']`.
- Every management route requires a `FormBuilder.<Resource>.<Action>` ability; names are
  configurable in `datasources.permissions`.
- Custom SQL: single `SELECT` only, `;` and a keyword/function deny-list rejected on save,
  validate/preview and at runtime; optional read-only `datasources.query_connection`;
  database error text no longer returned to clients (unless `app.debug`).
- Data source / API queries use real PDO bindings: `{route}`, `:custom`, `{{ runtime }}`
  values and filters become `?` parameters in a single pass (`PDO::quote` string building removed).
  Runtime variables are inlined only when registered as `identifier` and identifier-shaped.
- Table Builder custom API: SSRF guard (http/https only, private/loopback/link-local/metadata
  ranges blocked unless allow-listed, pinned IP, no redirects, timeouts).
- Database/PHP error text replaced by a generic message with a logged error id.
- `isDebug` requires `app.debug` and `FormBuilder.DataSources.Debug`.
- `X-Tenant` switches tenants only through `DataSourceConnectionScope` (authenticated user,
  deny by default unless the `datasources.select-tenant` gate, a Tenant policy or the user's
  `tenant_id` allows it) and tenancy is ended after the request.
- Placeholders wrapped in quotes and PostgreSQL `U&` escapes are rejected; array values for
  placeholders return 422 instead of 500.
- Uploads: default extension allow-list, MIME-detected extension, random file names.
- Hook classes are type-checked before instantiation; hook file generation / artisan calls
  from HTTP are off in production and need `FormBuilder.Hooks.Create`.
- Runtime query logs no longer include request bodies or SQL values.
- Form Builder requests reaching the dynamic fallback route get the same auth + permission
  checks as the management routes.
- SSRF guard parses addresses with `inet_pton`, checks IPv4 embedded in IPv6
  (mapped/compatible/NAT64/6to4) and blocks reserved/multicast ranges via `IpUtils`.
- Catch-all dynamic route moved inside the dynamic auth middleware group; tenant routes no
  longer use stancl's request-data initializer; tenant scope uses the request's guard.
- SQL deny-list also scans comment-stripped SQL; `pg_advisory*` and `pg_file_*` denied;
  statement timeout on `query_connection` (`datasources.query_timeout`, default 15s).
- `table_name` / `columns` runtime variables must be `identifier`-typed; request values are
  never runtime-expanded; `LIKE` wildcards escaped.
- Import Builder mappings: table/column names must be plain identifiers that exist in the
  target table (`Schema::getColumnListing` on the execution connection); runtime also rejects
  non-identifier columns from older stored configs.
- `allow_hook_generation` defaults to `false`; numeric `GET data-source/{id}` hits the
  permission-checked show route.

### Added
- `datasources.permissions`, `datasources.query_connection`, `datasources.query_timeout`, `datasources.tenancy.user_tenant_attribute`, `datasources.allow_hook_generation`,
  `datasources.upload_storage.default_allowed_extensions`, `datasources.custom_api`, `datasources.routes.tenant.middleware`.
- `datasources.record_id` request attribute for ownership checks in before-execute hooks.
- Testbench/PHPUnit test setup (`composer test`), feature tests for the above, GitHub Actions CI.

### Fixed
- Fresh installs failed on the duplicate `data_source_parameters.operator` migration.
- After-hit listeners were never called when `App\Events\AfterRunnerApiBuiderEvent` was the
  package alias.

### Changed
- Requires Laravel 12 or 13 (`illuminate/*` `^12.0|^13.0`), PHP `^8.2`. `stancl/tenancy` is a
  suggested dependency.

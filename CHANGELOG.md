# Changelog

All notable changes to this project are documented here. Format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versions follow SemVer.

## [Unreleased] - 2.0.0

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

### Added
- `datasources.permissions`, `datasources.query_connection`, `datasources.tenancy.user_tenant_attribute`, `datasources.allow_hook_generation`,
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

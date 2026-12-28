# Upgrade guide

## From 3.0.0 to 3.0.1

API Builder configs that have a `permission` now require it at runtime. Before upgrading, make sure the
users who call those endpoints hold the ability (e.g. `authentication:sync-permissions <ability>` and a
role grant), or clear the permission on configs that should stay open to any authenticated user.

Use 3-segment `Module.Resource.Action` names. With `elgibor-solution/laravel-authentication`, other
formats (such as `post.create`) are granted to nobody unless the app defines its own Gate for them:
rename those permissions or define the Gate before upgrading.

Run `php artisan migrate`: 3.0.1 adds an index on `api_permissions.api_config_id` where the database
does not already have one (PostgreSQL, SQLite).

## From 2.x to 3.0

Requires elgibor-solution/laravel-support ^1.1 (installed with the package), PHP ^8.3, Laravel 12 or 13.

### Config

Republish or edit `config/datasources.php`:

```diff
 'routes' => [
+    'enabled' => true,
     'prefix' => env('DATASOURCES_ROUTE_PREFIX', 'api'),
     'version' => env('DATASOURCES_ROUTE_VERSION'),
     'name' => 'datasources.',
+    'middleware' => ['api', 'auth:api'],
     'management' => [
-        'middleware' => ['api', 'auth:api'],
         'reserved_paths' => [/* unchanged */],
     ],
     'dynamic' => [/* unchanged */],
     'tenant' => [/* unchanged */],
 ],
-
-'tenancy' => [
-    'user_tenant_attribute' => 'tenant_id',
-],
```

Default URLs, route names and middleware are unchanged. Customized removed keys
(`routes.management.middleware`, `tenancy.user_tenant_attribute`) throw `LegacyConfigException` until they
are moved (HTTP, queue workers, scheduled commands, `route:cache`, `config:cache`); only maintenance commands
(`package:discover`, `vendor:publish`, `config:clear`, `datasources:install`, ...) warn. Untouched old
defaults are ignored. A published 2.x file that lacks `routes.prefix` entirely also throws.

The config is no longer merged under the aliases `laravel-form-builder` and `data-sources`: read
`config('datasources.*')` only.

### Tenancy

Tenant selection (`X-Tenant` header, or `tenant_id` with `database_scope=tenant`) is authorized by
elgibor-solution/laravel-support's `TenantResolver` (`config/elgibor.php`, `tenancy`):

```diff
- Gate::define('datasources.select-tenant', fn ($user, $tenant) => $user->tenants->contains($tenant));
+ Gate::define('elgibor.tenant-access', fn ($user, string $tenantId) => $user->tenants->contains('id', $tenantId));
```

- The gate receives the tenant **key string**, not the tenant model.
- The `datasources.select-tenant` gate and the Tenant policy `view` fallback are no longer consulted.
- Without a gate the user's `ELGIBOR_TENANT_USER_ATTRIBUTE` (default `tenant_id`; was
  `datasources.tenancy.user_tenant_attribute`) must equal the tenant key.
- Requests without a user may only select the tenant your own service-auth middleware put in the request
  attribute `elgibor.trusted_tenant`.

### Responses (optional)

Unchanged by default (byte-identical to 2.2.1, including the HTTP 400 "not found" answers). With
`ELGIBOR_RESPONSE_ENVELOPE=true` every JSON response of the management and generated runtime APIs is the
envelope:

```diff
- {"status": 200, "message": "Form updated successfully", "data": {"id": 1}}
+ {"status": 200, "message": "Form updated successfully", "data": {"id": 1}, "errors": null}
- {"data": [{"id": 1}]}
+ {"status": 200, "message": "OK", "data": [{"id": 1}], "errors": null}
- {"current_page": 1, "data": [{"id": 1}], "per_page": 10, "total": 1, "last_page": 1, ...}
+ {"status": 200, "message": "OK", "data": [{"id": 1}], "errors": null, "meta": {"current_page": 1, "per_page": 10, "total": 1, "last_page": 1}}
- HTTP 400 {"error": "Data picker not found"}
+ HTTP 404 {"status": 404, "message": "Data picker not found", "data": null, "errors": null}
- HTTP 422 {"status": 422, "error": "Invalid parent operation.", "message": "Invalid parent operation."}
+ HTTP 422 {"status": 422, "message": "Invalid parent operation.", "data": null, "errors": null}
- HTTP 500 {"message": "Server Error"}
+ HTTP 500 {"status": 500, "message": "Server error.", "data": null, "errors": null}
```

- `error` keys disappear (`message` = old message, else old error); validation maps stay in `errors`.
- The runtime catch-all route answers every URL under its prefix: unknown URLs under it (default `api/...`)
  get an envelope 404 instead of your app's 404 page/JSON.
- `AfterRunnerApiBuiderEvent::$response` is the enveloped response.
- The Postman collection (`GET form-builder/postman`) still describes the envelope-off bodies.
- Package services called from your own routes keep the 2.x bodies.

### Commands

```diff
- php artisan datasources:install --publish-config
+ php artisan datasources:install          # always publishes config/datasources.php (kept if present)
+ php artisan datasources:install --force  # overwrite config/datasources.php
```

`app/Runtime/AppRuntimeVariableRegistry.php` is still created only when missing (never overwritten).

## From 1.x to 2.x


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


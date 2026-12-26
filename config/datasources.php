<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Package Database Connection
    |--------------------------------------------------------------------------
    |
    | Default connection used by the package itself for its own models,
    | queries, validation checks, and runtime API execution.
    |
    */
    'database_connection' => env('LARAVEL_FORM_BUILDER_DB_CONNECTION', env('DB_CONNECTION')),

    /*
    |--------------------------------------------------------------------------
    | Middleware Connection Overrides
    |--------------------------------------------------------------------------
    |
    | Map middleware signatures to a database connection name that should be
    | forced before that middleware executes.
    |
    | Examples:
    |   'auth:*'   => env('LARAVEL_FORM_BUILDER_AUTH_DB_CONNECTION'),
    |   'passport' => env('LARAVEL_FORM_BUILDER_PASSPORT_DB_CONNECTION'),
    |   'sanctum'  => env('LARAVEL_FORM_BUILDER_SANCTUM_DB_CONNECTION'),
    |   'jwt.auth' => env('LARAVEL_FORM_BUILDER_JWT_DB_CONNECTION'),
    |
    */
    'middleware_connections' => [
        'rules' => [
            'auth:*' => env('LARAVEL_FORM_BUILDER_AUTH_DB_CONNECTION'),
            'passport' => env('LARAVEL_FORM_BUILDER_PASSPORT_DB_CONNECTION'),
            'sanctum' => env('LARAVEL_FORM_BUILDER_SANCTUM_DB_CONNECTION'),
            'jwt.auth' => env('LARAVEL_FORM_BUILDER_JWT_DB_CONNECTION'),
        ],
    ],

    'cache' => [
        'dynamic_api_ttl' => 60,
        'dynamic_upload_ttl' => 60,
    ],

    'default_api_middlewares' => ['auth:api'],

    // Upper bound for a client-supplied `per_page` on every paginated endpoint.
    'pagination' => [
        'max_per_page' => (int) env('LARAVEL_FORM_BUILDER_MAX_PER_PAGE', 100),
    ],

    'upload_storage' => [
        'disk' => env('LARAVEL_FORM_BUILDER_UPLOAD_DISK', env('FILESYSTEM_DISK', 'local')),
        'base_path' => env('LARAVEL_FORM_BUILDER_UPLOAD_BASE_PATH', 'uploads/general'),
        // Used when an Upload Builder config has no allowed_extensions.
        'default_allowed_extensions' => [
            'jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'csv', 'txt',
            'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Routes
    |--------------------------------------------------------------------------
    |
    | Every group is a sibling elgibor-solution/laravel-support
    | PackageRoutes::api() group under prefix (+ version). 'enabled' => false
    | registers no routes. ForceDatabaseConnection is appended to the
    | management and tenant stacks in code.
    |
    */
    'routes' => [
        'enabled' => true,
        'prefix' => env('DATASOURCES_ROUTE_PREFIX', 'api'),
        'version' => env('DATASOURCES_ROUTE_VERSION'),
        'name' => 'datasources.',

        // Builder/admin (management) routes. Every route additionally requires
        // the matching ability from `permissions` below.
        'middleware' => ['api', 'auth:api'],

        'management' => [
            'reserved_paths' => [
                'data-source',
                'data-picker',
                'table-builder',
                'api-config',
                'form-builder',
            ],
        ],

        // Generated runtime APIs (API Builder, Upload Builder, Import Builder
        // and data source runtime URLs). Each config's own middlewares are
        // appended. Set to ['api'] only if you intentionally expose public APIs.
        // The catch-all dispatcher answers every other URL under this prefix.
        'dynamic' => [
            'prefix' => null,
            'middleware' => ['api', 'auth:api'],
        ],

        // data-source-tenant/* routes (registered only with stancl/tenancy).
        'tenant' => [
            'enabled' => true,
            'middleware' => ['api', 'auth:api'],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Tenant access (X-Tenant / tenant_id with database_scope=tenant)
    |--------------------------------------------------------------------------
    |
    | Decided by elgibor-solution/laravel-support's TenantResolver
    | (config/elgibor.php `tenancy`): the Gate `elgibor.tenant-access` when
    | defined, else the user's ELGIBOR_TENANT_USER_ATTRIBUTE must equal the
    | tenant key. Otherwise 403. (The 2.x `tenancy` key is removed.)
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Permissions (Module.Resource.Action)
    |--------------------------------------------------------------------------
    |
    | Abilities checked with Laravel's `can` middleware on the management
    | routes. Rename to match your app; set a key to null to skip that check.
    |
    */
    'permissions' => [
        'data_sources_view' => 'FormBuilder.DataSources.View',
        'data_sources_create' => 'FormBuilder.DataSources.Create',
        'data_sources_edit' => 'FormBuilder.DataSources.Edit',
        'data_sources_delete' => 'FormBuilder.DataSources.Delete',
        'data_sources_run' => 'FormBuilder.DataSources.Run',
        'data_sources_debug' => 'FormBuilder.DataSources.Debug',
        'apis_view' => 'FormBuilder.Apis.View',
        'apis_create' => 'FormBuilder.Apis.Create',
        'apis_edit' => 'FormBuilder.Apis.Edit',
        'apis_delete' => 'FormBuilder.Apis.Delete',
        'forms_view' => 'FormBuilder.Forms.View',
        'forms_create' => 'FormBuilder.Forms.Create',
        'forms_edit' => 'FormBuilder.Forms.Edit',
        'forms_delete' => 'FormBuilder.Forms.Delete',
        'imports_view' => 'FormBuilder.Imports.View',
        'imports_create' => 'FormBuilder.Imports.Create',
        'imports_edit' => 'FormBuilder.Imports.Edit',
        'imports_delete' => 'FormBuilder.Imports.Delete',
        'uploads_view' => 'FormBuilder.Uploads.View',
        'uploads_create' => 'FormBuilder.Uploads.Create',
        'uploads_edit' => 'FormBuilder.Uploads.Edit',
        'uploads_delete' => 'FormBuilder.Uploads.Delete',
        'tables_view' => 'FormBuilder.Tables.View',
        'tables_create' => 'FormBuilder.Tables.Create',
        'tables_edit' => 'FormBuilder.Tables.Edit',
        'tables_delete' => 'FormBuilder.Tables.Delete',
        'tables_run' => 'FormBuilder.Tables.Run',
        'pickers_view' => 'FormBuilder.DataPickers.View',
        'pickers_create' => 'FormBuilder.DataPickers.Create',
        'pickers_edit' => 'FormBuilder.DataPickers.Edit',
        'pickers_delete' => 'FormBuilder.DataPickers.Delete',
        'hooks_create' => 'FormBuilder.Hooks.Create',
    ],

    /*
    |--------------------------------------------------------------------------
    | Raw SQL data sources
    |--------------------------------------------------------------------------
    |
    | query_connection: optional read-only connection used to execute custom
    | SQL data sources (validate/preview and runtime). Strongly recommended:
    | point it at a DB user with SELECT-only grants.
    |
    */
    'query_connection' => env('LARAVEL_FORM_BUILDER_QUERY_CONNECTION'),

    // Statement timeout (seconds) applied to query_connection; 0 disables.
    'query_timeout' => (int) env('LARAVEL_FORM_BUILDER_QUERY_TIMEOUT', 15),

    /*
    |--------------------------------------------------------------------------
    | Table Builder custom API (outbound HTTP)
    |--------------------------------------------------------------------------
    |
    | External custom API URLs may not resolve to private, loopback, link-local
    | or metadata addresses unless the host is listed in allowed_hosts.
    | Redirects are not followed.
    |
    */
    'custom_api' => [
        'allowed_hosts' => array_filter(explode(',', (string) env('LARAVEL_FORM_BUILDER_CUSTOM_API_ALLOWED_HOSTS', ''))),
        'timeout' => 20,
    ],

    /*
    |--------------------------------------------------------------------------
    | Hook class generation
    |--------------------------------------------------------------------------
    |
    | Builders can write hook/listener PHP stubs into app/ and run artisan from
    | an HTTP request. Disabled by default (enable only in local development);
    | also requires the `hooks_create` permission.
    |
    */
    'allow_hook_generation' => (bool) env('LARAVEL_FORM_BUILDER_ALLOW_HOOK_GENERATION', false),
];

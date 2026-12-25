<?php

namespace ESolution\DataSources\Tests\Feature;

use ESolution\DataSources\Models\ApiHook;
use ESolution\DataSources\Models\DataSource;
use ESolution\DataSources\Models\UploadConfig;
use ESolution\DataSources\Services\DataQueryService;
use ESolution\DataSources\Support\HookGeneration;
use ESolution\DataSources\Tests\TestCase;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class SecurityTest extends TestCase
{
    /** @var array<int, string> abilities granted to the acting user */
    protected array $granted = [];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // Runtime requests purge/reconnect the connection, so :memory: would lose the schema.
        $database = sys_get_temp_dir() . '/datasources-security-test.sqlite';
        touch($database);
        $app['config']->set('database.connections.testing.database', $database);
        $app['config']->set('auth.guards.api', ['driver' => 'session', 'provider' => 'users']);
        $app['config']->set('app.debug', false);
    }

    /** Fresh schema per test without a wrapping transaction (see defineEnvironment). */
    public function refreshDatabase(): void
    {
        $this->artisan('migrate:fresh');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Gate::before(fn ($user, string $ability) => in_array($ability, $this->granted, true) ? true : null);
    }

    protected function actAs(array $abilities = []): static
    {
        $this->granted = $abilities;

        return $this->actingAs(new GenericUser(['id' => 1, 'name' => 'Tester']), 'api');
    }

    protected function makeDataSource(string $name, string $sql): DataSource
    {
        return DataSource::query()->forceCreate([
            'name' => $name,
            'table_name' => '',
            'use_custom_query' => true,
            'custom_query' => $sql,
            'columns' => [],
        ]);
    }

    // --- Authentication & permissions on management routes -------------------

    public function test_management_routes_require_authentication(): void
    {
        $this->getJson('/api/data-source')->assertStatus(401);
        $this->postJson('/api/data-source/query/validate', ['query' => 'select 1'])->assertStatus(401);
        $this->getJson('/api/api-config')->assertStatus(401);
        $this->getJson('/api/form-builder')->assertStatus(401);
    }

    public function test_management_routes_require_permission(): void
    {
        $this->actAs();

        $this->getJson('/api/data-source')->assertStatus(403);
        $this->postJson('/api/data-source/query/validate', ['query' => 'select 1'])->assertStatus(403);
        $this->deleteJson('/api/api-config/1')->assertStatus(403);
        $this->getJson('/api/form-builder')->assertStatus(403);
    }

    public function test_permitted_user_can_use_management_routes(): void
    {
        $this->actAs(['FormBuilder.DataSources.View', 'FormBuilder.DataSources.Run', 'FormBuilder.Forms.View']);

        $this->getJson('/api/data-source')->assertOk();
        $this->postJson('/api/data-source/query/validate', ['query' => 'select 1 as a'])
            ->assertOk()->assertJsonPath('valid', true);
        $this->getJson('/api/form-builder')->assertOk();
    }

    public function test_view_permission_does_not_grant_delete(): void
    {
        $this->actAs(['FormBuilder.DataSources.View']);

        $this->deleteJson('/api/data-source/1')->assertStatus(403);
    }

    public function test_permission_check_can_be_disabled_per_key(): void
    {
        config(['datasources.permissions.data_sources_view' => null]);
        $this->refreshApplicationRoutes();
        $this->actAs();

        $this->getJson('/api/data-source')->assertOk();
    }

    // --- Generated / runtime APIs default to auth ----------------------------

    public function test_runtime_data_source_urls_require_authentication(): void
    {
        $this->makeDataSource('public-list', 'select 1 as a');

        $this->getJson('/api/public-list')->assertStatus(401);
        $this->actAs()->getJson('/api/public-list')->assertOk()->assertJsonPath('data.0.a', 1);
    }

    public function test_form_builder_fallback_requires_authentication_and_permission(): void
    {
        $this->deleteJson('/api/form-builder/some-code')->assertStatus(401);
        $this->actAs()->deleteJson('/api/form-builder/some-code')->assertStatus(403);
    }

    public function test_import_runtime_routes_require_authentication(): void
    {
        $this->postJson('/api/anything/import')->assertStatus(401);
    }

    public function test_x_tenant_without_tenancy_package_is_rejected(): void
    {
        $this->actAs()->getJson('/api/whatever', ['X-Tenant' => 'other-tenant'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('database_scope');
    }

    public function test_x_tenant_switches_only_for_a_member_and_tenancy_is_ended(): void
    {
        config(['database.connections.tenant_conn' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        $tenancy = new FakeTenancy();
        $this->app->instance('Stancl\\Tenancy\\Tenancy', $tenancy);

        // A user of tenant "a" cannot reach tenant "b": rejected before initialization.
        $this->actingAs(new GenericUser(['id' => 1, 'tenant_id' => 'a']), 'api')
            ->getJson('/api/nothing-here', ['X-Tenant' => 'b'])
            ->assertStatus(403);
        $this->assertSame([], $tenancy->initializedWith);

        // Own tenant: initialized for the request, ended afterwards.
        $this->actingAs(new GenericUser(['id' => 1, 'tenant_id' => 'a']), 'api')
            ->getJson('/api/nothing-here', ['X-Tenant' => 'a'])
            ->assertStatus(404);
        $this->assertSame(['a'], $tenancy->initializedWith);
        $this->assertFalse($tenancy->initialized);
        $this->assertSame(1, $tenancy->ended);
    }

    public function test_catch_all_route_authenticates_before_any_lookup(): void
    {
        \Illuminate\Support\Facades\Schema::drop('api_configs');

        // Would hit the missing table (500) if the lookup ran before auth.
        $this->getJson('/api/some/unknown/path')->assertStatus(401);
        $this->postJson('/api/form-builder')->assertStatus(401);
    }

    public function test_numeric_data_source_id_reaches_the_show_route(): void
    {
        $source = $this->makeDataSource('show-me', 'select 1 as a');

        $this->actAs()->getJson('/api/data-source/' . $source->id)->assertStatus(403);
        $this->actAs(['FormBuilder.DataSources.View'])->getJson('/api/data-source/' . $source->id)
            ->assertOk()->assertJsonPath('name', 'show-me');
    }

    // --- Raw SQL guard --------------------------------------------------------

    public function test_dangerous_sql_is_rejected(): void
    {
        $this->actAs(['FormBuilder.DataSources.Run']);

        foreach ([
            "select load_file('/etc/passwd')",
            'select 1; delete from data_sources',
            'select * from data_sources into outfile "/tmp/x"',
            'select pg_sleep(10)',
            'select sleep(10)',
            "select * from dblink('host=x', 'select 1') as t(a int)",
            'delete from data_sources',
        ] as $sql) {
            // Rejected by the guard before reaching the database.
            $this->postJson('/api/data-source/query/validate', ['query' => $sql])
                ->assertStatus(422)
                ->assertJsonPath('valid', false)
                ->assertJsonPath('message', fn (string $m) => (bool) preg_match('/forbidden|Multiple statements|Only SELECT/', $m));
        }
    }

    public function test_database_error_text_is_not_returned(): void
    {
        $this->actAs(['FormBuilder.DataSources.Run']);

        $response = $this->postJson('/api/data-source/query/validate', ['query' => 'select secret_col from missing_table_x'])
            ->assertStatus(422);

        $this->assertStringNotContainsString('missing_table_x', (string) $response->getContent());
        $this->assertStringNotContainsString('SQLSTATE', (string) $response->getContent());
    }

    public function test_stored_dangerous_query_is_rejected_at_runtime(): void
    {
        $this->makeDataSource('legacy-bad', 'select 1; delete from data_sources');

        $this->actAs()->getJson('/api/legacy-bad')->assertStatus(422);
        $this->assertSame(1, DataSource::query()->count());
    }

    // --- Placeholder substitution --------------------------------------------

    public function test_substituted_values_are_not_rescanned_for_placeholders(): void
    {
        $service = $this->capturingService();
        $dataSource = $this->customSource('select * from t where a = {a} and b = :b', [['name' => 'b', 'type' => 'string', 'required' => false]]);

        $request = Request::create('/x', 'GET', ['a' => "x' :b --", 'b' => "y') or 1=1 --"]);
        $service->executeForDataSource($request, $dataSource, 'inj');

        $this->assertStringContainsString('where a = ? and b = ?', $service->captured);
        $this->assertSame(["x' :b --", "y') or 1=1 --"], $service->bindings);
    }

    public function test_bound_values_round_trip_through_the_database(): void
    {
        DataSource::query()->forceCreate([
            'name' => 'bind-test', 'table_name' => '', 'use_custom_query' => true, 'columns' => [],
            'custom_query' => 'select :v as a', 'custom_parameters' => [['name' => 'v', 'type' => 'string', 'required' => true]],
        ]);

        $this->actAs()->getJson('/api/bind-test?v=' . urlencode("x' or '1'='1"))
            ->assertOk()->assertJsonPath('data.0.a', "x' or '1'='1");
    }

    public function test_runtime_variables_are_bound_unless_registered_identifiers(): void
    {
        $service = $this->capturingService([
            'auth.name' => ['string', "x' OR '1'='1"],
            'tenant.table' => ['identifier', 'invoices_10'],
            'tenant.bad' => ['identifier', 'invoices; drop table users'],
        ]);

        $service->executeForDataSource(Request::create('/x'), $this->customSource(
            'select * from {{ tenant.table }} where name = {{ auth.name }} and note = {{ tenant.bad }}'
        ), 'rt');

        $this->assertStringContainsString('select * from invoices_10 where name = ? and note = ?', $service->captured);
        $this->assertSame(["x' OR '1'='1", 'invoices; drop table users'], $service->bindings);
    }

    /**
     * @param array<string, array{0: string, 1: mixed}> $variables
     */
    protected function capturingService(array $variables = []): DataQueryService
    {
        $registry = new class ($variables) implements \ESolution\DataSources\Contracts\RuntimeVariableRegistryInterface {
            public function __construct(private array $variables) {}
            public function all(): array { return array_map(fn ($k) => $this->get($k), array_keys($this->variables)); }
            public function has(string $key): bool { return isset($this->variables[$key]); }
            public function get(string $key): ?\ESolution\DataSources\Runtime\RuntimeVariableDefinition
            {
                return isset($this->variables[$key])
                    ? \ESolution\DataSources\Runtime\RuntimeVariableDefinition::make($key, $this->variables[$key][0], fn () => $this->variables[$key][1])
                    : null;
            }
            public function resolve(string $key): mixed { return $this->variables[$key][1]; }
        };

        return new class (new \ESolution\DataSources\Services\Runtime\DynamicVariableParser($registry)) extends DataQueryService {
            public string $captured = '';
            public array $bindings = [];

            protected function runQueryDirectly(mixed $queryCount, mixed $query, Request $request, array $definition): array|\Illuminate\Pagination\LengthAwarePaginator|\Illuminate\Support\Collection
            {
                $this->captured = (string) $query;
                $this->bindings = $this->queryBindings;

                return ['data' => []];
            }
        };
    }

    protected function customSource(string $sql, array $customParameters = []): DataSource
    {
        $dataSource = new DataSource();
        $dataSource->use_custom_query = 1;
        $dataSource->custom_query = $sql;
        $dataSource->table_name = '';
        $dataSource->columns = [];
        $dataSource->custom_parameters = $customParameters;
        $dataSource->setRelation('parameters', collect());
        $dataSource->setRelation('hooks', collect());

        return $dataSource;
    }

    // --- Debug output ---------------------------------------------------------

    public function test_is_debug_is_ignored_without_permission(): void
    {
        config(['app.debug' => true]);
        $this->makeDataSource('dbg', 'select 1 as a');

        $this->actAs()->getJson('/api/dbg?isDebug=1')->assertOk()->assertJsonMissingPath('query_sql');

        // The EXPLAIN branch itself needs mysql/pgsql, so check the gate directly.
        $gate = new \ReflectionMethod(DataQueryService::class, 'debugAllowed');
        $request = Request::create('/x', 'GET', ['isDebug' => '1']);
        $request->setUserResolver(fn () => new GenericUser(['id' => 1]));
        $service = app(DataQueryService::class);

        $this->granted = [];
        $this->assertFalse($gate->invoke($service, $request));
        $this->granted = ['FormBuilder.DataSources.Debug'];
        $this->assertTrue($gate->invoke($service, $request));
    }

    public function test_is_debug_is_ignored_when_app_debug_is_off(): void
    {
        $this->makeDataSource('dbg2', 'select 1 as a');

        $this->actAs(['FormBuilder.DataSources.Debug'])->getJson('/api/dbg2?isDebug=1')
            ->assertOk()->assertJsonMissingPath('query_sql');
    }

    // --- Uploads --------------------------------------------------------------

    public function test_upload_without_configured_extensions_uses_default_allow_list(): void
    {
        Storage::fake('local');
        config(['datasources.upload_storage.disk' => 'local']);
        UploadConfig::query()->forceCreate([
            'code' => 'docs', 'name' => 'Docs', 'endpoint' => 'upload/docs',
            'upload_path' => 'uploads', 'multiple' => false, 'enabled' => true,
        ]);

        $this->actAs()->post('/api/upload/docs', [
            'file' => UploadedFile::fake()->createWithContent('shell.php', '<?php echo 1;'),
        ], ['Accept' => 'application/json'])->assertStatus(422);

        $path = $this->actAs()->post('/api/upload/docs', [
            'file' => UploadedFile::fake()->image('../../photo.png'),
        ], ['Accept' => 'application/json'])->assertOk()->json('data.path');

        $this->assertMatchesRegularExpression('#^uploads/\d+-[A-Za-z0-9]{32}\.png$#', $path);
    }

    // --- Hooks ----------------------------------------------------------------

    public function test_hook_class_is_type_checked_before_instantiation(): void
    {
        SideEffectHook::$constructed = false;
        $dataSource = $this->makeDataSource('hooked', 'select 1 as a');
        ApiHook::query()->forceCreate([
            'data_source_id' => $dataSource->id,
            'action_type' => 'before_execute',
            'listener_class' => SideEffectHook::class,
        ]);

        try {
            app(DataQueryService::class)->executeForDataSource(Request::create('/x'), $dataSource->fresh(), 'hooked');
            $this->fail('Expected the hook type check to fail.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('must implement', $exception->getMessage());
        }

        $this->assertFalse(SideEffectHook::$constructed);
    }

    public function test_hook_generation_is_gated_by_config_and_permission(): void
    {
        config(['datasources.allow_hook_generation' => false]);
        try {
            HookGeneration::authorize();
            $this->fail('Expected generation to be disabled.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        config(['datasources.allow_hook_generation' => true]);
        $this->actAs();
        $this->expectException(AuthorizationException::class);
        HookGeneration::authorize();
    }

    // --- Custom API SSRF -------------------------------------------------------

    public function test_custom_api_blocks_private_and_metadata_hosts(): void
    {
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response([['id' => 1]])]);
        $this->actAs(['FormBuilder.Tables.Run']);

        foreach ([
            'http://127.0.0.1/x', 'http://10.1.2.3/x', 'http://172.20.0.1/x', 'http://192.168.1.1/x',
            'http://169.254.169.254/latest/meta-data', 'http://[::1]/x', 'http://[fd00::1]/x',
            'http://[fe80::1]/x', 'http://[::ffff:127.0.0.1]/x', 'ftp://example.com/x',
            // IPv6 forms embedding blocked IPv4 addresses, and extra reserved IPv4 ranges.
            'http://[::ffff:7f00:1]/x', 'http://[::ffff:a9fe:a9fe]/x', 'http://[64:ff9b::a9fe:a9fe]/x',
            'http://[2002:7f00:1::]/x', 'http://[::127.0.0.1]/x', 'http://[::]/x',
            'http://198.18.0.1/x', 'http://224.0.0.1/x', 'http://240.0.0.1/x',
        ] as $url) {
            $this->postJson('/api/table-builder/custom-api/test', [
                'api_config' => ['type' => 'external', 'method' => 'GET', 'url' => $url],
            ])->assertStatus(422);
        }
        \Illuminate\Support\Facades\Http::assertNothingSent();

        // Public IPs and allow-listed internal hosts still work.
        $this->postJson('/api/table-builder/custom-api/test', [
            'api_config' => ['type' => 'external', 'method' => 'GET', 'url' => 'http://93.184.215.14/items'],
        ])->assertOk();
        config(['datasources.custom_api.allowed_hosts' => ['10.1.2.3']]);
        $this->postJson('/api/table-builder/custom-api/test', [
            'api_config' => ['type' => 'external', 'method' => 'GET', 'url' => 'http://10.1.2.3/items'],
        ])->assertOk();
    }

    // --- Error text -------------------------------------------------------------

    public function test_admin_endpoint_hides_database_errors_behind_an_error_id(): void
    {
        $this->actAs(['FormBuilder.DataSources.Create']);
        \Illuminate\Support\Facades\Schema::rename('data_sources', 'data_sources_gone');

        $response = $this->postJson('/api/data-source/import', ['rows' => [[
            'name' => 'imp', 'table_name' => 'items', 'use_custom_query' => false, 'columns' => ['id'],
            'parameters' => [['param_name' => 'id', 'param_type' => 'integer']],
        ]]]);

        $body = (string) $response->getContent();
        $this->assertStringNotContainsString('SQLSTATE', $body);
        $this->assertStringNotContainsString('no such table', $body);
        $this->assertMatchesRegularExpression('/error id: [0-9a-f-]{36}/', $body);
    }

    public function test_table_name_runtime_variables_must_be_identifiers(): void
    {
        $service = $this->capturingService([
            'auth.name' => ['string', 'x; drop table users'],
            'tenant.suffix' => ['identifier', 'acme'],
        ]);

        $bad = $this->customSource('');
        $bad->use_custom_query = 0;
        $bad->table_name = 'orders_{{ auth.name }}';
        $bad->columns = ['id'];
        $this->assertSame(422, $service->executeForDataSource(Request::create('/x'), $bad, 'tn1')->getStatusCode());
        $this->assertSame('', $service->captured);

        // Identifier-typed variables are inlined (columns are quoted per driver later).
        $resolve = fn ($v, $t = false) => $this->resolveIdentifierTemplate($v, $t);
        $this->assertSame('orders_acme', \Closure::bind($resolve, $service, DataQueryService::class)('orders_{{ tenant.suffix }}', true));
        $this->expectException(\InvalidArgumentException::class);
        \Closure::bind($resolve, $service, DataQueryService::class)('{{ auth.name }}');
    }

    public function test_request_values_are_not_runtime_parsed(): void
    {
        $service = $this->capturingService(['app.secret' => ['string', 's3cr3t']]);

        $service->executeForDataSource(
            Request::create('/x', 'GET', ['v' => '{{ app.secret }}']),
            $this->customSource('select :v as a', [['name' => 'v', 'type' => 'string', 'required' => true]]),
            'np'
        );

        $this->assertSame(['{{ app.secret }}'], $service->bindings);
    }

    public function test_statement_timeout_is_applied_to_the_query_connection(): void
    {
        $db = $this->createMock(\Illuminate\Database\Connection::class);
        $db->method('getPdo')->willReturn(new \PDO('sqlite::memory:'));
        $db->method('getDriverName')->willReturn('pgsql');
        $db->expects($this->once())->method('statement')->with('SET statement_timeout = 15000');

        \ESolution\DataSources\Support\DatabaseConnection::applyStatementTimeout($db);
        // Applied once per PDO handle.
        \ESolution\DataSources\Support\DatabaseConnection::applyStatementTimeout($db);
    }

    public function test_import_builder_rejects_unknown_or_aliased_mapping_columns(): void
    {
        \Illuminate\Support\Facades\Schema::create('employees', function ($table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->integer('secret_salary')->nullable();
        });

        $post = fn (array $dataParams, string $code) => $this->actAs(['FormBuilder.Imports.Create'])->post('/api/import-builder', [
            'code' => $code,
            'name' => 'Employees',
            'endpoint' => $code,
            'import_mode' => 'UPSERT',
            'template_file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('t.csv', "name\nA\n"),
            'master_parents' => [[
                'table_name' => 'employees',
                'worksheet' => 'Sheet1',
                'key_update_delete' => 'id',
                'data_params' => $dataParams,
            ]],
        ], ['Accept' => 'application/json']);

        foreach (['secret_salary as name', 'lower(name)', 'nope'] as $i => $column) {
            $post([$column => ['value' => 'name']], 'emp' . $i)
                ->assertStatus(422)
                ->assertSee("Column '{$column}' does not exist in table 'employees'", false);
        }

        $this->assertStringNotContainsString('does not exist', $post(['name' => ['value' => 'name']], 'emp-ok')->getContent());
    }

    protected function refreshApplicationRoutes(): void
    {
        $router = $this->app['router'];
        $router->setRoutes(new \Illuminate\Routing\RouteCollection());
        (new \ReflectionMethod(\ESolution\DataSources\Providers\DataSourcesServiceProvider::class, 'registerRoutes'))
            ->invoke(new \ESolution\DataSources\Providers\DataSourcesServiceProvider($this->app));
        $router->getRoutes()->refreshNameLookups();
    }
}

class SideEffectHook
{
    public static bool $constructed = false;

    public function __construct()
    {
        self::$constructed = true;
    }

    public function handle(): void
    {
    }
}

class FakeTenancy
{
    public ?object $tenant = null;
    public bool $initialized = false;
    public array $initializedWith = [];
    public int $ended = 0;

    public function find(string $id): ?object
    {
        return in_array($id, ['a', 'b'], true) ? new class ($id) {
            public function __construct(private string $id) {}
            public function getTenantKey(): string { return $this->id; }
        } : null;
    }

    public function initialize(string $id): void
    {
        $this->tenant = $this->find($id);
        $this->initialized = true;
        $this->initializedWith[] = $id;
        \Illuminate\Support\Facades\DB::setDefaultConnection('tenant_conn');
    }

    public function end(): void
    {
        $this->tenant = null;
        $this->initialized = false;
        $this->ended++;
        \Illuminate\Support\Facades\DB::setDefaultConnection('testing');
    }
}

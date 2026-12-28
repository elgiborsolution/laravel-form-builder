<?php

namespace ESolution\DataSources\Tests\Feature;

use ESolution\DataSources\Contracts\BeforeExecuteHookInterface;
use ESolution\DataSources\Models\ApiConfig;
use ESolution\DataSources\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;

/**
 * The permission stored on an API Builder config is enforced on every runtime entry point.
 */
class ApiPermissionTest extends TestCase
{
    /** @var array<int, string> abilities granted to the acting user */
    protected array $granted = [];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // Runtime requests purge/reconnect the connection, so :memory: would lose the schema.
        $database = sys_get_temp_dir() . '/datasources-api-permission-test.sqlite';
        touch($database);
        $app['config']->set('database.connections.testing.database', $database);
        $app['config']->set('auth.guards.api', ['driver' => 'session', 'provider' => 'users']);
        $app['config']->set('app.debug', false);
    }

    public function refreshDatabase(): void
    {
        $this->artisan('migrate:fresh');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Gate::before(fn ($user, string $ability) => in_array($ability, $this->granted, true) ? true : null);
        RecordingHook::$calls = 0;

        Schema::create('customers', function ($table) {
            $table->id();
            $table->string('name');
            $table->string('city')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        DB::table('customers')->insert(['name' => 'Ana', 'city' => 'Jakarta']);
    }

    protected function actAs(array $abilities = []): static
    {
        $this->granted = $abilities;

        return $this->actingAs(new GenericUser(['id' => 1, 'name' => 'Tester']), 'api');
    }

    protected function makeApi(string $method, ?string $permission, string $endpoint = 'customers'): ApiConfig
    {
        $config = ApiConfig::query()->forceCreate([
            'route_name' => 'customers.' . strtolower($method),
            'endpoint' => $endpoint,
            'method' => $method,
            'params' => [['name' => 'name', 'type' => 'string'], ['name' => 'city', 'type' => 'string']],
            'enabled' => true,
        ]);
        $config->parentTable()->create([
            'parent_id' => 0,
            'table_name' => 'customers',
            'primary_key' => 'id',
            'key_update_delete' => 'id',
            'data_params' => ['name' => 'name', 'city' => 'city'],
            'use_soft_delete' => true,
        ]);
        $config->hooks()->create(['action_type' => 'before_execute', 'listener_class' => RecordingHook::class]);

        if ($permission !== null) {
            $config->permission()->create(['permission_string' => $permission]);
        }

        return $config;
    }

    public function test_user_with_the_permission_can_call_the_api(): void
    {
        $this->makeApi('POST', 'Sales.Customers.Create');

        $this->actAs(['Sales.Customers.Create'])
            ->postJson('/api/customers', ['name' => 'Budi', 'city' => 'Bandung'])
            ->assertSuccessful();

        $this->assertSame(1, DB::table('customers')->where('name', 'Budi')->count());
        $this->assertSame(1, RecordingHook::$calls);
    }

    public function test_user_without_the_permission_is_denied_before_hooks_and_writes(): void
    {
        $this->makeApi('POST', 'Sales.Customers.Create');

        $this->actAs(['Some.Other.Ability'])
            ->postJson('/api/customers', ['name' => 'Budi', 'city' => 'Bandung'])
            ->assertStatus(403);

        $this->assertSame(0, DB::table('customers')->where('name', 'Budi')->count());
        $this->assertSame(0, RecordingHook::$calls);
    }

    public function test_denial_uses_the_envelope_when_enabled(): void
    {
        config(['elgibor.responses.envelope' => true]);
        $this->makeApi('POST', 'Sales.Customers.Create');

        $this->actAs()->postJson('/api/customers', ['name' => 'Budi'])
            ->assertStatus(403)
            ->assertJsonPath('status', 403)
            ->assertJsonPath('data', null)
            ->assertJsonPath('message', 'This action is unauthorized.')
            ->assertJsonStructure(['status', 'message', 'data', 'errors']);
    }

    public function test_api_without_a_permission_is_unchanged(): void
    {
        $this->makeApi('POST', null);

        $this->actAs()->postJson('/api/customers', ['name' => 'Budi'])->assertSuccessful();

        $this->assertSame(1, DB::table('customers')->where('name', 'Budi')->count());
    }

    public function test_guest_is_rejected_by_the_auth_middleware(): void
    {
        $this->makeApi('POST', 'Sales.Customers.Create');

        $this->postJson('/api/customers', ['name' => 'Budi'])->assertStatus(401);
        $this->assertSame(0, RecordingHook::$calls);
    }

    public function test_record_and_restore_paths_are_denied(): void
    {
        $id = DB::table('customers')->value('id');
        $this->makeApi('PUT', 'Sales.Customers.Edit');
        $this->makeApi('DELETE', 'Sales.Customers.Delete');
        $this->makeApi('POST', 'Sales.Customers.Restore');
        $this->makeApi('GET', 'Sales.Customers.View');

        $this->actAs();
        $this->putJson("/api/customers/{$id}", ['name' => 'Changed'])->assertStatus(403);
        $this->deleteJson("/api/customers/{$id}")->assertStatus(403);
        $this->postJson("/api/customers/{$id}/restore")->assertStatus(403);
        $this->getJson('/api/customers')->assertStatus(403);
        $this->getJson("/api/customers/{$id}")->assertStatus(403);

        $this->assertSame('Ana', DB::table('customers')->where('id', $id)->value('name'));
        $this->assertNull(DB::table('customers')->where('id', $id)->value('deleted_at'));
        $this->assertSame(0, RecordingHook::$calls);
    }

    public function test_import_path_does_not_reach_a_protected_api(): void
    {
        // An API whose endpoint ends in /import is shadowed by the Import Builder routes, which never run API configs.
        $this->makeApi('POST', 'Sales.Customers.Create', 'customers/import');

        $this->actAs()->postJson('/api/customers/import', ['name' => 'Budi'])->assertStatus(404);
        $this->assertSame(0, DB::table('customers')->where('name', 'Budi')->count());
        $this->assertSame(0, RecordingHook::$calls);
    }

    public function test_internal_custom_api_relay_is_denied(): void
    {
        $this->makeApi('POST', 'Sales.Customers.Create');

        // The table builder relays internal calls through the HTTP kernel, so they hit the same check.
        $this->actAs(['FormBuilder.Tables.Run'])->postJson('/api/table-builder/custom-api/execute', [
            'api_config' => ['type' => 'internal', 'method' => 'POST', 'url' => '/api/customers', 'body_params' => [['key' => 'name', 'value' => 'Budi']]],
            'raw_response' => true,
        ])->assertStatus(422);

        $this->assertSame(0, DB::table('customers')->where('name', 'Budi')->count());
        $this->assertSame(0, RecordingHook::$calls);
    }

    public function test_permission_change_takes_effect_on_the_next_request(): void
    {
        $config = $this->makeApi('POST', null);
        $this->actAs()->postJson('/api/customers', ['name' => 'Budi'])->assertSuccessful();

        // Writers go through the API builder, which forgets the cached config.
        $config->permission()->create(['permission_string' => 'Sales.Customers.Create']);
        app(\ESolution\DataSources\Support\DynamicApiConfigResolver::class)->forget('customers', 'POST');

        $this->postJson('/api/customers', ['name' => 'Citra'])->assertStatus(403);
    }
}

class RecordingHook implements BeforeExecuteHookInterface
{
    public static int $calls = 0;

    public function handle(array &$payload, ApiConfig $apiConfig, Request $request): void
    {
        self::$calls++;
    }
}

<?php

namespace ESolution\DataSources\Tests\Feature;

use ElgiborSolution\Support\Tenancy\DefaultTenantResolver;
use ESolution\DataSources\Support\DataSourceConnectionScope;
use ESolution\DataSources\Tests\Support\FakeTenancy;
use ESolution\DataSources\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

/** Tenant selection (X-Tenant / tenant_id) is authorized by laravel-support's TenantResolver (3.0). */
class TenancyTest extends TestCase
{
    protected FakeTenancy $tenancy;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $database = sys_get_temp_dir() . '/datasources-tenancy-test.sqlite';
        touch($database);
        $app['config']->set('database.connections.testing.database', $database);
        $app['config']->set('database.connections.tenant_conn', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $app['config']->set('auth.guards.api', ['driver' => 'session', 'provider' => 'users']);
    }

    public function refreshDatabase(): void
    {
        $this->artisan('migrate:fresh');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenancy = new FakeTenancy();
        $this->app->instance('Stancl\\Tenancy\\Tenancy', $this->tenancy);
    }

    private function as(array $attributes): static
    {
        return $this->actingAs(new GenericUser(['id' => 1] + $attributes), 'api');
    }

    public function test_the_users_tenant_attribute_decides_without_a_gate(): void
    {
        $this->as(['tenant_id' => 'a'])->getJson('/api/nothing-here', ['X-Tenant' => 'b'])->assertStatus(403);
        $this->assertSame([], $this->tenancy->initializedWith);

        $this->as(['tenant_id' => 'a'])->getJson('/api/nothing-here', ['X-Tenant' => 'a'])->assertStatus(404);
        $this->assertSame(['a'], $this->tenancy->initializedWith);
    }

    public function test_the_user_attribute_comes_from_elgibor_tenancy_config(): void
    {
        config(['elgibor.tenancy.user_attribute' => 'organization_id']);

        $this->as(['tenant_id' => 'b', 'organization_id' => 'a'])->getJson('/api/nothing-here', ['X-Tenant' => 'b'])->assertStatus(403);
        $this->as(['tenant_id' => 'b', 'organization_id' => 'a'])->getJson('/api/nothing-here', ['X-Tenant' => 'a'])->assertStatus(404);
    }

    public function test_the_elgibor_gate_replaces_the_attribute_rule_and_receives_the_tenant_key(): void
    {
        Gate::define('elgibor.tenant-access', fn ($user, string $tenantId) => $tenantId === 'b');

        $this->as(['tenant_id' => 'a'])->getJson('/api/nothing-here', ['X-Tenant' => 'a'])->assertStatus(403);
        $this->as(['tenant_id' => 'a'])->getJson('/api/nothing-here', ['X-Tenant' => 'b'])->assertStatus(404);
        $this->assertSame(['b'], $this->tenancy->initializedWith);
    }

    public function test_the_removed_datasources_gate_is_no_longer_consulted(): void
    {
        Gate::define('datasources.select-tenant', fn () => true);

        $this->as(['tenant_id' => 'a'])->getJson('/api/nothing-here', ['X-Tenant' => 'b'])->assertStatus(403);
        $this->assertSame([], $this->tenancy->initializedWith);
    }

    public function test_without_a_user_only_the_app_set_trusted_tenant_is_accepted(): void
    {
        $scope = new class extends DataSourceConnectionScope {
            public function check(Request $request, string $tenant): void
            {
                $this->authorizeTenantAccess($request, tenancy()->find($tenant));
            }
        };

        $request = Request::create('/api/x');
        $request->attributes->set(DefaultTenantResolver::TRUSTED_ATTRIBUTE, 'a');
        $scope->check($request, 'a');
        $this->addToAssertionCount(1);

        $this->expectException(UnauthorizedHttpException::class);
        $scope->check($request, 'b');
    }

    public function test_on_mode_denials_are_envelopes(): void
    {
        config(['elgibor.responses.envelope' => true]);

        $this->as(['tenant_id' => 'a'])->getJson('/api/nothing-here', ['X-Tenant' => 'b'])
            ->assertStatus(403)
            ->assertExactJson(['status' => 403, 'message' => 'You are not allowed to access this tenant.', 'data' => null, 'errors' => null]);
        $this->as(['tenant_id' => 'a'])->getJson('/api/form-builder')
            ->assertStatus(403)
            ->assertExactJson(['status' => 403, 'message' => 'This action is unauthorized.', 'data' => null, 'errors' => null]);
    }
}

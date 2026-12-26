<?php

namespace ESolution\DataSources\Tests\Support;

/** Minimal stancl/tenancy stand-in: tenants "a" and "b", switching to the tenant_conn connection. */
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

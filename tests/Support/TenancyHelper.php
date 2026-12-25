<?php

// Minimal stand-in for stancl/tenancy's global helper; only active when a test
// binds 'Stancl\Tenancy\Tenancy' (DataSourceConnectionScope::tenancyEnabled checks that).
if (! function_exists('tenancy')) {
    function tenancy()
    {
        return app('Stancl\\Tenancy\\Tenancy');
    }
}

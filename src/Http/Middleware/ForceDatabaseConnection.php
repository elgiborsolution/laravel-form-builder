<?php

namespace ESolution\DataSources\Http\Middleware;

use Closure;
use ESolution\DataSources\Support\DataSourceConnectionScope;
use Illuminate\Http\Request;

class ForceDatabaseConnection
{
    /**
     * Temporarily switch the database connection for the wrapped request.
     *
     * Usage:
     *   ESolution\DataSources\Http\Middleware\ForceDatabaseConnection:connection_name
     *
     * Without an explicit connection, an `X-Tenant` header switches to that
     * tenant only through DataSourceConnectionScope, which requires an
     * authenticated user allowed to access the tenant and ends tenancy after
     * the request.
     */
    public function handle(Request $request, Closure $next, ?string $connection = null)
    {
        $connection = is_string($connection) ? trim($connection) : '';

        if ($connection !== '') {
            $request->attributes->set('datasources.connection_resolved', true);
            $request->attributes->set('datasources.connection_name', $connection);

            return $next($request);
        }

        if (trim((string) $request->header('X-Tenant')) === '') {
            return $next($request);
        }

        return app(DataSourceConnectionScope::class)->run($request, 'tenant', function () use ($request, $next) {
            $request->attributes->set('datasources.connection_resolved', true);

            return $next($request);
        });
    }
}

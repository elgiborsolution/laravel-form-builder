<?php

namespace ESolution\DataSources\Support;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DatabaseConnection
{
    public static function name(): string
    {
        $connection = config('datasources.database_connection');
        if (! is_string($connection) || trim($connection) === '') {
            // The package connection is also the central metadata connection.
            // Prefer Stancl's explicit central connection when the package
            // override is absent, since the Laravel default can be tenant-scoped.
            $connection = config('tenancy.database.central_connection');
        }
        if (! is_string($connection) || trim($connection) === '') {
            $connection = env('LARAVEL_FORM_BUILDER_DB_CONNECTION', '');
        }
        if (! is_string($connection) || trim($connection) === '') {
            $connection = env('DB_CONNECTION', '');
        }
        if (! is_string($connection) || trim($connection) === '') {
            if (self::tenantContextIsInitialized()) {
                throw new \LogicException(
                    'The central Data Source metadata connection is not configured.'
                );
            }

            $connection = config('database.default', '');
        }

        return is_string($connection) ? trim($connection) : '';
    }

    public static function configuredName(): string
    {
        return self::name();
    }

    public static function connection(?string $connectionName = null): ConnectionInterface
    {
        $connection = is_string($connectionName) && trim($connectionName) !== ''
            ? trim($connectionName)
            : self::configuredName();

        $db = DB::connection($connection);

        if ($connection === config('datasources.query_connection')) {
            self::applyStatementTimeout($db);
        }

        return $db;
    }

    /** @var array<int, true> PDO handles that already got the statement timeout */
    private static array $timedOut = [];

    /**
     * Cap runtime of custom SQL on the dedicated query connection
     * (`datasources.query_timeout` seconds; 0 disables).
     */
    public static function applyStatementTimeout(ConnectionInterface $db): void
    {
        $seconds = (int) config('datasources.query_timeout', 15);
        if ($seconds <= 0 || ! method_exists($db, 'getPdo')) {
            return;
        }

        try {
            $pdo = $db->getPdo();
            $key = spl_object_id($pdo);
            if (isset(self::$timedOut[$key])) {
                return;
            }

            match ($db->getDriverName()) {
                'pgsql' => $db->statement('SET statement_timeout = ' . ($seconds * 1000)),
                'mysql', 'mariadb' => str_contains(strtolower((string) $pdo->getAttribute(\PDO::ATTR_SERVER_VERSION)), 'mariadb')
                    ? $db->statement('SET SESSION max_statement_time = ' . $seconds)
                    : $db->statement('SET SESSION max_execution_time = ' . ($seconds * 1000)),
                default => null,
            };
            self::$timedOut[$key] = true;
        } catch (\Throwable $exception) {
            \Illuminate\Support\Facades\Log::warning('Could not set the data source query timeout.', ['exception' => $exception]);
        }
    }

    /**
     * Connection used to run custom SQL data sources: `datasources.query_connection`
     * (ideally a read-only DB user) when set, unless a tenant connection was
     * resolved for this request, which keeps tenant isolation.
     */
    public static function queryConnectionName(?string $resolved = null): string
    {
        $resolved = is_string($resolved) ? trim($resolved) : '';
        $readOnly = config('datasources.query_connection');

        if (is_string($readOnly) && trim($readOnly) !== '' && ($resolved === '' || $resolved === self::configuredName())) {
            return trim($readOnly);
        }

        return $resolved !== '' ? $resolved : self::configuredName();
    }

    public static function schema(?string $connectionName = null)
    {
        $connection = is_string($connectionName) && trim($connectionName) !== ''
            ? trim($connectionName)
            : self::configuredName();

        return Schema::connection($connection);
    }

    public static function table(string $table, ?string $connectionName = null)
    {
        return self::connection($connectionName)->table($table);
    }

    public static function validationTable(string $table): string
    {
        $connection = trim(self::configuredName());

        return $connection !== '' ? $connection . '.' . $table : $table;
    }

    public static function cachePrefix(string $key): string
    {
        $scope = self::configuredName();

        try {
            $databaseName = self::connection($scope)->getDatabaseName();

            if (is_string($databaseName) && trim($databaseName) !== '') {
                $scope .= '@' . trim($databaseName);
            }
        } catch (\Throwable $e) {
            // Fall back to the connection name when the connection is unavailable.
        }

        return $scope . ':' . $key;
    }

    private static function tenantContextIsInitialized(): bool
    {
        if (! function_exists('tenancy') || ! function_exists('app')) {
            return false;
        }

        try {
            return app()->bound('Stancl\\Tenancy\\Tenancy')
                && (bool) tenancy()->initialized;
        } catch (\Throwable $exception) {
            return false;
        }
    }

}

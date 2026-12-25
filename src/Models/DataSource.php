<?php
namespace ESolution\DataSources\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use ESolution\DataSources\Support\Concerns\UsesPackageDatabaseConnection;

class DataSource extends Model
{
    use HasFactory;
    use UsesPackageDatabaseConnection;

    /**
     * The attributes that are mass assignable.
     * These fields can be filled using mass assignment.
     *
     * @var array
     */
    protected $fillable = [
        'name',
        'table_name',
        'database_scope',
        'use_custom_query',
        'use_soft_delete',
        'columns',
        'custom_query',
        'middlewares',
        'response_type',
        'custom_parameters',
    ];

    /**
     * Cast attributes to specific data types.
     * The 'columns' field is stored as an array in the database.
     *
     * @var array
     */
    protected $casts = [
        'use_soft_delete' => 'boolean',
        'columns' => 'array',
        'middlewares' => 'array',
        'custom_parameters' => 'array',
    ];

    protected $appends = [
        'listener_path',
        'before_execute_hook_path',
        'after_execute_hook_path',
        'generate_before_execute_hook',
        'generate_after_execute_hook',
    ];

    /**
     * Define a one-to-many relationship with DataSourceParameter.
     * A DataSource can have multiple associated parameters.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function parameters()
    {
        return $this->hasMany(DataSourceParameter::class);
    }

    public function hooks()
    {
        return $this->hasMany(ApiHook::class);
    }

    public function beforeExecuteHook()
    {
        return $this->hasOne(ApiHook::class)->where('action_type', 'before_execute');
    }

    public function afterExecuteHook()
    {
        return $this->hasOne(ApiHook::class)->where('action_type', 'after_execute');
    }

    public function getListenerPathAttribute(): ?string
    {
        return $this->afterExecuteHook?->listener_class;
    }

    public function getBeforeExecuteHookPathAttribute(): ?string
    {
        return $this->beforeExecuteHook?->listener_class;
    }

    public function getAfterExecuteHookPathAttribute(): ?string
    {
        return $this->afterExecuteHook?->listener_class;
    }

    public function getGenerateBeforeExecuteHookAttribute(): bool
    {
        return $this->beforeExecuteHook !== null;
    }

    public function getGenerateAfterExecuteHookAttribute(): bool
    {
        return $this->afterExecuteHook !== null;
    }

    /**
     * Keywords/functions never allowed in a custom data source query: file
     * access, sleeps/benchmarks, row locks, COPY, cross-database links,
     * SELECT ... INTO, and server administration functions.
     */
    public const DENIED_SQL_KEYWORDS = [
        'into', 'outfile', 'dumpfile', 'load_file', 'load data',
        'pg_read_file', 'pg_read_binary_file', 'pg_ls_dir', 'pg_stat_file', 'lo_import', 'lo_export',
        'pg_sleep', 'sleep', 'benchmark', 'waitfor',
        'copy', 'dblink', 'dblink_exec', 'dblink_connect',
        'pg_terminate_backend', 'pg_cancel_backend', 'pg_reload_conf', 'set_config',
        'xp_cmdshell', 'openrowset', 'opendatasource',
        'for update', 'for share', 'lock in share mode',
    ];

    /**
     * Validate that the query is a single SELECT statement without denied keywords.
     *
     * Checked on the raw text (string literals included) so comments or
     * literals cannot hide anything; false positives inside literals are accepted.
     *
     * @param string $query The SQL query to be validated.
     */
    public static function validateQuery($query): bool
    {
        return self::queryViolation($query) === null;
    }

    /**
     * Describe why a query is rejected, or null when it is allowed.
     */
    public static function queryViolation($query): ?string
    {
        // A single trailing semicolon is tolerated (stripped before execution).
        $query = trim((string) preg_replace('/;+\s*$/', '', trim((string) $query)));

        if (preg_match('/^\s*select\b/i', $query) !== 1) {
            return 'Only SELECT queries are allowed.';
        }

        if (str_contains($query, ';')) {
            return 'Multiple statements are not allowed.';
        }

        foreach (self::DENIED_SQL_KEYWORDS as $keyword) {
            $pattern = '/\b' . str_replace(' ', '\s+', preg_quote($keyword, '/')) . '\b/i';

            if (preg_match($pattern, $query) === 1) {
                return 'The query uses a forbidden keyword or function: ' . strtoupper($keyword) . '.';
            }
        }

        return null;
    }
}

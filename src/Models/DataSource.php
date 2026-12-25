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
     * Regex fragments (matched as whole words, case-insensitive) never allowed in
     * a custom data source query: file access, sleeps/locks, COPY, cross-database
     * links, query-from-string helpers, sequence/large-object writes, SELECT INTO
     * and server administration. Defence in depth only: run custom SQL on a
     * read-only `datasources.query_connection`.
     */
    public const DENIED_SQL_PATTERNS = [
        'into', 'outfile', 'dumpfile', 'load_file', 'load\s+data',
        'pg_read_\w+', 'pg_ls_\w+', 'pg_stat_file', 'pg_file_\w+', 'lo_\w+', 'pg_advisory\w*',
        'pg_sleep\w*', 'sleep', 'benchmark', 'waitfor', 'get_lock', 'release_lock',
        'copy', 'dblink\w*', '\w+_to_xml\w*', 'query_to_\w+',
        'setval', 'nextval', 'pg_terminate_backend', 'pg_cancel_backend', 'pg_reload_conf', 'set_config',
        'xp_cmdshell', 'openrowset', 'opendatasource',
        'for\s+update', 'for\s+share', 'for\s+no\s+key\s+update', 'for\s+key\s+share', 'lock\s+in\s+share\s+mode',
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

        // PostgreSQL U&"..." escapes can spell any identifier past the word checks.
        if (preg_match('/\bU&\s*["\']/i', $query) === 1) {
            return 'Unicode-escaped identifiers or strings are not allowed.';
        }

        // A placeholder inside quotes ('{id}', ':name') would break out of the quoted value.
        if (preg_match('/[\'"`]\s*(\{[A-Za-z0-9_]+\}|(?<!:):[A-Za-z_])|\{[A-Za-z0-9_]+\}\s*[\'"`]/', $query) === 1) {
            return 'Placeholders must not be wrapped in quotes; values are quoted automatically.';
        }

        // Scan the raw text and a copy with comments blanked (catches `for/**/update`).
        // Raw is scanned too because stripping `--` could swallow code after a literal '--'.
        $withoutComments = (string) preg_replace(['#/\*.*?\*/#s', '/--[^\n]*/'], ' ', $query);

        foreach (self::DENIED_SQL_PATTERNS as $pattern) {
            foreach ([$query, $withoutComments] as $text) {
                if (preg_match('/\b' . $pattern . '\b/i', $text, $match) === 1) {
                    return 'The query uses a forbidden keyword or function: ' . strtoupper(preg_replace('/\s+/', ' ', $match[0])) . '.';
                }
            }
        }

        return null;
    }
}

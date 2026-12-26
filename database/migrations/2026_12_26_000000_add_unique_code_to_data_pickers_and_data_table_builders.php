<?php

use ESolution\DataSources\Support\DatabaseConnection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /** @var array<string, string> table => unique index name */
    private array $indexes = [
        'data_pickers' => 'data_pickers_code_unique',
        'data_table_builders' => 'data_table_builders_code_unique',
    ];

    public function up(): void
    {
        $schema = Schema::connection(DatabaseConnection::name());

        foreach ($this->indexes as $table => $index) {
            if (! $schema->hasTable($table) || $schema->hasIndex($table, $index)) {
                continue;
            }

            // Never delete data to make the index fit: stop and let the operator resolve duplicates.
            $duplicates = $schema->getConnection()->table($table)
                ->select('code')->groupBy('code')->havingRaw('COUNT(*) > 1')
                ->orderBy('code')->limit(20)->pluck('code')->all();
            if ($duplicates !== []) {
                throw new RuntimeException(sprintf(
                    'Cannot add a unique index on %s.code: duplicate codes exist (%s). Rename or remove the duplicate rows, then run the migration again.',
                    $table,
                    implode(', ', $duplicates)
                ));
            }

            $schema->table($table, fn (Blueprint $blueprint) => $blueprint->unique('code', $index));
        }
    }

    public function down(): void
    {
        $schema = Schema::connection(DatabaseConnection::name());

        foreach ($this->indexes as $table => $index) {
            if ($schema->hasTable($table) && $schema->hasIndex($table, $index)) {
                $schema->table($table, fn (Blueprint $blueprint) => $blueprint->dropUnique($index));
            }
        }
    }
};

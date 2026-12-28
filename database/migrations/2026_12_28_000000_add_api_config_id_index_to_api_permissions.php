<?php

use ESolution\DataSources\Support\DatabaseConnection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const INDEX = 'api_permissions_api_config_id_idx';

    public function up(): void
    {
        $schema = Schema::connection(DatabaseConnection::name());

        // MySQL already indexes the foreign key; PostgreSQL and SQLite do not.
        if (! $schema->hasTable('api_permissions') || $schema->hasIndex('api_permissions', ['api_config_id'])) {
            return;
        }

        $schema->table('api_permissions', fn (Blueprint $table) => $table->index('api_config_id', self::INDEX));
    }

    public function down(): void
    {
        $schema = Schema::connection(DatabaseConnection::name());

        if ($schema->hasTable('api_permissions') && $schema->hasIndex('api_permissions', self::INDEX)) {
            $schema->table('api_permissions', fn (Blueprint $table) => $table->dropIndex(self::INDEX));
        }
    }
};

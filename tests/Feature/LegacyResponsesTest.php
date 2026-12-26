<?php

namespace ESolution\DataSources\Tests\Feature;

use ESolution\DataSources\Contracts\DatabaseDriver;
use ESolution\DataSources\Database\Drivers\PostgresDatabaseDriver;
use ESolution\DataSources\Models\DataSource;
use ESolution\DataSources\Support\DatabaseDriverResolver;
use ESolution\DataSources\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

/**
 * Golden responses of the management and generated (dynamic) APIs, recorded from 2.2.1 (before the
 * envelope existed). With the envelope off the package must answer byte-identically (status + raw body):
 * frontends consume these APIs. Re-record only on purpose:
 *   RECORD_LEGACY=1 vendor/bin/phpunit --filter LegacyResponsesTest
 */
class LegacyResponsesTest extends TestCase
{
    public const FIXTURE = __DIR__ . '/../Fixtures/legacy/responses.json';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // Runtime requests purge/reconnect the connection, so :memory: would lose the schema.
        $database = sys_get_temp_dir() . '/datasources-legacy-test.sqlite';
        touch($database);
        $app['config']->set('database.connections.testing.database', $database);
        $app['config']->set('auth.guards.api', ['driver' => 'session', 'provider' => 'users']);
        $app['config']->set('app.debug', false);
        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
    }

    public function refreshDatabase(): void
    {
        $this->artisan('migrate:fresh');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $n = 0;
        Str::createUuidsUsing(function () use (&$n) {
            return Uuid::fromString(sprintf('00000000-0000-4000-8000-%012d', ++$n));
        });
        Str::createRandomStringsUsing(fn (int $length) => str_repeat('r', $length));
        Carbon::setTestNow('2026-12-01 10:00:00');
        Storage::fake('local');
        config(['datasources.upload_storage.disk' => 'local']);
        Gate::before(fn () => true);
        // SQLite understands the PostgreSQL paging dialect; metadata comes from SQLite's schema instead.
        $this->app->instance(DatabaseDriverResolver::class, new class extends DatabaseDriverResolver {
            public function resolve(?string $connectionName = null): DatabaseDriver
            {
                return new class extends PostgresDatabaseDriver {
                    public function listTables(ConnectionInterface $connection): array
                    {
                        return ['customers'];
                    }

                    public function listColumns(ConnectionInterface $connection, string $table): array
                    {
                        return $table !== 'customers' ? [] : array_map(fn (string $name) => [
                            'name' => $name, 'type' => $name === 'id' ? 'bigint' : 'character varying', 'nullable' => $name !== 'id',
                            'default' => null, 'key' => $name === 'id' ? 'PRI' : '', 'primary' => $name === 'id', 'foreign' => false, 'extra' => '',
                        ], ['id', 'name', 'city', 'created_at', 'updated_at']);
                    }

                    public function listIndexes(ConnectionInterface $connection, string $table): array
                    {
                        return [];
                    }

                    public function listForeignKeys(ConnectionInterface $connection, string $table): array
                    {
                        return [];
                    }
                };
            }
        });
    }

    protected function tearDown(): void
    {
        Str::createUuidsNormally();
        Str::createRandomStringsNormally();
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_off_mode_answers_byte_identically_to_the_legacy_release(): void
    {
        $actual = $this->scenario();

        if (env('RECORD_LEGACY')) {
            // The fixture is the 2.x contract: never overwrite it in CI, and never let a recording run pass.
            $this->assertEmpty(env('CI'), 'RECORD_LEGACY must not be set in CI');
            @mkdir(dirname(self::FIXTURE), 0777, true);
            file_put_contents(self::FIXTURE, json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
            $this->markTestIncomplete('Recorded ' . self::FIXTURE . '; review the diff, then rerun without RECORD_LEGACY.');
        }

        $expected = json_decode(file_get_contents(self::FIXTURE), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(array_keys($expected), array_keys($actual), 'same cases');
        foreach ($expected as $case => $response) {
            $this->assertSame($response, $actual[$case], "legacy response changed: {$case}");
        }
    }

    /**
     * Same scenario with ELGIBOR_RESPONSE_ENVELOPE on: every response is the legacy one converted by the
     * design's mechanical rule (old body -> data, paginator -> data + meta, error -> message/errors,
     * not-found 400 -> 404).
     */
    public function test_on_mode_converts_every_legacy_response_by_the_mechanical_rule(): void
    {
        config(['elgibor.responses.envelope' => true]);
        $legacy = json_decode(file_get_contents(self::FIXTURE), true, flags: JSON_THROW_ON_ERROR);

        foreach ($this->scenario() as $case => $response) {
            $expected = self::envelopeOf($legacy[$case]);
            $this->assertSame($expected['status'], $response['status'], "status: {$case}");
            $this->assertSame($expected, json_decode($response['body'], true), "envelope: {$case}");
        }
    }

    /** @param  array{status: int, body: string}  $legacy */
    private static function envelopeOf(array $legacy): array
    {
        $status = $legacy['status'];
        $old = json_decode($legacy['body'], true);
        $envelope = fn (int $status, string $message, mixed $data = null, mixed $errors = null, ?array $meta = null) => ['status' => $status,
            'message' => $message, 'data' => $data, 'errors' => $errors] + ($meta === null ? [] : ['meta' => $meta]);
        $page = fn (array $p) => ['current_page' => $p['current_page'], 'per_page' => $p['per_page'], 'total' => $p['total'], 'last_page' => $p['last_page']];
        $isPage = fn (mixed $v) => is_array($v) && isset($v['current_page'], $v['last_page']) && array_key_exists('data', $v);

        if ($status < 300) {
            $reason = Response::$statusTexts[$status];
            if ($isPage($old)) {
                return $envelope($status, $reason, $old['data'], null, $page($old));
            }
            $legacyEnvelope = is_array($old) && ! array_is_list($old)
                && (array_key_exists('message', $old) || is_int($old['status'] ?? null) && array_key_exists('data', $old));
            if (! $legacyEnvelope) {
                return $envelope($status, $reason, $old);
            }
            $rest = array_diff_key($old, array_flip(['status', 'message', 'success', 'meta']));
            $data = array_keys($rest) === ['data'] ? $rest['data'] : ($rest === [] ? null : $rest);
            $message = $old['message'] ?? $reason;

            return $isPage($data)
                ? $envelope($status, $message, $data['data'], null, $page($data))
                : $envelope($status, $message, $data, null, $old['meta'] ?? null);
        }

        $notFound400 = $status === 400 && str_ends_with((string) ($old['message'] ?? $old['error'] ?? ''), 'not found');
        $status = $notFound400 ? 404 : $status;
        $message = match (true) {
            $old === ['message' => 'Unauthenticated.'] => 'Unauthenticated.',
            $status >= 500 => 'Server error.',
            str_starts_with((string) ($old['message'] ?? ''), 'No query results') => 'Not found.', // never names the model
            default => is_string($old['message'] ?? null) ? $old['message'] : (is_string($old['error'] ?? null) ? $old['error'] : Response::$statusTexts[$status]),
        };
        $errors = $old['errors'] ?? (is_array($old['error'] ?? null) ? $old['error'] : ($old['data']['errors'] ?? null));

        return $envelope($status, $message, null, $errors);
    }

    public function test_on_mode_keeps_host_routes_and_package_services_called_from_them_unchanged(): void
    {
        config(['elgibor.responses.envelope' => true]);
        Route::middleware('api')->get('host/picker', fn () => app(\ESolution\DataSources\Controllers\DataPickerController::class)->show(request(), 'NOPE'));

        $this->getJson('/host/picker')->assertStatus(400)->assertExactJson(['error' => 'Data picker not found']);
    }

    /**
     * @return array<string, array{status: int, body: string}>
     */
    protected function scenario(): array
    {
        $out = [];
        $rec = function (string $case, TestResponse $r) use (&$out): TestResponse {
            $out[$case] = ['status' => $r->getStatusCode(), 'body' => (string) $r->getContent()];

            return $r;
        };

        Schema::create('customers', function ($table) {
            $table->id();
            $table->string('name');
            $table->string('city')->nullable();
            $table->timestamps();
        });
        DB::table('customers')->insert([
            ['name' => 'Ana', 'city' => 'Jakarta', 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'Budi', 'city' => 'Bandung', 'created_at' => now(), 'updated_at' => now()],
        ]);

        // --- Unauthenticated (dynamic + management) ---------------------------------------------
        $rec('management_401', $this->getJson('/api/form-builder'));
        $rec('dynamic_401', $this->getJson('/api/customers-list'));

        $this->actingAs(new GenericUser(['id' => 1, 'name' => 'Tester']), 'api');

        // --- Form builder ---------------------------------------------------------------------
        $rec('form_store_201', $this->postJson('/api/form-builder', ['code' => 'F1', 'name' => 'Form one', 'schema' => ['fields' => [['name' => 'a']]]]));
        $rec('form_store_422', $this->postJson('/api/form-builder', ['code' => 'F1']));
        $rec('form_index_200', $this->getJson('/api/form-builder'));
        $rec('form_index_paged_200', $this->getJson('/api/form-builder?page=1&per_page=5'));
        $rec('form_show_id_200', $this->getJson('/api/form-builder/id/1'));
        $rec('form_show_id_404', $this->getJson('/api/form-builder/id/99'));
        $rec('form_show_code_200', $this->getJson('/api/form-builder/F1'));
        $rec('form_show_code_404', $this->getJson('/api/form-builder/NOPE'));
        $rec('form_update_200', $this->putJson('/api/form-builder/1', ['code' => 'F1', 'name' => 'Form 1', 'schema' => ['fields' => []]]));
        $rec('form_update_404', $this->putJson('/api/form-builder/99', ['code' => 'F9', 'name' => 'x', 'schema' => []]));
        $rec('form_status_200', $this->patchJson('/api/form-builder/1/status', ['enabled' => false]));
        $rec('form_status_404', $this->patchJson('/api/form-builder/99/status', ['enabled' => false]));
        $rec('form_export_422', $this->postJson('/api/form-builder/export', []));
        $rec('form_import_422', $this->postJson('/api/form-builder/import', []));
        $rec('form_import_200', $this->post('/api/form-builder/import', [
            'file' => UploadedFile::fake()->createWithContent('forms.json', json_encode(['version' => 1, 'exported_at' => '2026-12-01 10:00:00', 'items' => [['code' => 'F2', 'name' => 'Two', 'schema' => ['fields' => []]]]])),
        ], ['Accept' => 'application/json']));
        $rec('form_docs_200', $this->getJson('/api/form-builder/docs'));
        $rec('form_destroy_200', $this->deleteJson('/api/form-builder/1'));
        $rec('form_destroy_404', $this->deleteJson('/api/form-builder/1'));

        // --- Data source (management) ----------------------------------------------------------
        $rec('ds_tables_200', $this->getJson('/api/data-source/tables'));
        $rec('ds_columns_200', $this->getJson('/api/data-source/tables/customers/columns'));
        $rec('ds_columns_404', $this->getJson('/api/data-source/tables/missing_table/columns'));
        $rec('ds_validate_200', $this->postJson('/api/data-source/query/validate', ['query' => 'select 1 as a']));
        $rec('ds_validate_422', $this->postJson('/api/data-source/query/validate', ['query' => 'delete from customers']));
        $rec('ds_query_columns_200', $this->postJson('/api/data-source/query/columns', ['query' => 'select id, name from customers']));
        $rec('ds_store_201', $this->postJson('/api/data-source', [
            'name' => 'customers-list', 'use_custom_query' => false, 'table_name' => 'customers', 'columns' => ['id', 'name', 'city'],
        ]));
        $rec('ds_store_custom_201', $this->postJson('/api/data-source', [
            'name' => 'customer-names', 'use_custom_query' => true, 'custom_query' => 'select name from customers order by name',
        ]));
        $rec('ds_store_422', $this->postJson('/api/data-source', ['use_custom_query' => false]));
        $rec('ds_index_200', $this->getJson('/api/data-source'));
        $rec('ds_index_paged_200', $this->getJson('/api/data-source?page=1'));
        $rec('ds_show_200', $this->getJson('/api/data-source/1'));
        $rec('ds_show_422', $this->getJson('/api/data-source/999'));
        $rec('ds_update_200', $this->putJson('/api/data-source/2', [
            'name' => 'customer-names', 'use_custom_query' => true, 'custom_query' => 'select name, city from customers order by name',
        ]));
        $rec('ds_update_422', $this->putJson('/api/data-source/999', ['name' => 'x', 'use_custom_query' => true, 'custom_query' => 'select 1']));
        $rec('ds_execute_id_422', $this->getJson('/api/data-source/999/query'));
        $rec('ds_execute_name_200', $this->getJson('/api/data-source/customer-names'));

        // --- Data source runtime (dynamic catch-all) -----------------------------------------
        $rec('runtime_ds_200', $this->getJson('/api/customers-list'));
        $rec('runtime_ds_paged_200', $this->getJson('/api/customers-list?page=1&per_page=1'));
        $rec('runtime_custom_200', $this->getJson('/api/customer-names'));
        $rec('runtime_unknown_404', $this->getJson('/api/does/not/exist'));
        $rec('runtime_x_tenant_422', $this->getJson('/api/customers-list', ['X-Tenant' => 'other']));
        $rec('ds_destroy_200', $this->deleteJson('/api/data-source/2'));
        $rec('ds_destroy_422', $this->deleteJson('/api/data-source/2'));

        // --- Data picker (not found = 400) ---------------------------------------------------
        $picker = ['code' => 'P1', 'name' => 'Picker', 'filters' => [['type' => 'text', 'label' => 'Name', 'name' => 'name']],
            'columns' => [['header' => 'Name', 'detail' => 'name']], 'params' => ['data_source_id' => 1, 'data_source_name' => 'customer-names']];
        $rec('picker_store_201', $this->postJson('/api/data-picker', $picker));
        $rec('picker_store_422', $this->postJson('/api/data-picker', $picker));
        $rec('picker_index_200', $this->getJson('/api/data-picker'));
        $rec('picker_show_200', $this->getJson('/api/data-picker/P1'));
        $rec('picker_show_400', $this->getJson('/api/data-picker/NOPE'));
        $rec('picker_update_200', $this->putJson('/api/data-picker/P1', ['name' => 'Picker 1'] + $picker));
        $rec('picker_update_400', $this->putJson('/api/data-picker/NOPE', ['code' => 'NOPE'] + $picker));
        $rec('picker_destroy_200', $this->deleteJson('/api/data-picker/P1'));
        $rec('picker_destroy_400', $this->deleteJson('/api/data-picker/NOPE'));

        // --- Table builder (not found = 400) -------------------------------------------------
        $table = ['code' => 'T1', 'name' => 'Table', 'columns' => [['header' => 'Name', 'detail' => 'name']],
            'params' => ['source_type' => 'data_source', 'data_source_id' => 1, 'data_source_name' => 'customer-names']];
        $rec('table_store_201', $this->postJson('/api/table-builder', $table));
        $rec('table_store_422', $this->postJson('/api/table-builder', ['code' => 'T1']));
        $rec('table_index_200', $this->getJson('/api/table-builder'));
        $rec('table_show_200', $this->getJson('/api/table-builder/T1'));
        $rec('table_show_400', $this->getJson('/api/table-builder/NOPE'));
        $rec('table_update_200', $this->putJson('/api/table-builder/T1', ['name' => 'Table 1'] + $table));
        $rec('table_update_400', $this->putJson('/api/table-builder/NOPE', ['code' => 'NOPE'] + $table));
        $rec('table_custom_api_422', $this->postJson('/api/table-builder/custom-api/test', ['api_config' => ['type' => 'external', 'method' => 'GET', 'url' => 'http://127.0.0.1/x']]));
        $rec('table_destroy_200', $this->deleteJson('/api/table-builder/T1'));
        $rec('table_destroy_400', $this->deleteJson('/api/table-builder/T1'));

        // --- API builder + generated API (not found = 400) -----------------------------------
        $api = [
            'endpoint' => 'customers', 'method' => 'POST',
            'params' => [['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'city', 'type' => 'string']],
            'parent_table' => ['table_name' => 'customers', 'primary_key' => 'id', 'data_params' => ['name' => 'name', 'city' => 'city']],
            'use_default_middlewares' => false, 'generate_listener' => false, 'generate_before_execute_hook' => false,
        ];
        // Hook generation is off by default: the store fails (and its error path needs stancl's tenant()).
        $rec('api_store_500', $this->postJson('/api/api-config', ['endpoint' => 'other', 'generate_listener' => true] + $api));
        $rec('api_store_201', $this->postJson('/api/api-config', $api));
        $apiId = DB::table('api_configs')->where('endpoint', 'customers')->value('id');
        $rec('api_store_422', $this->postJson('/api/api-config', ['method' => 'GET']));
        $rec('api_defaults_200', $this->getJson('/api/data-api-builder/defaults'));
        $rec('api_index_200', $this->getJson('/api/api-config'));
        $rec('api_show_200', $this->getJson("/api/api-config/{$apiId}"));
        $rec('api_show_400', $this->getJson('/api/api-config/999'));
        $rec('api_update_200', $this->putJson("/api/api-config/{$apiId}", ['description' => 'Create customers'] + $api));
        $rec('api_update_400', $this->putJson('/api/api-config/999', $api));
        $rec('runtime_api_post_200', $this->postJson('/api/customers', ['name' => 'Citra', 'city' => 'Medan']));
        $rec('runtime_api_post_422', $this->postJson('/api/customers', ['city' => 'Medan']));
        $rec('api_destroy_200', $this->deleteJson("/api/api-config/{$apiId}"));
        $rec('api_destroy_400', $this->deleteJson("/api/api-config/{$apiId}"));

        // --- Upload builder + generated upload API ---------------------------------------------
        $upload = ['code' => 'U1', 'name' => 'Docs', 'endpoint' => 'upload/docs', 'upload_path' => 'uploads', 'allowed_extensions' => ['png'], 'multiple' => false, 'middlewares' => []];
        $rec('upload_defaults_200', $this->getJson('/api/upload-builder/defaults'));
        $rec('upload_store_201', $this->postJson('/api/upload-builder', $upload));
        $rec('upload_store_422', $this->postJson('/api/upload-builder', ['code' => 'U1']));
        $rec('upload_index_200', $this->getJson('/api/upload-builder'));
        $rec('upload_index_paged_200', $this->getJson('/api/upload-builder?page=1&per_page=5'));
        $rec('upload_show_200', $this->getJson('/api/upload-builder/1'));
        $rec('upload_show_404', $this->getJson('/api/upload-builder/99'));
        $rec('upload_update_200', $this->putJson('/api/upload-builder/1', ['name' => 'Docs 1'] + $upload));
        $rec('upload_status_200', $this->patchJson('/api/upload-builder/1/status', ['enabled' => true]));
        $rec('runtime_upload_422', $this->post('/api/upload/docs', ['file' => UploadedFile::fake()->createWithContent('a.php', '<?php')], ['Accept' => 'application/json']));
        $rec('runtime_upload_200', $this->post('/api/upload/docs', ['file' => UploadedFile::fake()->image('photo.png')], ['Accept' => 'application/json']));
        $rec('upload_destroy_200', $this->deleteJson('/api/upload-builder/1'));
        $rec('upload_destroy_404', $this->deleteJson('/api/upload-builder/1'));

        // --- Import builder --------------------------------------------------------------------
        $rec('import_defaults_200', $this->getJson('/api/import-builder/defaults'));
        $rec('import_index_200', $this->getJson('/api/import-builder'));
        $rec('import_store_422', $this->postJson('/api/import-builder', []));
        $rec('import_show_404', $this->getJson('/api/import-builder/99'));
        $rec('import_update_404', $this->putJson('/api/import-builder/99', []));
        $rec('import_destroy_404', $this->deleteJson('/api/import-builder/99'));
        $rec('runtime_import_404', $this->postJson('/api/nothing/import'));

        // --- Misc ------------------------------------------------------------------------------
        $rec('runtime_variables_200', $this->getJson('/api/runtime-variables'));

        // A broken table behind a runtime API: Laravel's default 500 body (debug off).
        DataSource::query()->forceCreate(['name' => 'broken', 'table_name' => 'missing_table', 'use_custom_query' => false, 'columns' => ['id']]);
        $rec('runtime_broken_500', $this->getJson('/api/broken'));

        return $out;
    }
}

<?php

namespace ESolution\DataSources\Tests\Feature;

use ESolution\DataSources\Contracts\DatabaseDriver;
use ESolution\DataSources\Database\Drivers\PostgresDatabaseDriver;
use ESolution\DataSources\Models\DataPicker;
use ESolution\DataSources\Models\DataSource;
use ESolution\DataSources\Models\FormBuilder;
use ESolution\DataSources\Services\Import\ImportTemplateReader;
use ESolution\DataSources\Support\DatabaseConnection;
use ESolution\DataSources\Support\DatabaseDriverResolver;
use ESolution\DataSources\Support\PerPage;
use ESolution\DataSources\Tests\Support\FakeTenancy;
use ESolution\DataSources\Tests\TestCase;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use ZipArchive;

class HardeningTest extends TestCase
{
    /** @var array<int, string> abilities granted to the acting user */
    protected array $granted = [];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // Runtime requests purge/reconnect the connection, so :memory: would lose the schema.
        $database = sys_get_temp_dir() . '/datasources-hardening-test.sqlite';
        touch($database);
        $app['config']->set('database.connections.testing.database', $database);
        $app['config']->set('auth.guards.api', ['driver' => 'session', 'provider' => 'users']);
        $app['config']->set('app.debug', false);
    }

    public function refreshDatabase(): void
    {
        $this->artisan('migrate:fresh');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Gate::before(fn ($user, string $ability) => in_array($ability, $this->granted, true) ? true : null);
    }

    protected function actAs(array $abilities = [], array $attributes = []): static
    {
        $this->granted = $abilities;

        return $this->actingAs(new GenericUser(['id' => 1, 'name' => 'Tester'] + $attributes), 'api');
    }

    // --- per_page cap -----------------------------------------------------------

    public function test_per_page_is_clamped_to_the_configured_maximum(): void
    {
        $this->assertSame(100, PerPage::resolve('1000000'));
        $this->assertSame(10, PerPage::resolve(null));
        $this->assertSame(10, PerPage::resolve('abc'));
        $this->assertSame(20, PerPage::resolve(-5, 20));
        $this->assertSame(7, PerPage::resolve('7'));

        config(['datasources.pagination.max_per_page' => 25]);
        $this->assertSame(25, PerPage::resolve(500));
    }

    public function test_management_list_caps_per_page(): void
    {
        config(['datasources.pagination.max_per_page' => 2]);
        foreach (['A', 'B', 'C'] as $code) {
            FormBuilder::query()->create(['code' => $code, 'name' => $code, 'schema' => []]);
        }

        $this->actAs(['FormBuilder.Forms.View'])
            ->getJson('/api/form-builder?page=1&per_page=100000')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonCount(2, 'data');
    }

    public function test_runtime_data_source_caps_per_page_and_counts_in_the_database(): void
    {
        config(['datasources.pagination.max_per_page' => 2]);
        // SQLite understands the PostgreSQL LIMIT/OFFSET form used for runtime paging.
        $this->app->instance(DatabaseDriverResolver::class, new class extends DatabaseDriverResolver {
            public function resolve(?string $connectionName = null): DatabaseDriver
            {
                return new PostgresDatabaseDriver();
            }
        });
        DataSource::query()->forceCreate([
            'name' => 'numbers',
            'table_name' => '',
            'use_custom_query' => true,
            'custom_query' => 'select 1 as n union all select 2 union all select 3',
            'columns' => [],
        ]);

        $this->actAs()->getJson('/api/numbers?page=1&per_page=100000')
            ->assertOk()
            ->assertJsonPath('per_page', 2)
            ->assertJsonPath('total', 3)
            ->assertJsonCount(2, 'data');
    }

    public function test_count_falls_back_to_a_full_read_on_mysql_duplicate_column_error(): void
    {
        $pdoError = new \PDOException("SQLSTATE[42S21]: Column already exists: 1060 Duplicate column name 'id'");
        $pdoError->errorInfo = ['42S21', 1060, "Duplicate column name 'id'"];
        $connection = \Mockery::mock(\Illuminate\Database\ConnectionInterface::class);
        $connection->shouldReceive('selectOne')->once()->andThrow(new QueryException('mysql', 'select count(*)', [], $pdoError));
        $connection->shouldReceive('select')->once()->with('select * from a join b', [])->andReturn([(object) [], (object) [], (object) []]);

        $count = \Closure::bind(fn ($c, $q) => $this->countRows($c, $q), app(\ESolution\DataSources\Services\DataQueryService::class), \ESolution\DataSources\Services\DataQueryService::class);
        $this->assertSame(3, $count($connection, 'select * from a join b'));

        // Any other database error is not swallowed.
        $other = new \PDOException('syntax error');
        $other->errorInfo = ['42000', 1064, 'syntax error'];
        $connection = \Mockery::mock(\Illuminate\Database\ConnectionInterface::class);
        $connection->shouldReceive('selectOne')->once()->andThrow(new QueryException('mysql', 'select count(*)', [], $other));
        $connection->shouldNotReceive('select');
        $this->expectException(QueryException::class);
        $count($connection, 'select bad');
    }

    public function test_exports_read_rows_lazily_and_still_return_every_record(): void
    {
        FormBuilder::query()->create(['code' => 'F1', 'name' => 'Form', 'schema' => []]);
        DB::table('data_table_builders')->insert(['code' => 'T1', 'name' => 'Table', 'columns' => '[]', 'params' => '[]']);
        DataSource::query()->forceCreate(['name' => 'ds1', 'table_name' => 't', 'use_custom_query' => false, 'columns' => []]);
        $this->actAs(['FormBuilder.Forms.View', 'FormBuilder.Tables.View', 'FormBuilder.DataSources.View', 'FormBuilder.Apis.View', 'FormBuilder.Uploads.View']);

        $this->assertSame('F1', json_decode($this->get('/api/form-builder/export-all')->streamedContent(), true)['items'][0]['code']);
        $this->assertSame('F1', json_decode($this->postJson('/api/form-builder/export', ['codes' => ['F1']])->streamedContent(), true)['items'][0]['code']);
        $this->assertSame('T1', json_decode($this->postJson('/api/table-builder/export')->streamedContent(), true)[0]['code']);
        $this->assertSame('ds1', json_decode($this->postJson('/api/data-source/export')->streamedContent(), true)[0]['name']);
        $this->assertSame([], json_decode($this->postJson('/api/data-api-builder/export')->streamedContent(), true));
        $this->assertSame([], json_decode($this->postJson('/api/upload-builder/export')->streamedContent(), true));
    }

    // --- streamed XLSX import -------------------------------------------------

    public function test_small_xlsx_is_read_from_every_sheet(): void
    {
        $path = $this->makeXlsx([
            'Orders' => '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c></row>'
                . '<row r="2"><c r="A2" t="s"><v>2</v></c><c r="B2"><v>5</v></c></row>'
                . '<row r="3"><c r="B3" t="inlineStr"><is><t>7</t></is></c></row>',
            'Lines' => '<row r="1"><c r="A1" t="inlineStr"><is><t>sku</t></is></c><c r="B1" t="inlineStr"><is><t>qty</t></is></c></row>'
                . '<row r="2"><c r="A2" t="inlineStr"><is><t>X-1</t></is></c><c r="B2"><v>2</v></c></row>',
        ], ['code', 'amount', 'INV-1']);

        $workbook = (new ImportTemplateReader())->readAllRows($path);

        $this->assertSame(['Orders', 'Lines'], $workbook['metadata']['sheet_names']);
        $this->assertSame([
            ['row' => 2, 'data' => ['code' => 'INV-1', 'amount' => '5']],
            ['row' => 3, 'data' => ['code' => null, 'amount' => '7']],
        ], $workbook['worksheets']['Orders']['rows']);
        $this->assertSame([['row' => 2, 'data' => ['sku' => 'X-1', 'qty' => '2']]], $workbook['worksheets']['Lines']['rows']);

        $this->assertSame('X-1', (new ImportTemplateReader())->readRows($path, 'Lines')['rows'][0]['data']['sku']);
    }

    public function test_truncated_worksheet_xml_fails_instead_of_importing_part_of_it(): void
    {
        $path = $this->makeXlsx([
            'Orders' => '<row r="1"><c r="A1" t="inlineStr"><is><t>a</t></is></c><c r="B1" t="inlineStr"><is><t>b</t></is></c></row>'
                . '<row r="2"><c r="A2"><v>1</v></c><c r="B2"><v>2</v></c></row><row r="3"><c r="A3"><v>',
        ], [], false);

        $this->expectException(\RuntimeException::class);
        (new ImportTemplateReader())->readAllRows($path);
    }

    /**
     * @param array<string, string> $sheets name => sheetData inner XML
     * @param array<int, string> $sharedStrings
     */
    protected function makeXlsx(array $sheets, array $sharedStrings, bool $closeSheets = true): string
    {
        $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $rns = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $path = tempnam(sys_get_temp_dir(), 'xlsx') . '.xlsx';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        $sheetTags = $rels = '';
        $index = 0;
        foreach ($sheets as $name => $rows) {
            $index++;
            $sheetTags .= '<sheet name="' . $name . '" sheetId="' . $index . '" r:id="rId' . $index . '"/>';
            $rels .= '<Relationship Id="rId' . $index . '" Target="worksheets/sheet' . $index . '.xml" Type="' . $rns . '/worksheet"/>';
            $zip->addFromString('xl/worksheets/sheet' . $index . '.xml', '<?xml version="1.0"?><worksheet xmlns="' . $ns . '"><sheetData>'
                . $rows . ($closeSheets ? '</sheetData></worksheet>' : ''));
        }
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="' . $ns . '" xmlns:r="' . $rns . '"><sheets>' . $sheetTags . '</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rels . '</Relationships>');
        if ($sharedStrings !== []) {
            $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0"?><sst xmlns="' . $ns . '">'
                . implode('', array_map(static fn (string $text): string => '<si><t>' . $text . '</t></si>', $sharedStrings)) . '</sst>');
        }
        $zip->close();

        return $path;
    }

    // --- unique codes -----------------------------------------------------------

    public function test_picker_and_table_builder_codes_are_unique_in_the_database(): void
    {
        foreach (['data_pickers', 'data_table_builders'] as $table) {
            DB::table($table)->insert(['code' => 'DUP', 'name' => 'one']);
            try {
                DB::table($table)->insert(['code' => 'DUP', 'name' => 'two']);
                $this->fail($table . '.code accepted a duplicate.');
            } catch (QueryException) {
                $this->assertSame(1, DB::table($table)->where('code', 'DUP')->count());
            }
        }
    }

    public function test_unique_code_migration_refuses_to_run_over_duplicates(): void
    {
        $migration = require __DIR__ . '/../../database/migrations/2026_12_26_000000_add_unique_code_to_data_pickers_and_data_table_builders.php';
        $migration->down();
        DB::table('data_pickers')->insert([['code' => 'P1', 'name' => 'a'], ['code' => 'P1', 'name' => 'b']]);

        try {
            $migration->up();
            $this->fail('Migration ran over duplicate codes.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('data_pickers.code', $exception->getMessage());
            $this->assertStringContainsString('P1', $exception->getMessage());
        }
        $this->assertSame(2, DB::table('data_pickers')->where('code', 'P1')->count());

        DB::table('data_pickers')->where('name', 'b')->update(['code' => 'P2']);
        $migration->up();
        $this->assertTrue(Schema::hasIndex('data_pickers', 'data_pickers_code_unique'));
        $this->assertTrue(Schema::hasIndex('data_table_builders', 'data_table_builders_code_unique'));
    }

    public function test_picker_create_and_update_reject_an_existing_code(): void
    {
        DataPicker::query()->create(['code' => 'TAKEN', 'name' => 'Taken', 'filters' => [], 'columns' => [], 'params' => []]);
        DataPicker::query()->create(['code' => 'MINE', 'name' => 'Mine', 'filters' => [], 'columns' => [], 'params' => []]);
        $payload = ['code' => 'TAKEN', 'name' => 'x', 'filters' => [], 'columns' => [], 'params' => []];

        $this->actAs(['FormBuilder.DataPickers.Create', 'FormBuilder.DataPickers.Edit']);
        $this->postJson('/api/data-picker', $payload)->assertStatus(422)->assertJsonValidationErrors('code');
        $this->putJson('/api/data-picker/MINE', $payload)->assertStatus(422)->assertJsonValidationErrors('code');
    }

    // --- logs never carry query strings ------------------------------------------

    public function test_custom_api_failure_log_and_response_omit_query_strings(): void
    {
        Log::spy();
        Http::fake(fn () => throw new ConnectionException('cURL error 7: Failed to connect to 93.184.215.14 for http://93.184.215.14/items?sig=Q1W2E3&page=1'));

        $response = $this->actAs(['FormBuilder.Tables.Run'])->postJson('/api/table-builder/custom-api/test', [
            'api_config' => [
                'type' => 'external',
                'method' => 'GET',
                'url' => 'http://user:pw@93.184.215.14/items?sig=Q1W2E3&page=1',
            ],
        ]);

        $response->assertStatus(422);
        $this->assertStringNotContainsString('Q1W2E3', $response->getContent());
        $this->assertStringNotContainsString(':pw@', $response->getContent());
        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context): bool {
            $logged = json_encode($context);

            return $message === 'Custom API test failed.'
                && $context['url'] === 'http://[REDACTED]@93.184.215.14/items'
                && ! str_contains($logged, 'Q1W2E3')
                && ! str_contains($logged, ':pw@');
        })->once();
    }

    // --- config instead of env() ----------------------------------------------------

    public function test_package_connection_is_read_from_config_not_env(): void
    {
        config(['datasources.database_connection' => null, 'tenancy.database.central_connection' => null]);
        $previous = getenv('DB_CONNECTION');
        putenv('DB_CONNECTION=env-only');
        $_ENV['DB_CONNECTION'] = $_SERVER['DB_CONNECTION'] = 'env-only';

        try {
            $this->assertSame(config('database.default'), DatabaseConnection::name());
        } finally {
            putenv('DB_CONNECTION=' . $previous);
            $_ENV['DB_CONNECTION'] = $_SERVER['DB_CONNECTION'] = $previous;
        }
    }

    // --- tenant selection only through the middleware -------------------------------

    public function test_picker_route_rejects_a_tenant_the_user_does_not_belong_to(): void
    {
        config(['database.connections.tenant_conn' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        $tenancy = new FakeTenancy();
        $this->app->instance('Stancl\\Tenancy\\Tenancy', $tenancy);

        $this->actAs(['FormBuilder.DataPickers.View'], ['tenant_id' => 'a'])
            ->getJson('/api/data-picker', ['X-Tenant' => 'b'])
            ->assertStatus(403);
        $this->assertSame([], $tenancy->initializedWith);

        // Own tenant: the middleware initializes once; the controller does not re-initialize.
        $this->actAs(['FormBuilder.DataPickers.View'], ['tenant_id' => 'a'])
            ->getJson('/api/data-picker', ['X-Tenant' => 'a'])
            ->assertOk();
        $this->assertSame(['a'], $tenancy->initializedWith);
        $this->assertSame(1, $tenancy->ended);
    }
}

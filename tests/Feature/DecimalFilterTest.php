<?php

namespace ESolution\DataSources\Tests\Feature;

use ESolution\DataSources\Models\DataSource;
use ESolution\DataSources\Services\DataQueryService;
use ESolution\DataSources\Tests\TestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Float/numeric filters bind exact decimal strings. Also run on PostgreSQL and MySQL in CI
 * (DB_CONNECTION=pgsql|mysql): SQLite hides type issues.
 */
class DecimalFilterTest extends TestCase
{
    /** Fresh schema per test without a wrapping transaction: runtime queries may reconnect. */
    public function refreshDatabase(): void
    {
        $this->artisan('migrate:fresh');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        if ($app['config']->get('database.connections.testing.driver') === 'sqlite') {
            // Runtime requests purge/reconnect the connection, so :memory: would lose the table.
            $database = sys_get_temp_dir() . '/datasources-decimal-test.sqlite';
            @unlink($database);
            touch($database);
            $app['config']->set('database.connections.testing.database', $database);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('ledger_amounts');
        Schema::create('ledger_amounts', function ($table) {
            $table->id();
            $table->string('ref');
            $table->decimal('amount', 20, 2);
            $table->integer('qty');
        });
        DB::table('ledger_amounts')->insert([
            ['ref' => 'A', 'amount' => '123456789012345.67', 'qty' => 5],
            ['ref' => 'B', 'amount' => '123456789012345.66', 'qty' => 6],
            ['ref' => 'C', 'amount' => '0.30', 'qty' => 7],
        ]);
    }

    /** @return array<string, array{0: string, 1: string, 2: array<int, string>}> */
    public static function filters(): array
    {
        return [
            'float =, large .67' => ['float', '123456789012345.67', ['A']],
            'float =, large .66' => ['float', '123456789012345.66', ['B']],
            'numeric =, large .67' => ['numeric', '123456789012345.67', ['A']],
            'float =, small' => ['float', '0.3', ['C']],
        ];
    }

    /** @dataProvider filters */
    #[\PHPUnit\Framework\Attributes\DataProvider('filters')]
    public function test_table_filter_matches_decimal_column_exactly(string $type, string $amount, array $refs): void
    {
        $this->requireServerDatabase();
        $this->assertSame($refs, $this->refs($this->tableSource($type), ['amount' => $amount]));
    }

    public function test_custom_query_float_parameter_matches_exactly(): void
    {
        $this->assertSame(['A'], $this->refs($this->customSource(), ['amount' => '123456789012345.67']));
        $this->assertSame(['B'], $this->refs($this->customSource(), ['amount' => '123456789012345.66']));
    }

    public function test_filter_beyond_double_precision_on_mysql_and_postgresql(): void
    {
        $this->requireServerDatabase();

        // Both values are the same IEEE double; only an exact decimal comparison tells them apart.
        DB::table('ledger_amounts')->insert([
            ['ref' => 'D', 'amount' => '12345678901234567.01', 'qty' => 0],
            ['ref' => 'E', 'amount' => '12345678901234567.02', 'qty' => 0],
        ]);

        $this->assertSame(['D'], $this->refs($this->tableSource('float'), ['amount' => '12345678901234567.01']));
    }

    public function test_decimal_filter_on_integer_column_compares_by_value(): void
    {
        $this->requireServerDatabase();

        $this->assertSame(['A'], $this->refs($this->tableSource('float', 'qty'), ['qty' => '5.0']));
        $this->assertSame([], $this->refs($this->tableSource('float', 'qty'), ['qty' => '5.5']));
        $this->assertSame(['B', 'C'], $this->refs($this->tableSource('float', 'qty', '>'), ['qty' => '5.5']));
    }

    public function test_custom_query_float_parameter_on_integer_column_compares_by_value(): void
    {
        $source = fn () => $this->source(true, 'select ref from ledger_amounts where qty = :qty order by ref', [
            ['name' => 'qty', 'type' => 'float', 'required' => true],
        ]);

        $this->assertSame(['A'], $this->refs($source(), ['qty' => '5.0']));
        $this->assertSame([], $this->refs($source(), ['qty' => '5.5']));
    }

    public function test_like_filter_on_float_parameter_takes_partial_input_unvalidated(): void
    {
        $this->requireServerDatabase();

        // Partial numeric input such as "12." is a contains-search, not a number.
        DB::table('ledger_amounts')->insert(['ref' => 'X12.', 'amount' => '1', 'qty' => 1]);
        $this->assertSame(['X12.'], $this->refs($this->tableSource('float', 'ref', 'LIKE'), ['ref' => '12.']));
    }

    /** @return array<string, array{0: mixed}> */
    public static function invalidNumbers(): array
    {
        return [
            'exponent' => ['1e5'],
            'NaN' => ['NAN'],
            'INF' => ['INF'],
            'thousands separator' => ['1,000.00'],
            'comma decimal' => ['0,30'],
            'underscore' => ['1_000'],
            'hex' => ['0x1A'],
            'trailing dot' => ['1.'],
            'array' => [['1']],
        ];
    }

    /** @dataProvider invalidNumbers */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidNumbers')]
    public function test_non_plain_numbers_are_rejected(mixed $amount): void
    {
        $response = $this->service()->executeForDataSource(Request::create('/x', 'GET', ['amount' => $amount]), $this->customSource(), 'dec');

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('plain decimal number', (string) $response->getContent());
    }

    protected function requireServerDatabase(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            // Table-mode data sources support mysql/pgsql only; SQLite also stores decimals as REAL.
            $this->markTestSkipped('Runs on MySQL/PostgreSQL (CI job "databases").');
        }
    }

    protected function customSource(): DataSource
    {
        return $this->source(true, 'select ref from ledger_amounts where amount = :amount order by ref', [
            ['name' => 'amount', 'type' => 'float', 'required' => true],
        ]);
    }

    protected function tableSource(string $type, string $column = 'amount', string $operator = '='): DataSource
    {
        return $this->source(false, '', [], [(object) [
            'param_name' => $column,
            'param_type' => $type,
            'is_required' => 1,
            'param_default_value' => null,
            'operator' => $operator,
        ]]);
    }

    protected function source(bool $custom, string $sql, array $customParameters = [], array $parameters = []): DataSource
    {
        $dataSource = new DataSource();
        $dataSource->use_custom_query = $custom ? 1 : 0;
        $dataSource->custom_query = $sql;
        $dataSource->table_name = 'ledger_amounts';
        $dataSource->columns = ['ref'];
        $dataSource->custom_parameters = $customParameters;
        $dataSource->setRelation('parameters', new Collection($parameters));
        $dataSource->setRelation('hooks', collect());

        return $dataSource;
    }

    /** @return array<int, string> */
    protected function refs(DataSource $dataSource, array $query): array
    {
        $response = $this->service()->executeForDataSource(Request::create('/x', 'GET', $query), $dataSource, 'dec_' . md5(serialize($query)));
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $refs = array_column($response->getData(true)['data'] ?? [], 'ref');
        sort($refs);

        return $refs;
    }

    protected function service(): DataQueryService
    {
        return app(DataQueryService::class);
    }
}

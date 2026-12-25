<?php

namespace ESolution\DataSources\Tests\Unit\Models;

use ESolution\DataSources\Models\DataSource;
use ESolution\DataSources\Tests\TestCase;

class DataSourceValidateQueryTest extends TestCase
{
    public function test_it_allows_multiline_select_queries(): void
    {
        $query = <<<SQL
SELECT
    p.id,
    p.name
FROM products p
SQL;

        $this->assertTrue(DataSource::validateQuery($query));
    }

    public function test_it_rejects_non_select_queries(): void
    {
        $this->assertFalse(DataSource::validateQuery('UPDATE products SET name = "x"'));
    }

    public function test_it_rejects_multiple_statements_and_denied_keywords(): void
    {
        foreach ([
            'select 1; drop table users',
            "select load_file('/etc/passwd')",
            'select * from users into outfile "/tmp/u"',
            'select * from users INTO/**/DUMPFILE "/tmp/u"',
            "select pg_read_file('/etc/passwd')",
            'select pg_sleep(5)',
            'select benchmark(1000000, md5(1))',
            "select * from dblink('x', 'select 1') as t(a int)",
            'select * from users for update',
            "select pg_sleep_for('5 seconds')",
            "select query_to_xml('delete from users', true, false, '')",
            'select U&"pg\\005Fread\\005Ffile"(\'/etc/passwd\')',
            "select setval('users_id_seq', 1)",
            "select * from users where name = ':name'",
            "select * from users where id = '{id}'",
            'select * from users for/**/update',
            "select * from users for -- x\n update",
            'select pg_advisory_lock(1)',
            "select pg_file_write('/tmp/x', 'y', false)",
        ] as $query) {
            $this->assertFalse(DataSource::validateQuery($query), $query);
        }
    }

    public function test_it_allows_a_trailing_semicolon(): void
    {
        $this->assertTrue(DataSource::validateQuery('select id from products;'));
        $this->assertTrue(DataSource::validateQuery("select id from products where name like '%' || :kw || '%' and created_at::date = {day} [[ and id = :id ]]"));
    }
}

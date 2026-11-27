<?php

namespace Tests\Feature;

use App\Console\Commands\ClickHouseSchema;
use Tests\TestCase;

/** The app creates its own ClickHouse tables, so a stack needs no file mounted into ClickHouse. */
class ClickHouseSchemaTest extends TestCase
{
    public function test_the_schema_splits_into_create_table_statements_for_the_configured_database(): void
    {
        $sql = file_get_contents(__DIR__.'/../clickhouse-schema.sql');
        $statements = ClickHouseSchema::statements($sql, 'perf_x');

        $this->assertNotEmpty($statements);
        foreach ($statements as $statement) {
            $this->assertStringStartsWith('CREATE TABLE IF NOT EXISTS `perf_x`.', $statement);
            $this->assertStringNotContainsString('--', $statement);
        }
        $this->assertSame(substr_count($sql, 'CREATE TABLE IF NOT EXISTS'), count($statements));
    }

    public function test_running_it_twice_is_harmless(): void
    {
        $this->artisan('perf:schema')->assertSuccessful();
        $this->artisan('perf:schema')->assertSuccessful();
    }
}

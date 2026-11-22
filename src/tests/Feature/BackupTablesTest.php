<?php

namespace Tests\Feature;

use App\Support\Backup;
use PHPUnit\Framework\TestCase;

/** A new ClickHouse table must be backed up, or be skipped on purpose. */
class BackupTablesTest extends TestCase
{
    public function test_every_clickhouse_table_is_backed_up_or_skipped_on_purpose(): void
    {
        // In the test container the schema is copied next to the tests; on a checkout it's in docker/.
        $file = file_exists(__DIR__.'/../clickhouse-schema.sql') ? __DIR__.'/../clickhouse-schema.sql' : __DIR__.'/../../../docker/clickhouse/init.sql';
        $sql = (string) file_get_contents($file);
        preg_match_all('/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?(?:\w+\.)?(\w+)/i', $sql, $m);
        $tables = $m[1];
        $this->assertNotEmpty($tables);

        $missing = array_diff($tables, Backup::TABLES, Backup::SKIPPED_TABLES);
        $this->assertSame([], array_values($missing), 'Add these tables to Backup::TABLES (or SKIPPED_TABLES with a reason): '.implode(', ', $missing));

        $gone = array_diff(array_merge(Backup::TABLES, Backup::SKIPPED_TABLES), $tables);
        $this->assertSame([], array_values($gone), 'Backup lists tables that are not in init.sql: '.implode(', ', $gone));
    }
}

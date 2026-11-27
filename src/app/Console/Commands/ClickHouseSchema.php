<?php

namespace App\Console\Commands;

use App\Support\ClickHouse;
use Illuminate\Console\Command;
use Throwable;

/**
 * Creates PerfWatch's ClickHouse tables when they're missing. Every statement
 * is CREATE ... IF NOT EXISTS, so it's safe on every start; the web container
 * runs it before the migrations, which add later columns to existing tables.
 *
 * The schema used to reach ClickHouse through a file mounted into its init
 * folder, which platforms such as Portainer can't mount, so the app image
 * carries it instead.
 */
class ClickHouseSchema extends Command
{
    protected $signature = 'perf:schema';

    protected $description = 'Create the ClickHouse tables if they are missing';

    public function handle(): int
    {
        $file = base_path('database/clickhouse/schema.sql');
        if (! is_file($file)) {
            $this->error("No ClickHouse schema at $file.");

            return self::FAILURE;
        }
        $database = config('perf.clickhouse.database');
        $clickhouse = ClickHouse::make();
        try {
            foreach (self::statements((string) file_get_contents($file), $database) as $statement) {
                $clickhouse->statement($statement);
            }
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * The file's statements, aimed at $database. The ClickHouse image creates the
     * database itself (CLICKHOUSE_DB), so CREATE DATABASE is left out.
     *
     * @return list<string>
     */
    public static function statements(string $sql, string $database): array
    {
        $sql = preg_replace('/--.*$/m', '', $sql);
        $statements = [];
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            if (stripos($statement, 'CREATE DATABASE') === 0) {
                continue;
            }
            $statements[] = preg_replace('/\bperf\./', "`$database`.", $statement);
        }

        return $statements;
    }
}

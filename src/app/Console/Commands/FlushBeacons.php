<?php

namespace App\Console\Commands;

use App\Support\ClickHouse;
use App\Support\Ingest;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Redis;
use Throwable;

class FlushBeacons extends Command
{
    protected $signature = 'perf:flush';

    protected $description = 'Move buffered page-view beacons from Redis into ClickHouse';

    public function handle(): int
    {
        $queue = config('perf.beacon_queue');
        $batch = config('perf.flush_batch');
        $ch = ClickHouse::make();
        $total = 0;

        // Drain in batches; stop once the list is empty or after ~20 batches.
        for ($i = 0; $i < 20; $i++) {
            $items = Redis::lrange($queue, 0, $batch - 1);
            if (! $items) {
                break;
            }

            $rows = array_values(array_filter(array_map(fn ($j) => json_decode($j, true), $items)));
            // Each page view carries its errors along; they have a table of their own.
            $errors = [];
            foreach ($rows as &$row) {
                array_push($errors, ...($row['_errors'] ?? []));
                unset($row['_errors']);
            }
            unset($row);

            try {
                // Errors first: if the page views then fail, both are retried and the errors replace themselves.
                $ch->insert('errors', $errors);
                $ch->insert('pageviews', $rows);
            } catch (Throwable $e) {
                // Leave the items in Redis and try again on the next run.
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            Redis::ltrim($queue, count($items), -1);
            $total += count($items);

            if (count($items) < $batch) {
                break;
            }
        }

        if ($total > 0) {
            $this->info("Flushed $total page views");
        }
        // The app warns when this goes stale, so it's set even when there was nothing to move.
        Ingest::markFlushed();

        return self::SUCCESS;
    }
}

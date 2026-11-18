<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * The filter bar: date range plus any number of dimension filters, read from
 * and written back to the query string so every view can be shared as a link.
 */
class Filters
{
    /** Query-string value => [hours, label]. */
    public const RANGES = [
        '1h' => [1, 'Last hour'],
        '2h' => [2, 'Last 2 hours'],
        '6h' => [6, 'Last 6 hours'],
        '12h' => [12, 'Last 12 hours'],
        '24h' => [24, 'Last 24 hours'],
        '7d' => [168, 'Last 7 days'],
        '28d' => [672, 'Last 28 days'],
        '90d' => [2160, 'Last 90 days'],
    ];

    public const DEFAULT_RANGE = '7d';

    /** Query-string key => [ClickHouse column, label]. Columns are a fixed whitelist. */
    public const DIMENSIONS = [
        'device' => ['device', 'Device'],
        'type' => ['template', 'Page type'],
        'browser' => ['browser', 'Browser'],
        'country' => ['country', 'Country'],
        'conn' => ['connection', 'Connection'],
        'nav' => ['nav_type', 'Navigation'],
        'release' => ['release', 'Release'],
        'cache' => ['cacheable', 'Full-page cache'],
        'path' => ['path', 'Page'],
    ];

    public string $range = self::DEFAULT_RANGE;

    public int $hours = 168;

    /** @var array<string,string> active filters, query key => value */
    public array $active = [];

    public static function fromRequest(Request $request): self
    {
        $f = new self;
        $range = (string) $request->query('range', '');
        // Links from before ranges went below a day used ?days=1|7|28|90.
        if ($range === '' && $request->query('days') !== null) {
            $range = ((int) $request->query('days')) === 1 ? '24h' : ((int) $request->query('days')).'d';
        }
        $f->range = array_key_exists($range, self::RANGES) ? $range : self::DEFAULT_RANGE;
        $f->hours = self::RANGES[$f->range][0];

        foreach (array_keys(self::DIMENSIONS) as $key) {
            $value = $request->query($key);
            if (is_string($value) && $value !== '') {
                $f->active[$key] = mb_substr($value, 0, 500);
            }
        }

        return $f;
    }

    /** WHERE clause for the current period. */
    public function where(): string
    {
        return 'site_id = {site:UInt32} AND started_at >= now() - INTERVAL {hours:UInt32} HOUR'.$this->dimensionSql();
    }

    /** WHERE clause for the period of equal length just before the current one. */
    public function previousWhere(): string
    {
        return 'site_id = {site:UInt32}'
            .' AND started_at >= now() - INTERVAL {hours2:UInt32} HOUR'
            .' AND started_at < now() - INTERVAL {hours:UInt32} HOUR'
            .$this->dimensionSql();
    }

    private function dimensionSql(): string
    {
        $sql = '';
        foreach ($this->active as $key => $value) {
            $column = self::DIMENSIONS[$key][0];
            $sql .= " AND $column = {f_$key:String}";
        }

        return $sql;
    }

    public function params(int $siteId): array
    {
        $params = ['site' => $siteId, 'hours' => $this->hours, 'hours2' => $this->hours * 2];
        foreach ($this->active as $key => $value) {
            $params["f_$key"] = $value;
        }

        return $params;
    }

    /** Query string for links: the current filters with some changed; null removes one. */
    public function query(array $changes = []): array
    {
        $q = ['range' => $this->range] + $this->active;
        foreach ($changes as $k => $v) {
            if ($v === null || $v === '') {
                unset($q[$k]);
            } else {
                $q[$k] = $v;
            }
        }
        if (($q['range'] ?? self::DEFAULT_RANGE) === self::DEFAULT_RANGE) {
            unset($q['range']);
        }

        return $q;
    }

    /** A link to a dashboard route that keeps the current filters (with optional changes). */
    public function url(string $route, array $params, array $changes = []): string
    {
        $qs = http_build_query($this->query($changes));

        return route($route, $params).($qs !== '' ? "?$qs" : '');
    }

    /** "Last 6 hours" etc. */
    public function rangeLabel(): string
    {
        return self::RANGES[$this->range][1];
    }

    /** Chart bucket size in minutes: about 12-30 points for short ranges, hourly for a day, daily beyond. */
    public function bucketMinutes(): int
    {
        return match (true) {
            $this->hours <= 2 => 5,
            $this->hours <= 6 => 15,
            $this->hours <= 12 => 30,
            $this->hours <= 24 => 60,
            default => 1440,
        };
    }

    /** ClickHouse expression for the trend bucket. */
    public function bucketSql(string $column = 'started_at'): string
    {
        $m = $this->bucketMinutes();

        return $m >= 1440 ? "toDate($column)" : "toStartOfInterval($column, INTERVAL $m MINUTE)";
    }

    /** The bucket label a timestamp falls in, matching bucketSql(), for placing deploy markers. */
    public function bucketLabel(\DateTimeInterface $t): string
    {
        $m = $this->bucketMinutes();
        if ($m >= 1440) {
            return $t->format('Y-m-d');
        }
        $ts = intdiv($t->getTimestamp(), $m * 60) * $m * 60;

        return gmdate('Y-m-d H:i', $ts);
    }

    /** Every bucket label from the start of the range to now, oldest first. */
    public function bucketLabels(): array
    {
        $step = $this->bucketMinutes() * 60;
        $now = time();
        $labels = [];
        for ($t = $now - $this->hours * 3600; $t <= $now; $t += $step) {
            $labels[] = $this->bucketLabel((new \DateTimeImmutable)->setTimestamp($t));
        }
        $last = $this->bucketLabel((new \DateTimeImmutable)->setTimestamp($now));
        if (end($labels) !== $last) {
            $labels[] = $last;
        }

        return array_values(array_unique($labels));
    }

    public function label(string $key): string
    {
        return self::DIMENSIONS[$key][1] ?? $key;
    }

    /** Query-string key for a ClickHouse column, for "click a row to filter". */
    public static function keyFor(string $column): ?string
    {
        foreach (self::DIMENSIONS as $key => [$col]) {
            if ($col === $column) {
                return $key;
            }
        }

        return null;
    }
}

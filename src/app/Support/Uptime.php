<?php

namespace App\Support;

use App\Models\Site;
use App\Models\User;
use GuzzleHttp\TransferStats;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Uptime checks: PerfWatch requests one page on each site that turned them
 * on, records the answer in ClickHouse (uptime_checks), and alerts after two
 * failures in a row, then again when the site is back.
 */
class Uptime
{
    /** Minutes between checks. */
    public const INTERVALS = [1, 5, 15];

    public const TIMEOUT = 15;

    /** Failed checks in a row before the site counts as down. One blip isn't an outage. */
    public const FAILS_TO_ALERT = 2;

    public const WINDOWS = ['24h' => [1, 900, 'Last 24 hours'], '7d' => [7, 3600, 'Last 7 days'], '30d' => [30, 21600, 'Last 30 days']];

    /** The page to check: always on the site's own address. */
    public static function url(Site $site): string
    {
        return rtrim($site->origin, '/').'/'.ltrim((string) ($site->uptime_path ?: '/'), '/');
    }

    /** Whether a site is due a check at $now (a few seconds early is fine: the scheduler drifts). */
    public static function due(Site $site, Carbon $now): bool
    {
        if (! $site->uptime_enabled) {
            return false;
        }
        $last = $site->uptime_checked_at;

        return ! $last || $last->lte($now->copy()->subMinutes(max(1, (int) $site->uptime_interval))->addSeconds(10));
    }

    /**
     * Check these sites in parallel.
     *
     * @return array<int, array{ok: bool, status: int, ms: ?int, error: string}> keyed by site id
     */
    public static function check(Collection $sites): array
    {
        $times = [];
        // Plain closures, not fn: an arrow function copies $times, so the timings would land in a throwaway copy.
        $responses = Http::pool(function (Pool $pool) use ($sites, &$times) {
            return $sites->map(function (Site $site) use ($pool, &$times) {
                return $pool->as((string) $site->id)
                    ->timeout(self::TIMEOUT)->connectTimeout(10)
                    ->withUserAgent('PerfWatch-Uptime/1.0 (+'.rtrim((string) config('app.url'), '/').')')
                    ->withOptions([
                        'allow_redirects' => ['max' => 5],
                        // Every hop of a redirect counts towards the time.
                        'on_stats' => function (TransferStats $s) use (&$times, $site) {
                            $times[$site->id] = ($times[$site->id] ?? 0) + (float) $s->getTransferTime();
                        },
                    ])
                    ->get(self::url($site));
            })->all();
        });

        $out = [];
        foreach ($sites as $site) {
            $r = $responses[(string) $site->id] ?? null;
            $ms = isset($times[$site->id]) ? (int) round($times[$site->id] * 1000) : null;
            $out[$site->id] = self::result($r, $ms);
        }

        return $out;
    }

    public static function result(mixed $r, ?int $ms): array
    {
        if ($r instanceof Response) {
            $status = $r->status();
            $ok = $status < 400;

            return ['ok' => $ok, 'status' => $status, 'ms' => $ms, 'error' => $ok ? '' : "HTTP $status".($r->reason() ? ' '.$r->reason() : '')];
        }
        $msg = $r instanceof Throwable ? $r->getMessage() : 'No answer';
        // "cURL error 28: Operation timed out after 15001 milliseconds…" → something a person can read.
        $error = match (true) {
            str_contains($msg, 'cURL error 28') => 'Timed out after '.self::TIMEOUT.' seconds',
            str_contains($msg, 'cURL error 6') => 'The address could not be found (DNS)',
            str_contains($msg, 'cURL error 7') => 'Could not connect',
            str_contains($msg, 'cURL error 35'), str_contains($msg, 'cURL error 60') => 'HTTPS certificate or connection problem',
            str_contains($msg, 'cURL error 47') => 'Too many redirects',
            default => mb_substr(preg_replace('/\s*\(see https?:\/\/\S+\)/', '', $msg), 0, 200),
        };

        return ['ok' => false, 'status' => 0, 'ms' => null, 'error' => $error];
    }

    /**
     * Save a check on the site and work out whether it went down or came back.
     * Returns "down", "up" or null, and the time it went down for "up".
     */
    public static function apply(Site $site, array $result, Carbon $now): array
    {
        $event = null;
        $since = $site->uptime_changed_at;
        if ($result['ok']) {
            if ($site->uptime_state === 'down') {
                $event = 'up';
            }
            if ($site->uptime_state !== 'up') {
                $site->uptime_state = 'up';
                $site->uptime_changed_at = $now;
            }
            $site->uptime_fails = 0;
            $site->uptime_error = null;
        } else {
            $site->uptime_fails = (int) $site->uptime_fails + 1;
            $site->uptime_error = mb_substr($result['error'], 0, 300);
            if ($site->uptime_fails >= self::FAILS_TO_ALERT && $site->uptime_state !== 'down') {
                $event = 'down';
                $site->uptime_state = 'down';
                $site->uptime_changed_at = $now;
            }
        }
        $site->uptime_checked_at = $now;
        $site->save();

        return [$event, $since];
    }

    /** Email the people with alerts on who can see the site, and post to the webhook. Returns what happened. */
    public static function notify(Site $site, string $event, ?Carbon $since, Carbon $now): array
    {
        $url = self::url($site);
        $page = route('site.uptime', $site);
        if ($event === 'down') {
            $subject = "{$site->name} is down";
            $text = "$url failed ".self::FAILS_TO_ALERT." checks in a row: {$site->uptime_error}.\nChecked from ".Brand::name()." at {$now->format('H:i')} UTC. You'll get another message when it's back.\n\n$page";
        } else {
            $length = $since ? Fmt::duration($since->diffInSeconds($now)) : null;
            $subject = "{$site->name} is back up";
            $text = "$url is answering again".($length ? " after about $length" : '').".\n\n$page";
        }

        return [$subject, self::tell($site, $subject, $text)];
    }

    /** Email the people with alerts on who can see the site, and post to the chat webhook. Returns what was done. */
    public static function tell(Site $site, string $subject, string $text): array
    {
        $done = [];
        $to = User::where('alerts', true)->get()
            ->filter(fn (User $u) => $u->canSee($site) && ($u->alert_sites === null || in_array($site->id, $u->alert_sites, true)))
            ->pluck('email')->all();
        if ($to && SystemStatus::mailReady()) {
            try {
                Mail::raw($text, fn ($m) => $m->to($to)->subject($subject));
                $done[] = 'emailed '.count($to);
            } catch (Throwable $e) {
                $done[] = 'email failed: '.$e->getMessage();
            }
        }

        return array_merge($done, AlertWebhook::notify($site, $subject, $text));
    }

    /** Availability, response times and outages for the Uptime page. */
    public static function report(Site $site, string $window, ?ClickHouse $ch = null): array
    {
        $ch ??= ClickHouse::make();
        [$days, $bucket] = self::WINDOWS[$window] ?? self::WINDOWS['7d'];
        $p = ['site' => $site->id];

        $avail = $ch->select("
            SELECT countIf(checked_at >= now() - INTERVAL 1 DAY) AS n1, countIf(ok AND checked_at >= now() - INTERVAL 1 DAY) AS ok1,
                   countIf(checked_at >= now() - INTERVAL 7 DAY) AS n7, countIf(ok AND checked_at >= now() - INTERVAL 7 DAY) AS ok7,
                   count() AS n30, countIf(ok) AS ok30,
                   quantileIf(0.5)(ms, ok AND checked_at >= now() - INTERVAL 1 DAY) AS median1
            FROM uptime_checks WHERE site_id = {site:UInt32} AND checked_at >= now() - INTERVAL 30 DAY", $p)[0] ?? [];
        $pct = fn ($ok, $n) => (int) $n ? round(100 * (int) $ok / (int) $n, 3) : null;

        $series = $ch->select("
            SELECT toStartOfInterval(checked_at, INTERVAL {bucket:UInt32} SECOND) AS t, count() AS checks, countIf(NOT ok) AS failed,
                   round(avgIf(ms, ok)) AS avg_ms, round(quantileIf(0.95)(ms, ok)) AS p95_ms
            FROM uptime_checks WHERE site_id = {site:UInt32} AND checked_at >= now() - INTERVAL {days:UInt32} DAY
            GROUP BY t ORDER BY t", $p + ['bucket' => $bucket, 'days' => $days]);

        return [
            'availability' => ['24h' => $pct($avail['ok1'] ?? 0, $avail['n1'] ?? 0), '7d' => $pct($avail['ok7'] ?? 0, $avail['n7'] ?? 0),
                '30d' => $pct($avail['ok30'] ?? 0, $avail['n30'] ?? 0)],
            'median' => isset($avail['median1']) && is_numeric($avail['median1']) && (int) ($avail['ok1'] ?? 0) ? (int) round($avail['median1']) : null,
            'series' => array_map(fn ($r) => ['t' => $r['t'], 'checks' => (int) $r['checks'], 'failed' => (int) $r['failed'],
                'avg' => is_numeric($r['avg_ms']) ? (int) $r['avg_ms'] : null, 'p95' => is_numeric($r['p95_ms']) ? (int) $r['p95_ms'] : null], $series),
            'outages' => self::outages($site, $ch),
            // So the status strip can lay out the whole window, with gaps where nothing was checked.
            'bucket' => $bucket, 'days' => $days,
        ];
    }

    /**
     * Availability between two times, for the client report and assistants:
     * null when there were no checks at all.
     */
    public static function period(Site $site, int $from, int $to, ?ClickHouse $ch = null): ?array
    {
        $ch ??= ClickHouse::make();
        $row = $ch->select('SELECT count() AS n, countIf(ok) AS ok, quantileIf(0.5)(ms, ok) AS median FROM uptime_checks
            WHERE site_id = {site:UInt32} AND checked_at >= {from:DateTime} AND checked_at < {to:DateTime}',
            ['site' => $site->id, 'from' => gmdate('Y-m-d H:i:s', $from), 'to' => gmdate('Y-m-d H:i:s', $to)])[0] ?? [];
        if (! (int) ($row['n'] ?? 0)) {
            return null;
        }
        $outages = self::outages($site, $ch, $from, $to);

        return [
            'availability' => round(100 * (int) $row['ok'] / (int) $row['n'], 3),
            'checks' => (int) $row['n'],
            'median_ms' => is_numeric($row['median'] ?? null) && (int) $row['ok'] ? (int) round($row['median']) : null,
            'outages' => count($outages),
            'down_seconds' => array_sum(array_column($outages, 'seconds')),
            'longest' => $outages ? max(array_column($outages, 'seconds')) : 0,
        ];
    }

    /** "99.98%": two decimals near 100, one below 99. */
    public static function pct(float $p): string
    {
        return $p >= 100 ? '100%' : ($p >= 99 ? number_format($p, 2) : number_format($p, 1)).'%';
    }

    /**
     * Runs of failed checks in the last 30 days long enough to alert, newest
     * first: when they started, when the next good check came, and the error.
     */
    public static function outages(Site $site, ClickHouse $ch, ?int $from = null, ?int $to = null): array
    {
        $to ??= time() + 60;
        $from ??= time() - 30 * 86400;
        $runs = $ch->select('
            SELECT run, min(checked_at) AS start, count() AS n, any(ok) AS ok, argMax(error, checked_at) AS error
            FROM (
                SELECT checked_at, ok, error, sum(changed) OVER (ORDER BY checked_at ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) AS run
                FROM (
                    SELECT checked_at, ok, error,
                           if(ok != lagInFrame(ok, 1, ok) OVER (ORDER BY checked_at ROWS BETWEEN 1 PRECEDING AND CURRENT ROW), 1, 0) AS changed
                    FROM uptime_checks WHERE site_id = {site:UInt32} AND checked_at >= {from:DateTime} AND checked_at < {to:DateTime}
                )
            )
            GROUP BY run ORDER BY run', ['site' => $site->id, 'from' => gmdate('Y-m-d H:i:s', $from), 'to' => gmdate('Y-m-d H:i:s', $to)]);

        $out = [];
        foreach ($runs as $i => $r) {
            if ((int) $r['ok'] || (int) $r['n'] < self::FAILS_TO_ALERT) {
                continue;
            }
            $end = $runs[$i + 1]['start'] ?? null;
            $seconds = Carbon::parse($r['start'], 'UTC')->diffInSeconds($end ? Carbon::parse($end, 'UTC') : Carbon::createFromTimestampUTC(min($to, time())));
            $out[] = ['start' => $r['start'], 'end' => $end, 'seconds' => (int) $seconds, 'checks' => (int) $r['n'], 'error' => (string) $r['error']];
        }

        return array_reverse($out);
    }
}

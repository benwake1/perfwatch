<?php

namespace App\Mcp\Tools;

use App\Support\Certificate;
use App\Support\ClickHouse;
use App\Support\Fmt;
use App\Support\Uptime;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('uptime')]
#[Description('Whether a site is answering PerfWatch\'s uptime checks: up or down now and since when, availability over 24 hours, 7 and 30 days, the median response time (PerfWatch\'s own request, not what visitors wait for), the HTTPS certificate\'s expiry, and the last 10 outages (two or more failed checks in a row) with their length and error.')]
#[IsReadOnly]
#[IsIdempotent]
class UptimeStatus extends PerfWatchTool
{
    public function schema(JsonSchema $schema): array
    {
        return $this->siteSchema($schema);
    }

    public function handle(Request $request): ResponseFactory
    {
        $this->user($request);
        $site = $this->site($request);
        $cert = $site->cert_expires_at ? ['expires' => $site->cert_expires_at->utc()->toIso8601String(),
            'days_left' => Certificate::daysLeft($site->cert_expires_at, now()), 'issuer' => $site->cert_issuer] : null;
        $base = ['site' => ['id' => $site->id, 'name' => $site->name], 'enabled' => (bool) $site->uptime_enabled, 'url' => Uptime::url($site),
            'certificate' => $cert, 'dashboard_url' => route('site.uptime', $site)];

        if (! $site->uptime_enabled && ! $site->uptime_checked_at) {
            return $this->answer("Uptime checks are off for {$site->name}. An admin can turn them on in Site settings.", $base);
        }
        $report = Uptime::report($site, '24h', ClickHouse::make());
        $outages = array_map(fn ($o) => ['start' => $o['start'].'Z', 'end' => $o['end'] ? $o['end'].'Z' : null,
            'length' => Fmt::duration($o['seconds']), 'seconds' => $o['seconds'], 'failed_checks' => $o['checks'], 'error' => self::clip($o['error'])],
            array_slice($report['outages'], 0, self::ROWS));

        $data = $base + [
            'state' => $site->uptime_state ?? 'not_checked_yet',
            'since' => $site->uptime_changed_at?->utc()->toIso8601String(),
            'last_check' => $site->uptime_checked_at?->utc()->toIso8601String(),
            'last_error' => $site->uptime_state === 'down' ? self::clip($site->uptime_error) : null,
            'interval_minutes' => (int) $site->uptime_interval,
            'availability_pct' => $report['availability'],
            'median_response_ms_24h' => $report['median'],
            'outages_30d' => $outages,
        ];

        $a = $report['availability'];
        $fmt = fn ($p) => $p === null ? 'no checks' : Uptime::pct($p);
        $text = "{$site->name} is ".($site->uptime_state ?? 'not checked yet')
            .($data['since'] ? ' since '.substr($data['since'], 0, 16).' UTC' : '').'. Available: '
            .$fmt($a['24h']).' (24h), '.$fmt($a['7d']).' (7d), '.$fmt($a['30d']).' (30d). '
            .count($report['outages']).' outages in 30 days.'
            .($cert ? " Certificate expires in {$cert['days_left']} days." : '');

        return $this->answer($text, $data);
    }
}

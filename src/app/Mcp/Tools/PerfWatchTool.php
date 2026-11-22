<?php

namespace App\Mcp\Tools;

use App\Models\Site;
use App\Models\User;
use App\Support\ClickHouse;
use App\Support\Filters;
use App\Support\Fmt;
use App\Support\Metrics;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

/**
 * Shared plumbing for PerfWatch's MCP tools: picking the site and filters,
 * rounding, units in field names, dashboard links, and clipping strings that
 * come from visitors' pages (element HTML, error text, script URLs, paths),
 * which are untrusted data, never instructions.
 */
abstract class PerfWatchTool extends Tool
{
    /** Rows per list, so answers stay small. */
    protected const ROWS = 10;

    /** Longest untrusted string returned. */
    protected const CLIP = 200;

    /** The navigation types the beacon reports. */
    public const NAV_TYPES = ['navigate', 'reload', 'back-forward', 'back-forward-cache', 'prerender', 'restore', 'soft-navigation'];

    /** Tool argument => dashboard query key. */
    protected const FILTERS = [
        'device' => 'device', 'page_type' => 'type', 'browser' => 'browser', 'country' => 'country',
        'connection' => 'conn', 'navigation' => 'nav', 'release' => 'release', 'page' => 'path',
    ];

    // ----- Input ---------------------------------------------------------

    protected function siteSchema(JsonSchema $schema): array
    {
        return ['site' => $schema->integer()->description('Site id, from list-sites.')->required()];
    }

    /** The date range and the dashboard's filter bar. */
    protected function filterSchema(JsonSchema $schema): array
    {
        return [
            'range' => $schema->string()->enum(array_keys(Filters::RANGES))->description('Period, default 7d. At most 90 days.'),
            'device' => $schema->string()->enum(['mobile', 'desktop', 'tablet'])->description('Only this device class.'),
            'page_type' => $schema->string()->description('Only this page type (template), as named in metric-breakdown by page_type.'),
            'browser' => $schema->string()->description('Only this browser, e.g. Chrome.'),
            'country' => $schema->string()->description('Only this country, two-letter code, e.g. GB.'),
            'connection' => $schema->string()->description('Only this effective connection type, e.g. 4g.'),
            'navigation' => $schema->string()->enum(self::NAV_TYPES)->description('Only this navigation type: navigate (normal page load), reload, back-forward, back-forward-cache (restored instantly from the browser cache), prerender, restore (a restored tab) or soft-navigation (a single-page-app route change, only on sites that track them).'),
            'release' => $schema->string()->description('Only page views from this release.'),
            'page' => $schema->string()->description('Only this URL path, e.g. /products/blue-shoe.'),
        ];
    }

    protected function user(Request $request): User
    {
        $user = $request->user();
        if (! $user instanceof User) {
            throw new \Illuminate\Auth\AuthenticationException('Not signed in.');
        }

        return $user;
    }

    protected function site(Request $request): Site
    {
        $id = $request->get('site');
        // Someone limited to some sites gets the same answer for the others as for a missing id.
        $site = is_numeric($id) ? Site::visibleTo($this->user($request))->find((int) $id) : null;
        if (! $site) {
            throw ValidationException::withMessages(['site' => 'No site with that id. Call list-sites for the ids.']);
        }

        return $site;
    }

    protected function filters(Request $request): Filters
    {
        $query = [];
        $range = $request->get('range');
        if (is_string($range) && array_key_exists($range, Filters::RANGES)) {
            $query['range'] = $range;
        }
        foreach (self::FILTERS as $arg => $key) {
            $v = $request->get($arg);
            if (is_string($v) && $v !== '') {
                $query[$key] = $v;
            }
        }

        // The same parsing as the dashboard's query string, so the numbers match its links.
        return Filters::fromRequest(HttpRequest::create('/', 'GET', $query));
    }

    protected function metrics(Site $site, Filters $f): Metrics
    {
        return new Metrics(ClickHouse::make(), $site, $f);
    }

    /** The filters in effect, for the answer. */
    protected function scope(Filters $f): array
    {
        $flip = array_flip(self::FILTERS);
        $active = [];
        foreach ($f->active as $key => $v) {
            $active[$flip[$key] ?? $key] = self::clip($v);
        }

        return ['period' => $f->rangeLabel(), 'range' => $f->range] + ($active ? ['filters' => $active] : []);
    }

    // ----- Output --------------------------------------------------------

    /** A short text summary for the model, plus the full data as structured content. */
    protected function answer(string $text, array $data): ResponseFactory
    {
        return Response::make(Response::text($text))->withStructuredContent($data);
    }

    /** Untrusted text from a visitor's page, shortened and with control characters removed. */
    protected static function clip(mixed $s, int $max = self::CLIP): ?string
    {
        if ($s === null) {
            return null;
        }
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $s) ?? '';

        return mb_strlen($s) > $max ? mb_substr($s, 0, $max - 1).'…' : $s;
    }

    /** Field name with its unit: lcp_p75_ms, cls_p75. */
    protected static function key(string $metric, string $suffix = 'p75'): string
    {
        return $metric === 'cls' ? "{$metric}_{$suffix}" : "{$metric}_{$suffix}_ms";
    }

    /** A metric value rounded for its unit: whole ms, CLS to 3 places. */
    protected static function num(string $metric, mixed $v): int|float|null
    {
        if ($v === null || $v === '' || (is_float($v) && is_nan($v))) {
            return null;
        }

        return $metric === 'cls' ? round((float) $v, 3) : (int) round((float) $v);
    }

    protected static function int(mixed $v): ?int
    {
        return $v === null || $v === '' ? null : (int) round((float) $v);
    }

    protected static function pct(mixed $part, mixed $whole): ?float
    {
        return (float) $whole > 0 ? round(100 * (float) $part / (float) $whole, 1) : null;
    }

    /**
     * One metric from a row with p75 and rating counts ({m}, {m}_n, {m}_good,
     * {m}_poor): p75 with its unit, rating, good/poor share and sample count.
     */
    protected static function metric(string $m, array $row, ?array $before = null): array
    {
        $n = (int) ($row[$m.'_n'] ?? 0);
        $p75 = $n ? self::num($m, $row[$m] ?? null) : null;
        $out = [self::key($m) => $p75, 'rating' => $p75 === null ? 'no_data' : self::rating($m, $p75), 'samples' => $n];
        if (array_key_exists($m.'_good', $row)) {
            $out['good_pct'] = self::pct($row[$m.'_good'] ?? 0, $n);
            $out['poor_pct'] = self::pct($row[$m.'_poor'] ?? 0, $n);
        }
        if ($before !== null) {
            $d = Fmt::delta($row, $before, $m);
            $out['change_pct'] = $d === null ? null : round($d, 1);
            $out[self::key($m, 'previous_p75')] = (int) ($before[$m.'_n'] ?? 0) ? self::num($m, $before[$m] ?? null) : null;
        }

        return $out;
    }

    /** good | needs_improvement | poor | no_data */
    protected static function rating(string $m, mixed $v): string
    {
        return match (Fmt::rating($m, $v)) {
            'good' => 'good', 'ni' => 'needs_improvement', 'poor' => 'poor', default => 'no_data',
        };
    }

    /** Passed, failed or not enough data, the way the overview decides it: LCP, INP and CLS all good at p75. */
    protected static function assessment(array $summary): string
    {
        $ratings = [];
        foreach (Metrics::CORE as $m) {
            $ratings[] = (int) ($summary[$m.'_n'] ?? 0) ? Fmt::rating($m, $summary[$m] ?? null) : 'none';
        }
        if (in_array('none', $ratings, true)) {
            return 'not_enough_data';
        }

        return count(array_filter($ratings, fn ($r) => $r === 'good')) === count($ratings) ? 'passed' : 'failed';
    }

    /** An absolute dashboard link keeping the filters. */
    protected static function link(Filters $f, string $route, array $params, array $changes = []): string
    {
        return $f->url($route, $params, $changes);
    }

    protected static function bytesKb(mixed $b): ?int
    {
        return $b === null || $b === '' ? null : (int) round((float) $b / 1024);
    }
}

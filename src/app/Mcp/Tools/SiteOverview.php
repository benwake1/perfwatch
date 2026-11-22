<?php

namespace App\Mcp\Tools;

use App\Models\Notice;
use App\Support\Fmt;
use App\Support\Metrics;
use App\Support\SiteData;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('site-overview')]
#[Description('A site\'s real-visitor summary for a period: p75, rating and change against the period before for LCP, INP, CLS, FCP and TTFB; the Core Web Vitals assessment; performance targets; "what needs attention" insights; and open notices (pages that got slower or heavier). Accepts the dashboard filters.')]
#[IsReadOnly]
#[IsIdempotent]
class SiteOverview extends PerfWatchTool
{
    public function schema(JsonSchema $schema): array
    {
        return $this->siteSchema($schema) + $this->filterSchema($schema);
    }

    public function handle(Request $request): ResponseFactory
    {
        $this->user($request);
        $site = $this->site($request);
        $f = $this->filters($request);
        $data = SiteData::overview($site, $f, $this->metrics($site, $f));
        $s = $data['summary'];

        $metrics = [];
        foreach (Metrics::METRICS as $m) {
            $metrics[$m] = self::metric($m, $s, $data['previous']);
        }
        $out = [
            'site' => ['id' => $site->id, 'name' => $site->name, 'origin' => $site->origin],
            ...$this->scope($f),
            'views' => (int) ($s['views'] ?? 0),
            'estimated_views' => self::int($s['est_views'] ?? null),
            'pages' => (int) ($s['pages'] ?? 0),
            'cwv_assessment' => self::assessment($s),
            'metrics' => $metrics,
            'targets' => array_map(fn ($t) => [
                'page_type' => self::clip($t['type'] === '*' ? 'whole site' : $t['type']), 'metric' => $t['metric'],
                self::key($t['metric'], 'target') => self::num($t['metric'], $t['value']), self::key($t['metric']) => self::num($t['metric'], $t['p75']),
                'met' => $t['met'],
            ], array_slice($data['targets'], 0, self::ROWS)),
            'insights' => array_map(fn ($i) => ['level' => $i['level'] === 'ni' ? 'needs_improvement' : $i['level'],
                'title' => self::clip($i['title']), 'detail' => self::clip($i['detail']), 'metric' => $i['metric'] ?? null],
                array_slice($data['insights'], 0, self::ROWS)),
            'open_notices' => $data['notices']->take(self::ROWS)->map(fn (Notice $n) => [
                'kind' => $n->kind, 'level' => $n->level === 'ni' ? 'needs_improvement' : $n->level,
                'title' => self::clip($n->title), 'detail' => self::clip($n->detail), 'since' => $n->first_seen_at->utc()->toIso8601String(),
                'url' => $n->href ? url($n->href) : null,
            ])->values()->all(),
            'dashboard_url' => self::link($f, 'site', [$site]),
        ];

        $parts = [];
        foreach (Metrics::CORE as $m) {
            $x = $metrics[$m];
            $parts[] = Fmt::LABELS[$m].' '.Fmt::value($m, $x[self::key($m)]).' ('.str_replace('_', ' ', $x['rating']).')'
                .($x['change_pct'] !== null ? sprintf(', %+.0f%%', $x['change_pct']) : '');
        }
        $text = "{$site->name}, {$out['period']}: Core Web Vitals ".str_replace('_', ' ', $out['cwv_assessment']).'. '
            .implode('; ', $parts).'. '.number_format($out['views']).' page views. '
            .count($out['insights']).' insights, '.count($out['open_notices']).' open notices.';

        return $this->answer($text, $out);
    }
}

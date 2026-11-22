<?php

namespace App\Mcp\Tools;

use App\Support\Crux;
use App\Support\Metrics;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('crux')]
#[Description('Google\'s Chrome UX Report (CrUX) for the site: what Chrome users saw over the last 28 days, the data Google uses in search. p75 and good share for LCP, INP, CLS, FCP and TTFB for the origin, the lab-tested pages and any competitors, on mobile and desktop.')]
#[IsReadOnly]
#[IsIdempotent]
class CruxData extends PerfWatchTool
{
    public function schema(JsonSchema $schema): array
    {
        return $this->siteSchema($schema) + [
            'device' => $schema->string()->enum(['mobile', 'desktop'])->description('Only this device.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $this->user($request);
        $site = $this->site($request);
        $device = in_array($request->get('device'), ['mobile', 'desktop'], true) ? $request->get('device') : null;
        $f = $this->filters(new Request([]));
        $rows = array_values(array_filter($this->metrics($site, $f)->cruxLatest(), fn ($r) => $device === null || strtolower($r['device']) === $device));

        $out = [];
        foreach (array_slice($rows, 0, self::ROWS) as $r) {
            $row = ['target' => self::clip($r['target']), 'competitor' => $r['competitor'], 'device' => strtolower($r['device']), 'period_end' => $r['period_end']];
            foreach (Metrics::METRICS as $m) {
                if (array_key_exists($m, $r)) {
                    $row[self::key($m)] = self::num($m, $r[$m]);
                    $row[$m.'_rating'] = self::rating($m, $r[$m]);
                    $row[$m.'_good_pct'] = ($r[$m.'_good'] ?? null) === null ? null : round(100 * (float) $r[$m.'_good'], 1);
                }
            }
            $out[] = $row;
        }
        $origin = collect($out)->first(fn ($r) => $r['target'] === $site->origin && ! $r['competitor']);

        $text = $out
            ? 'CrUX, 28 days to '.$out[0]['period_end'].': '.($origin ? "origin ({$origin['device']}) LCP ".($origin['lcp_p75_ms'] ?? '–').' ms, INP '.($origin['inp_p75_ms'] ?? '–').' ms, CLS '.($origin['cls_p75'] ?? '–').'. ' : '').count($out).' rows.'
            : (Crux::sourceFor($site) ? 'No CrUX data yet: Google may not have enough Chrome traffic for this origin, or the first pull has not run.' : 'CrUX is not set up: an admin adds a CrUX API key in Settings.');

        return $this->answer($text, [
            'site' => ['id' => $site->id, 'name' => $site->name],
            'api_key_configured' => (bool) Crux::sourceFor($site),
            'rows' => $out,
            'dashboard_url' => route('site.crux', $site),
        ]);
    }
}

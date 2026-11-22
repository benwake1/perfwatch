<?php

namespace App\Mcp\Tools;

use App\Support\SiteData;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('lab-results')]
#[Description('The latest scheduled lab test (Lighthouse in a throttled test browser) of each tested page and device: whether the page was listed by an admin or picked automatically as the busiest page of a page type, which throttling it ran with (simulated or applied; scores made the two ways are not comparable), performance score, LCP, TBT, CLS, FCP, TTFB, page weight by file type, budgets passed or failed, the top Lighthouse opportunities, real-visitor p75 for the same page, and the recent score history. Lab numbers are one fixed device, so steady but not what visitors felt.')]
#[IsReadOnly]
#[IsIdempotent]
class LabResults extends PerfWatchTool
{
    public function schema(JsonSchema $schema): array
    {
        return $this->siteSchema($schema) + [
            'page' => $schema->string()->description('Only this tested path, e.g. / or /basket.'),
            'device' => $schema->string()->enum(['mobile', 'desktop'])->description('Only this device.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $this->user($request);
        $site = $this->site($request);
        $page = is_string($request->get('page')) && $request->get('page') !== '' ? $request->get('page') : null;
        $device = in_array($request->get('device'), ['mobile', 'desktop'], true) ? $request->get('device') : null;
        // Field numbers for the whole page/device row, so no dashboard filters here.
        $f = $this->filters(new Request([]));
        $m = $this->metrics($site, $f);

        $rows = array_values(array_filter(SiteData::lab($site, $m), fn ($r) => ($page === null || ($r['path'] ?: '/') === $page) && ($device === null || $r['device'] === $device)));
        $scores = $m->labScores(30);
        // Pages PerfWatch picked from real traffic (Site settings), as opposed to ones an admin listed.
        $picks = [];
        if ((int) $site->lab_auto > 0) {
            foreach ($site->lab_auto_urls ?? [] as $p) {
                if (isset($p['url']) && ! in_array($p['url'], $site->lab_urls ?? [], true)) {
                    $picks[$p['url']] = $p;
                }
            }
        }
        $out = [];
        foreach (array_slice($rows, 0, self::ROWS) as $r) {
            $weight = json_decode($r['weight_by_type'] ?? '' ?: 'null', true);
            $opps = $r['opportunities'] ?: ($r['psi']['opportunities'] ?? []);
            usort($opps, fn ($a, $b) => ($b['ms'] ?? 0) <=> ($a['ms'] ?? 0));
            $field = $r['field'];
            $out[] = [
                'url' => self::clip($r['url']), 'page' => self::clip($r['path'] ?: '/'), 'device' => $r['device'],
                'last_run' => $r['last_run'] ? str_replace(' ', 'T', (string) $r['last_run']).'Z' : null,
                'runs_total' => (int) $r['runs_total'],
                'chosen' => isset($picks[$r['url']]) ? 'picked from traffic' : 'listed by an admin',
                'picked_as_busiest_of_page_type' => isset($picks[$r['url']]['type']) ? self::clip($picks[$r['url']]['type']) : null,
                'error' => ($r['error'] ?? '') !== '' ? self::clip($r['error']) : null,
                'throttling' => $r['last_run'] ? (($r['throttling'] ?? 'simulate') === 'devtools' ? 'applied' : 'simulated') : null,
                'score' => self::int($r['score']),
                'lcp_ms' => self::int($r['lcp']), 'tbt_ms' => self::int($r['tbt']), 'cls' => self::num('cls', $r['cls']),
                'fcp_ms' => self::int($r['fcp']), 'ttfb_ms' => self::int($r['ttfb']),
                'page_weight_kb' => self::bytesKb($r['page_bytes']), 'requests' => self::int($r['requests']),
                'weight_kb_by_type' => is_array($weight) ? array_map(fn ($b) => self::bytesKb($b), $weight) : null,
                'lcp_element' => self::clip($r['lcp_element'] ?: null),
                'budgets' => array_map(fn ($b) => ['metric' => $b['metric'], 'limit' => $b['limit'], 'value' => $b['value'] === null ? null : round($b['value'], 2),
                    'passed' => $b['pass'], 'text' => $b['text']], $r['budgets']),
                'top_opportunities' => array_map(fn ($o) => ['title' => self::clip($o['title'] ?? ''), 'savings_ms' => self::int($o['ms'] ?? null)], array_slice($opps, 0, 3)),
                'psi_score' => $r['psi'] ? self::int($r['psi']['score']) : null,
                'field' => $field ? ['views' => (int) $field['views'], 'lcp_p75_ms' => self::int($field['lcp']), 'inp_p75_ms' => self::int($field['inp']),
                    'cls_p75' => self::num('cls', $field['cls']), 'ttfb_p75_ms' => self::int($field['ttfb'])] : null,
                'score_history' => array_map(fn ($p) => ['at' => $p['t'], 'score' => $p['lab'], 'throttling' => ($p['method'] ?? 'simulate') === 'devtools' ? 'applied' : 'simulated'],
                    array_slice(array_values(array_filter($scores[$r['url'].'|'.$r['device']] ?? [], fn ($p) => $p['lab'] !== null)), -self::ROWS)),
                'debug_url' => ($r['run_id'] ?? '') !== '' ? route('site.lab.debug', [$site, $r['run_id']]) : null,
            ];
        }

        $lines = array_map(fn ($r) => "{$r['page']} ({$r['device']}): ".($r['error'] ? 'test failed' : "score {$r['score']}, LCP {$r['lcp_ms']} ms, TBT {$r['tbt_ms']} ms")
            .(($failed = count(array_filter($r['budgets'], fn ($b) => $b['passed'] === false))) ? ", $failed budgets failed" : ''), $out);

        return $this->answer(($out ? count($out).' lab-tested pages.' : 'No lab results yet.').($lines ? "\n".implode("\n", $lines) : ''), [
            'site' => ['id' => $site->id, 'name' => $site->name],
            'field_period' => $f->rangeLabel(),
            'pages' => $out,
            'dashboard_url' => route('site.lab', $site),
        ]);
    }
}

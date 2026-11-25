<?php

namespace App\Mcp\Tools;

use App\Support\Report;
use App\Support\ReportMail;
use App\Support\Uptime;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('monthly-report')]
#[Description('The numbers behind the monthly client report for one calendar month (UTC): the headline highlights, real-visitor p75 for each metric against the month before, the Core Web Vitals verdict on mobile, mobile and desktop page views, the busiest pages, releases with their verdicts, staging checks, lab budgets missed, the biggest lab fixes, and uptime. Use it to summarise a month for a client or manager; the PDF itself is on the dashboard.')]
#[IsReadOnly]
#[IsIdempotent]
class MonthlyReport extends PerfWatchTool
{
    public function schema(JsonSchema $schema): array
    {
        return $this->siteSchema($schema) + [
            'month' => $schema->string()->description('The month as YYYY-MM, e.g. 2026-10. Default: last month. The current month is "so far". Up to 24 months back.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $this->user($request);
        $site = $this->site($request);
        $months = Report::months($site, 24);
        $month = $request->get('month');
        if ($month === null || $month === '') {
            $month = ReportMail::lastMonth(now());
            if (! isset($months[$month])) {
                $month = array_key_first($months); // a site added this month
            }
        } elseif (! is_string($month) || ! isset($months[$month])) {
            throw ValidationException::withMessages(['month' => 'Pick a month as YYYY-MM from: '.implode(', ', array_keys($months)).'.']);
        }

        $r = Report::build($site, $month);
        $metrics = [];
        foreach ($r['metrics'] as $k => $m) {
            $metrics[$k] = [
                'p75' => self::num($k, $m['p75']), 'month_before' => self::num($k, $m['before']),
                'change_pct' => $m['change'] === null ? null : round($m['change'], 1), 'rating' => $m['rating'],
                'good_pct' => round($m['split']['good'], 1), 'poor_pct' => round($m['split']['poor'], 1), 'samples' => $m['split']['n'],
            ];
        }
        $u = $r['uptime'];
        $data = [
            'site' => ['id' => $site->id, 'name' => $site->name],
            'month' => $month,
            'month_label' => $r['monthLabel'].($r['partial'] ? ' (so far)' : ''),
            'highlights' => array_map(fn ($h) => self::clip($h['text']), $r['highlights']),
            'core_web_vitals_mobile' => $r['assessment'],
            'page_views' => (int) ($r['summary']['views'] ?? 0),
            'page_views_month_before' => (int) ($r['previous']['views'] ?? 0),
            'page_views_by_device' => array_map(fn ($d) => (int) ($d['now']['views'] ?? 0), $r['devices']),
            'metrics' => $metrics,
            'busiest_pages' => array_map(fn ($p) => [
                'page' => self::clip($p['path']), 'page_type' => self::clip($p['template'] ?? null), 'views' => (int) $p['views'],
                'lcp_p75_ms' => self::int($p['lcp'] ?? null), 'inp_p75_ms' => self::int($p['inp'] ?? null), 'cls_p75' => self::num('cls', $p['cls'] ?? null),
            ], array_slice($r['pages'], 0, self::ROWS)),
            'releases' => array_map(fn ($x) => ['release' => self::clip($x['release']), 'date' => $x['date'], 'verdict' => $x['verdict'],
                'reviewed' => $x['reviewed']], array_slice($r['releases'], 0, self::ROWS)),
            'staging_checks' => ['total' => $r['checks']['total'], 'passed' => $r['checks']['passed'], 'failed' => $r['checks']['failed']],
            'accessibility' => ($a = $r['a11y']) ? ['scanned' => $a['at'], 'pages' => $a['pages'], 'standard' => $a['target'], 'grade' => $a['grade'], 'score' => $a['score'],
                'grade_before' => $a['before']['grade'] ?? null, 'failing_criteria' => $a['counts']['fail'], 'issues' => $a['total'], 'new_issues' => $a['new'], 'fixed' => $a['fixed'],
                'laws' => array_map(fn ($l) => ['name' => $l['name'], 'grade' => $l['grade']], $a['laws']), 'note' => 'Automated checks only, guidance not legal advice.'] : null,
            'lab_budgets_missed' => array_sum(array_map(fn ($l) => count(array_filter($l['budgets'] ?? [], fn ($b) => $b['pass'] === false)), $r['lab'])),
            'top_lab_fixes' => array_map(fn ($x) => ['title' => self::clip($x['title']), 'savings_ms' => self::int($x['ms']), 'pages' => count($x['pages'])],
                array_slice($r['fixes'], 0, 5)),
            'uptime' => $u ? ['availability_pct' => $u['availability'], 'checks' => $u['checks'], 'outages' => $u['outages'],
                'down' => $u['down_seconds'] ? \App\Support\Fmt::duration($u['down_seconds']) : null, 'median_response_ms' => $u['median_ms']] : null,
            'dashboard_url' => route('site.report', $site).'?month='.$month,
        ];

        $text = "{$site->name}, {$data['month_label']}: ".number_format($data['page_views']).' page views.'
            .($data['highlights'] ? "\n- ".implode("\n- ", $data['highlights']) : "\nNo real-visitor data for this month.")
            .($u ? "\nUptime: ".Uptime::pct($u['availability']).' of checks answered.' : '');

        return $this->answer($text, $data);
    }
}

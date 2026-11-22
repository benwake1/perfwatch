<?php

namespace App\Support;

use App\Models\AlertState;
use App\Models\Site;

/**
 * Alerts for lab budgets and field targets that go from met to missed, and a
 * recovery message when they're met again. What's already been alerted about
 * is kept in alert_states, so a miss that carries on alerts once, however
 * often this runs. Everything new (or recovered) in one run for a site is
 * one message, so setting up a dozen budgets doesn't send a dozen alerts.
 * Goes to the people with alerts on for the site, and to its webhooks.
 */
class MissAlerts
{
    /**
     * Record what changed and tell people. A key in $missed that wasn't recorded is new; a recorded key that is neither
     * missed nor $unknown (too little data to say) has recovered. Returns what was sent, by subject, for the log.
     *
     * @param  array<string, array{title: string}>  $missed  keyed by a stable key: what's missed now
     * @param  list<string>  $unknown
     */
    public static function run(Site $site, string $kind, array $missed, array $unknown = []): array
    {
        $existing = AlertState::where('site_id', $site->id)->where('kind', $kind)->get()->keyBy('key');
        $unknown = array_map('strval', $unknown);

        $new = [];
        foreach ($missed as $key => $m) {
            if (! isset($existing[$key])) {
                AlertState::create(['site_id' => $site->id, 'kind' => $kind, 'key' => (string) $key, 'title' => mb_substr($m['title'], 0, 500), 'missed_at' => now()]);
                $new[] = $m['title'];
            }
        }
        $recovered = [];
        foreach ($existing as $key => $state) {
            if (! isset($missed[$key]) && ! in_array((string) $key, $unknown, true)) {
                $state->delete();
                $recovered[] = $state->title;
            }
        }

        $word = $kind === 'lab_budget' ? ['lab budget', 'lab budgets'] : ['target', 'targets'];
        $log = [];
        foreach ([[$new, 'missed', 'You’ll get another message when %s met again.'], [$recovered, 'met again', 'These are met again, or no longer tested or set.']] as [$items, $what, $foot]) {
            if (! $items) {
                continue;
            }
            $n = count($items);
            $subject = "{$site->name}: ".($n === 1 ? $word[0] : "$n $word[1]")." $what";
            $text = implode("\n", array_map(fn ($t) => "- $t", $items))."\n\n"
                .($what === 'missed' ? sprintf($foot, $n === 1 ? 'it’s' : 'they’re').' Set in the site’s settings.' : $foot)
                ."\n\n".route('site', $site);
            $log[$subject] = Uptime::tell($site, $subject, $text);
        }

        return $log;
    }

    /**
     * The site's field targets (p75 over the last 7 days) that are missed, and those with too little data to say.
     * Same bar as the "needs attention" list: at least 30 page views.
     *
     * @return array{0: array<string, array{title: string}>, 1: list<string>}
     */
    public static function targets(Site $site, ClickHouse $ch): array
    {
        $missed = $unknown = [];
        foreach ((new Metrics($ch, $site, new Filters))->targetStatus($site->targetList()) as $t) {
            $key = md5('target|'.$t['type'].'|'.$t['metric']);
            if ($t['met'] === false && $t['n'] >= 30) {
                $missed[$key] = ['title' => sprintf('%s: %s is over its %s target (p75 %s, %d%% over)',
                    $t['type'] === '*' ? 'Whole site' : $t['type'], Fmt::LABELS[$t['metric']], Fmt::value($t['metric'], $t['value']),
                    Fmt::value($t['metric'], $t['p75']), max(1, round($t['over'] * 100)))];
            } elseif ($t['met'] === null || $t['n'] < 30) {
                $unknown[] = $key;
            }
        }

        return [$missed, $unknown];
    }
}

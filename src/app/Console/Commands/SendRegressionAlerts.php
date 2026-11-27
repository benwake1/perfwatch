<?php

namespace App\Console\Commands;

use App\Support\Brand;
use App\Models\Site;
use App\Models\User;
use App\Support\AlertWebhook;
use App\Support\ClickHouse;
use App\Support\Fmt;
use App\Support\LabRegressions;
use App\Support\NearMisses;
use App\Support\Regressions;
use App\Support\SystemStatus;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Hourly: tell people when a site clearly got slower, for real visitors (LCP,
 * INP, CLS) or in lab tests (score, LCP, TBT). Email goes to people who turned
 * alerts on, for the sites they picked; the Slack/Teams webhook gets every
 * site. Each regression is sent once; again only if it gets clearly worse
 * still, or comes back after recovering. Near misses are logged for the
 * status page.
 */
class SendRegressionAlerts extends Command
{
    protected $signature = 'perf:regressions {--dry-run : Show what would be sent without sending or remembering it}';

    protected $description = 'Email people when a site’s Core Web Vitals or lab results get clearly worse';

    /** How long an alert is remembered. A regression still there a week later is old news. */
    public const REMEMBER_DAYS = 7;

    public function handle(): int
    {
        $users = User::where('alerts', true)->get();
        if ($users->isEmpty() && ! AlertWebhook::url() && ! Site::whereNotNull('alert_webhook')->exists()) {
            $this->info('Nobody has regression alerts turned on, and no webhook is set up.');

            return self::SUCCESS;
        }
        $dry = (bool) $this->option('dry-run');

        $ch = ClickHouse::make();
        $near = [];
        foreach (Site::orderBy('name')->get() as $site) {
            try {
                $rum = Regressions::assess($site, $ch);
                $lab = LabRegressions::assess($site, $ch);
            } catch (Throwable $e) {
                $this->error("{$site->name}: {$e->getMessage()}");

                continue;
            }

            $newRum = [];
            foreach ($rum as $a) {
                if ($a['status'] === 'near') {
                    $near["rum:{$site->id}:{$a['metric']}"] = ['site' => $site->name, 'what' => Fmt::LABELS[$a['metric']],
                        'change' => Fmt::value($a['metric'], $a['before']).' → '.Fmt::value($a['metric'], $a['after']), 'why' => $a['why']];
                }
                if ($this->isNew("perf:regression:{$site->id}:{$a['metric']}", $a, $dry)) {
                    $newRum[] = $a;
                }
            }
            $newLab = [];
            foreach ($lab as $a) {
                if ($a['status'] === 'near') {
                    $near["lab:{$site->id}:{$a['key']}:{$a['metric']}"] = ['site' => $site->name,
                        'what' => 'Lab '.($a['metric'] === 'score' ? 'score' : Fmt::LABELS[$a['metric']]).', '.LabRegressions::where($a),
                        'change' => LabRegressions::describe($a), 'why' => $a['why']];
                }
                if ($this->isNew("perf:lab-regression:{$site->id}:{$a['key']}:{$a['metric']}", $a, $dry)) {
                    $newLab[] = $a;
                }
            }
            if (! $newRum && ! $newLab) {
                continue;
            }

            [$subject, $body] = self::message($site, $newRum, $newLab);
            if ($dry) {
                $this->line("Would send: $subject\n\n$body\n");

                continue;
            }

            $to = $users->filter(fn (User $u) => $u->canSee($site) && ($u->alert_sites === null || in_array($site->id, $u->alert_sites, true)))->pluck('email')->all();
            if ($to && ! SystemStatus::mailReady()) {
                $this->warn("Email isn't set up, so this wasn't emailed: $subject");
            } elseif ($to) {
                try {
                    Mail::raw($body, fn ($msg) => $msg->to($to)->subject($subject));
                    $this->info("Emailed: $subject");
                } catch (Throwable $e) {
                    $this->error("Email failed: {$e->getMessage()}");
                }
            }
            if (AlertWebhook::urlsFor($site)) {
                [, $text] = self::message($site, $newRum, $newLab, forEmail: false);
                foreach (AlertWebhook::notify($site, $subject, $text) as $r) {
                    str_contains($r, 'failed') ? $this->error("$r: $subject") : $this->info("Posted to the webhook: $subject");
                }
            }
        }

        if (! $dry) {
            NearMisses::record($near);
        } elseif ($near) {
            $this->line('Near misses: '.implode('; ', array_map(fn ($n) => "{$n['site']} {$n['what']} {$n['change']} ({$n['why']})", $near)));
        }

        return self::SUCCESS;
    }

    /**
     * Whether an alert hasn't been sent yet, or has got clearly worse since it
     * was. Anything not alerting forgets its key, so a later regression alerts.
     */
    private function isNew(string $key, array $a, bool $dry): bool
    {
        if ($a['status'] !== 'alert') {
            $dry || Cache::forget($key);

            return false;
        }
        $last = Cache::get($key);
        $worse = match (true) {
            $last === null => true,
            $a['metric'] === 'score' => $a['after'] <= $last - (float) config('perf.alerts.lab.score_drop'),
            default => $a['after'] >= $last * (1 + (float) config('perf.alerts.min_change')),
        };
        if ($worse && ! $dry) {
            Cache::put($key, $a['after'], now()->addDays(self::REMEMBER_DAYS));
        }

        return $worse;
    }

    /** @return array{0: string, 1: string} */
    public static function message(Site $site, array $regressions, array $lab = [], bool $forEmail = true): array
    {
        $names = array_map(fn ($r) => Fmt::LABELS[$r['metric']], $regressions);
        $subject = match (true) {
            $regressions && $lab => "{$site->name}: ".implode(' and ', $names).' got worse, and lab tests too',
            (bool) $regressions => "{$site->name}: ".implode(' and ', $names).' got worse',
            default => "{$site->name}: lab tests got worse",
        };

        $parts = [];
        if ($regressions) {
            $lines = [];
            foreach ($regressions as $r) {
                $m = $r['metric'];
                $lines[] = sprintf('- %s: %s → %s at the 75th percentile (%d%% worse, now %s)',
                    Fmt::LABELS[$m], Fmt::value($m, $r['before']), Fmt::value($m, $r['after']), round($r['change'] * 100), self::ratingWord($r['rating']));
            }
            $parts[] = "Real visitors to {$site->name} had a slower experience in the last 24 hours than in the week before:\n\n".implode("\n", $lines);
            $release = $regressions[0]['release'] ?? null;
            if ($release) {
                $parts[] = "Release {$release['name']} went out {$release['at']}. Compare before and after:\n{$release['url']}";
            }
        }
        if ($lab) {
            $recent = (int) config('perf.alerts.lab.recent_runs');
            $byPage = [];
            foreach ($lab as $a) {
                $byPage[LabRegressions::where($a)][] = LabRegressions::describe($a).' (now '.self::ratingWord($a['rating']).')';
            }
            $lines = array_map(fn ($where, $changes) => "- $where: ".implode(', ', $changes), array_keys($byPage), $byPage);
            $parts[] = "Lab tests of {$site->name} got worse (the middle of the last $recent tests against the ones before):\n\n".implode("\n", $lines);
        }
        $parts[] = "See what changed:\n".route('site', $site);
        if ($forEmail) {
            $parts[] = 'You get this because regression alerts are on in your '.Brand::name().' account. Change which sites, or turn them off: '.route('account');
        }

        return [$subject, implode("\n\n", $parts)];
    }

    private static function ratingWord(string $rating): string
    {
        return ['poor' => 'poor', 'ni' => 'needs improvement', 'good' => 'good'][$rating] ?? $rating;
    }
}

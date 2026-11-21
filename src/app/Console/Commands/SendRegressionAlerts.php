<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Models\User;
use App\Support\ClickHouse;
use App\Support\Fmt;
use App\Support\Regressions;
use App\Support\SystemStatus;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Hourly: email people who turned on alerts when a site's LCP, INP or CLS has
 * clearly got worse. Each regression is emailed once; again only if it gets
 * another 20% worse, or comes back after recovering.
 */
class SendRegressionAlerts extends Command
{
    protected $signature = 'perf:regressions {--dry-run : Show what would be sent without sending or remembering it}';

    protected $description = 'Email people when a site’s Core Web Vitals get clearly worse';

    /** How long an alert is remembered. A regression still there a week later is old news. */
    public const REMEMBER_DAYS = 7;

    public function handle(): int
    {
        $to = User::where('alerts', true)->pluck('email')->all();
        if (! $to) {
            $this->info('Nobody has regression alerts turned on.');

            return self::SUCCESS;
        }

        $ch = ClickHouse::make();
        foreach (Site::orderBy('name')->get() as $site) {
            try {
                $found = Regressions::detect($site, $ch);
            } catch (Throwable $e) {
                $this->error("{$site->name}: {$e->getMessage()}");

                continue;
            }
            $new = [];
            foreach (Regressions::METRICS as $m) {
                $key = "perf:regression:{$site->id}:$m";
                $r = collect($found)->firstWhere('metric', $m);
                if (! $r) {
                    Cache::forget($key); // recovered: a later regression alerts again

                    continue;
                }
                $last = Cache::get($key);
                if ($last !== null && $r['after'] < $last * (1 + Regressions::MIN_CHANGE)) {
                    continue; // already told them, and it hasn't got much worse
                }
                $new[] = $r;
                if (! $this->option('dry-run')) {
                    Cache::put($key, $r['after'], now()->addDays(self::REMEMBER_DAYS));
                }
            }
            if (! $new) {
                continue;
            }

            [$subject, $body] = self::message($site, $new);
            if ($this->option('dry-run')) {
                $this->line("Would send: $subject\n\n$body\n");

                continue;
            }
            if (! SystemStatus::mailReady()) {
                $this->warn("Email isn't set up, so this wasn't sent: $subject");

                continue;
            }
            Mail::raw($body, fn ($msg) => $msg->to($to)->subject($subject));
            $this->info("Sent: $subject");
        }

        return self::SUCCESS;
    }

    /** @return array{0: string, 1: string} */
    public static function message(Site $site, array $regressions): array
    {
        $names = array_map(fn ($r) => Fmt::LABELS[$r['metric']], $regressions);
        $subject = "{$site->name}: ".implode(' and ', $names).' got worse';

        $lines = [];
        foreach ($regressions as $r) {
            $m = $r['metric'];
            $lines[] = sprintf('- %s: %s → %s at the 75th percentile (%d%% worse, now %s)',
                Fmt::LABELS[$m], Fmt::value($m, $r['before']), Fmt::value($m, $r['after']), round($r['change'] * 100),
                $r['rating'] === 'poor' ? 'poor' : 'needs improvement');
        }
        $release = $regressions[0]['release'] ?? null;
        $body = "Real visitors to {$site->name} had a slower experience in the last 24 hours than in the week before:\n\n"
            .implode("\n", $lines)."\n\n"
            .($release ? "Release {$release['name']} went out {$release['at']}. Compare before and after:\n{$release['url']}\n\n" : '')
            ."See what changed:\n".route('site', $site)."\n\n"
            .'You get this because regression alerts are on in your PerfWatch account. Turn them off there: '.route('account');

        return [$subject, $body];
    }
}

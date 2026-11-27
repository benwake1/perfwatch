<?php

namespace App\Console\Commands;

use App\Support\Brand;
use App\Models\User;
use App\Support\AlertWebhook;
use App\Support\SystemStatus;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Emails admins when a check on the status page goes down (data is being lost
 * or not collected), and once more when everything is back. Warnings don't
 * email: they show on the status page and the sidebar dot. A problem that
 * stays down is repeated every few hours, not every minute.
 */
class HealthAlert extends Command
{
    protected $signature = 'perf:health-alert';

    protected $description = 'Email admins when PerfWatch stops collecting data, and when it recovers';

    public const STATE = 'perf:health_alert';

    public const REPEAT_HOURS = 6;

    /** Down for this long before anyone is emailed, so a deploy or a blip doesn't page people. */
    public const GRACE_MINUTES = 3;

    public function handle(): int
    {
        $plan = self::decide(SystemStatus::check()['checks'], Cache::get(self::STATE), time());
        $state = $plan['state'];
        if ($plan['mail'] && $this->send(...$plan['mail']) && $state) {
            $state['sent'] = true;
            $state['sentAt'] = time();
        }
        $state ? Cache::forever(self::STATE, $state) : Cache::forget(self::STATE);

        return self::SUCCESS;
    }

    /**
     * What to remember and what (if anything) to email, given the current
     * checks and what was remembered last minute. No side effects.
     *
     * @return array{state: ?array, mail: ?array{0: string, 1: string}}
     */
    public static function decide(array $checks, ?array $state, int $now): array
    {
        $down = array_values(array_filter($checks, fn ($c) => $c['level'] === 'down'));
        $keys = array_column($down, 'key');
        sort($keys);

        if (! $down) {
            $mail = $state && ($state['sent'] ?? false)
                ? [Brand::name().' is collecting data again', "Everything on the status page is working again.\n\n".url('/status')]
                : null;

            return ['state' => null, 'mail' => $mail];
        }

        // A new problem, or a different set of checks down: keep the clock running but email afresh.
        if (! $state || $state['keys'] !== $keys) {
            $state = ['keys' => $keys, 'since' => $state['since'] ?? $now, 'sent' => false, 'sentAt' => null];
        }
        $due = ! $state['sent']
            ? $now - $state['since'] >= self::GRACE_MINUTES * 60
            : $now - $state['sentAt'] >= self::REPEAT_HOURS * 3600;
        if (! $due) {
            return ['state' => $state, 'mail' => null];
        }

        $lines = array_map(fn ($c) => "- {$c['label']}: {$c['summary']}", $down);
        $subject = count($down) === 1 ? Brand::name()." problem: {$down[0]['label']}" : Brand::name().' problems: '.count($down).' checks down';

        return ['state' => $state, 'mail' => [$subject, Brand::name()." has a problem that stops it collecting data:\n\n".implode("\n", $lines)
            ."\n\nThe status page shows the details and has buttons for the usual fixes:\n".url('/status')]];
    }

    /** Email the admins and post to the chat webhook, whichever are set up. True if either got through. */
    private function send(string $subject, string $body): bool
    {
        $sent = false;
        $to = User::where('role', 'admin')->pluck('email')->all();
        if ($to && SystemStatus::mailReady()) {
            try {
                Mail::raw($body, fn ($m) => $m->to($to)->subject($subject));
                $this->info("Emailed: $subject");
                $sent = true;
            } catch (Throwable $e) {
                $this->error('Alert email failed: '.$e->getMessage());
            }
        }
        if (AlertWebhook::url()) {
            $error = AlertWebhook::send($subject, $body);
            $error ? $this->error("Webhook failed: $error") : $this->info("Posted to the webhook: $subject");
            $sent = $sent || $error === null;
        }

        return $sent;
    }
}

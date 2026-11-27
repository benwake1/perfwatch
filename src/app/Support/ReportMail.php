<?php

namespace App\Support;

use App\Models\Site;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Throwable;

/**
 * The monthly client report by email. On the 1st (from 07:00 UTC) each site
 * with recipients gets last month's PDF queued with the lab worker; a later
 * run emails it once it's printed. A PDF that fails is tried 3 times.
 */
class ReportMail
{
    public const PDF_QUEUE = 'perf:pdf_jobs';

    public const MAX_RECIPIENTS = 10;

    public const TRIES = 3;

    /** The worker keeps a finished PDF for 10 minutes; a job with nothing after this long is lost. */
    public const LOST_AFTER = 1800;

    public const SEND_FROM_HOUR = 7;

    private static function key(Site $site): string
    {
        return "perf:report-mail:{$site->id}";
    }

    public static function filename(Site $site, string $month): string
    {
        return Str::slug($site->name).'-performance-'.$month.'.pdf';
    }

    /** Ask the lab worker to print the report. Returns the job id; the result appears at perf:pdf:{id}:data or :error. */
    public static function queuePdf(Site $site, string $month, int $minutes = 10): string
    {
        $id = (string) Str::uuid();
        $path = URL::temporarySignedRoute('report.render', now()->addMinutes($minutes), ['site' => $site, 'month' => $month], absolute: false);
        Redis::rpush(self::PDF_QUEUE, json_encode(['id' => $id, 'path' => $path], JSON_UNESCAPED_SLASHES));

        return $id;
    }

    /** Last month, as "2026-10". */
    public static function lastMonth(Carbon $now): string
    {
        return $now->copy()->utc()->startOfMonth()->subMonthNoOverflow()->format('Y-m');
    }

    /** The month to send for this site now, or null. */
    public static function due(Site $site, Carbon $now): ?string
    {
        $utc = $now->copy()->utc();
        if (! $site->report_recipients || ($utc->day === 1 && $utc->hour < self::SEND_FROM_HOUR)) {
            return null;
        }
        $month = self::lastMonth($now);

        return $site->report_sent_month === $month ? null : $month;
    }

    /** What's in progress for a site: ['id', 'month', 'tries', 'queued_at'] or null. */
    public static function pending(Site $site): ?array
    {
        try {
            $p = json_decode((string) Redis::get(self::key($site)), true);
        } catch (Throwable) {
            return null; // Redis down: Site settings still opens
        }

        return is_array($p) ? $p : null;
    }

    public static function lastError(Site $site): ?string
    {
        try {
            return Redis::get(self::key($site).':error') ?: null;
        } catch (Throwable) {
            return null;
        }
    }

    /** Queue the PDF for $month now (scheduled, or "Send it now"). */
    public static function start(Site $site, string $month, int $tries = 0): void
    {
        Redis::setex(self::key($site), 86400, json_encode([
            'id' => self::queuePdf($site, $month, 30), 'month' => $month, 'tries' => $tries + 1, 'queued_at' => time(),
        ]));
    }

    /**
     * One pass for one site: start what's due, send what's printed, retry
     * what failed. Returns a line for the command's output, or null.
     */
    public static function run(Site $site, Carbon $now): ?string
    {
        $p = self::pending($site);
        if (! $p) {
            $month = self::due($site, $now);
            if (! $month) {
                return null;
            }
            self::start($site, $month);

            return "queued the $month report";
        }

        $key = "perf:pdf:{$p['id']}";
        $data = Redis::get("$key:data");
        $error = $data ? null : (Redis::get("$key:error") ?: (time() - $p['queued_at'] > self::LOST_AFTER ? 'The PDF was never printed (is the lab worker running?).' : null));
        if (! $data && ! $error) {
            return null; // still printing
        }
        if ($data) {
            try {
                $sent = self::send($site, $p['month'], base64_decode($data));
                Redis::del([self::key($site), "$key:data", self::key($site).':error']);
                $site->forceFill(['report_sent_month' => max((string) $site->report_sent_month, $p['month'])])->save();

                return "emailed the {$p['month']} report to $sent";
            } catch (Throwable $e) {
                $error = 'Email failed: '.mb_substr($e->getMessage(), 0, 200);
            }
        }

        if ($p['tries'] < self::TRIES) {
            self::start($site, $p['month'], $p['tries']);

            return "retrying the {$p['month']} report ($error)";
        }
        // Give up for this month, and say so in Site settings.
        Redis::del(self::key($site));
        Redis::setex(self::key($site).':error', 30 * 86400, "The {$p['month']} report wasn't sent: $error");
        $site->forceFill(['report_sent_month' => max((string) $site->report_sent_month, $p['month'])])->save();
        Log::warning("Monthly report for site {$site->id} gave up: $error");

        return "gave up on the {$p['month']} report: $error";
    }

    /** Email the PDF to each recipient separately (they may be different people at the client). Returns how many. */
    public static function send(Site $site, string $month, string $pdf): int
    {
        $r = Report::build($site, $month);
        $agency = trim((string) ($r['brand']['agency'] ?? '')) ?: Brand::name();
        $subject = "{$site->name}: website performance report, {$r['monthLabel']}";
        $lines = array_map(fn ($h) => '- '.$h['text'], $r['highlights']);
        $text = "Hello,\n\nHere is the website performance report for {$site->name} ({$r['site']['host']}) for {$r['monthLabel']}, attached as a PDF."
            .($lines ? "\n\nThe month at a glance:\n".implode("\n", $lines) : '')
            ."\n\n$agency";
        $name = self::filename($site, $month);

        $to = array_values(array_unique($site->report_recipients ?? []));
        foreach ($to as $address) {
            Mail::raw($text, fn ($m) => $m->to($address)->subject($subject)->attachData($pdf, $name, ['mime' => 'application/pdf']));
        }

        return count($to);
    }
}

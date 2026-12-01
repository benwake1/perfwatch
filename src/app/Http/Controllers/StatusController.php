<?php

namespace App\Http\Controllers;

use App\Support\A11y\Statuses;
use App\Support\A11y\Timings;
use App\Support\Audit;
use App\Models\Site;
use App\Support\ClickHouse;
use App\Support\SystemStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Throwable;

/** System status (admins only): is everything collecting data, and buttons for the usual fixes. */
class StatusController extends Controller
{
    /** Test page views use this path, so a stray one is easy to spot and remove. */
    public const TEST_PATH = '/__perfwatch-test';

    public function show()
    {
        Cache::forget('perf:status:level');

        return Inertia::render('Status', [
            'status' => SystemStatus::check(),
            'noisy' => rescue(fn () => array_slice(Statuses::noisy(ClickHouse::make()), 0, 10), []),
            'a11yTimings' => rescue(fn () => ['pages' => Timings::pages($ch = ClickHouse::make()), 'steps' => Timings::steps($ch)], ['pages' => [], 'steps' => []]),
            'urls' => [
                'flush' => route('status.flush', [], false),
                'clearLocks' => route('status.locks', [], false),
                'testBeacon' => route('status.beacon', [], false),
                'testMail' => route('settings.mail.test', [], false),
            ],
        ]);
    }

    public function flush()
    {
        try {
            Artisan::call('perf:flush');
        } catch (Throwable $e) {
            return back()->withErrors(['status' => 'Flush failed: '.mb_substr($e->getMessage(), 0, 300)]);
        }
        $out = trim(Artisan::output());
        Audit::record('status.flush');

        return back()->with('status', $out !== '' ? "$out into ClickHouse." : 'Flushed: nothing was waiting.');
    }

    /**
     * Scheduled jobs use cache locks so two copies never run at once. A job
     * killed mid-run (by a deploy or a crash) can leave its lock behind, and
     * the job then never runs again until the lock expires.
     */
    public function clearLocks()
    {
        Artisan::call('schedule:clear-cache');
        Audit::record('status.clear_locks');

        return back()->with('status', 'Cleared the scheduler’s locks. Stuck jobs run again within a minute.');
    }

    /**
     * Send one page view through the real beacon endpoint and wait for the
     * scheduler to move it into ClickHouse, then delete it again.
     */
    public function testBeacon()
    {
        $site = Site::orderBy('id')->first();
        if (! $site) {
            return back()->withErrors(['status' => 'Add a site first: a test page view has to belong to one.']);
        }
        $ch = ClickHouse::make();
        $pv = 'perfwatch-test-'.Str::lower(Str::random(12));
        $body = json_encode(['key' => $site->public_key, 'pv' => $pv, 'url' => rtrim($site->origin, '/').self::TEST_PATH,
            'started' => (int) (microtime(true) * 1000), 'lcp' => 1000, 'ttfb' => 100, 'fcp' => 500, 'cls' => 0]);

        $this->removeTestViews($ch, $site->id);

        // The same code a visitor's browser reaches, called directly so this request's session is left alone.
        $t0 = microtime(true);
        $response = app(BeaconController::class)(Request::create('/api/beacon', 'POST', server: [
            'CONTENT_TYPE' => 'text/plain', 'HTTP_USER_AGENT' => 'PerfWatch status check', 'REMOTE_ADDR' => '127.0.0.1',
        ], content: $body));
        if ($response->getStatusCode() !== 204) {
            return back()->withErrors(['status' => 'The beacon endpoint answered '.$response->getStatusCode().' instead of accepting the page view.']);
        }

        $wait = (int) config('perf.test_beacon_wait', 20);
        $arrived = false;
        while (microtime(true) - $t0 < $wait) {
            sleep(1);
            if ((int) ($ch->select('SELECT count() AS n FROM pageviews WHERE site_id = {site:UInt32} AND pv_id = {pv:String}', ['site' => $site->id, 'pv' => $pv])[0]['n'] ?? 0) > 0) {
                $arrived = true;
                break;
            }
        }
        $seconds = round(microtime(true) - $t0, 1);

        if (! $arrived) {
            return back()->withErrors(['status' => "The test page view was accepted but hadn’t reached ClickHouse after {$wait} s, so data isn’t flowing. "
                .'Try “Flush now” to see the error, or “Clear stuck locks” if the flush job is stuck.']);
        }
        $this->removeTestViews($ch, $site->id);

        return back()->with('status', "Test page view went through: accepted, queued and stored in ClickHouse in {$seconds} s, then deleted again.");
    }

    private function removeTestViews(ClickHouse $ch, int $siteId): void
    {
        // Also catches one left from an earlier test that arrived late.
        $ch->statement('DELETE FROM pageviews WHERE site_id = {site:UInt32} AND path = {path:String}', ['site' => $siteId, 'path' => self::TEST_PATH]);
    }
}

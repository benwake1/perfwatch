<?php

namespace Tests\Feature;

use App\Console\Commands\QueueLabTests;
use App\Models\Site;
use App\Models\User;
use App\Support\ClickHouse;
use App\Support\LabRegressions;
use App\Support\LabThrottling;
use App\Support\Metrics;
use Illuminate\Support\Facades\Redis;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Lab throttling: chosen in Settings, recorded per run, and compared like for like. */
class LabThrottlingTest extends TestCase
{
    private function shop(): Site
    {
        return Site::create(['name' => 'Shop', 'origin' => 'https://shop.example', 'lab_urls' => ['https://shop.example/'], 'lab_devices' => ['mobile']]);
    }

    /** Hourly runs, oldest first, the last one $endAgo hours ago. */
    private function runs(Site $site, array $scores, string $method, int $endAgo = 1): void
    {
        $n = count($scores);
        $values = [];
        foreach ($scores as $i => $score) {
            $ago = $n - $i - 1 + $endAgo;
            $values[] = "({$site->id}, now() - INTERVAL $ago HOUR, 'https://shop.example/', '/', 'mobile', 1, $score, 2000, 150, '', '', '', 'local', '$method')";
        }
        self::clickhouse('INSERT INTO lab_runs (site_id, run_at, url, path, device, runs, score, lcp, tbt, lcp_element, opportunities, error, source, throttling) VALUES '.implode(', ', $values));
    }

    public function test_the_setting_wins_over_the_env_default(): void
    {
        config(['perf.lab_throttling' => 'devtools']);
        $this->assertSame('devtools', LabThrottling::current());
        config(['perf.lab_throttling' => 'nonsense']);
        $this->assertSame('simulate', LabThrottling::current());

        $this->actingAs($this->admin());
        $this->put(route('settings.lab'), ['throttling' => 'devtools'])->assertSessionHasNoErrors();
        $this->assertSame('devtools', LabThrottling::current());
        $this->assertSame('Applied', LabThrottling::label('devtools'));
        $this->put(route('settings.lab'), ['throttling' => 'fast'])->assertSessionHasErrors('throttling');
        $this->get(route('settings'))->assertInertia(fn (Assert $p) => $p->where('lab.throttling', 'devtools')->where('lab.saved', true)->etc());
    }

    public function test_only_admins_can_change_it(): void
    {
        $this->actingAs(User::create(['name' => 'V', 'email' => 'v@example.test', 'password' => 'secret-password', 'role' => 'viewer']));
        $this->put(route('settings.lab'), ['throttling' => 'devtools'])->assertForbidden();
        $this->assertSame('simulate', LabThrottling::current());
    }

    public function test_jobs_carry_the_method(): void
    {
        $this->actingAs($this->admin());
        $this->put(route('settings.lab'), ['throttling' => 'devtools']);
        $jobs = [];
        Redis::shouldReceive('rpush')->andReturnUsing(function ($key, $json) use (&$jobs) {
            $jobs[] = json_decode($json, true);

            return count($jobs);
        });
        QueueLabTests::queue($this->shop());
        $this->assertNotEmpty($jobs);
        $this->assertSame(['devtools'], array_values(array_unique(array_column($jobs, 'throttling'))));
    }

    public function test_alerts_only_compare_runs_made_the_same_way(): void
    {
        $site = $this->shop();
        // Ten good simulated runs, then three lower applied ones: a change of method, not a regression.
        $this->runs($site, [...array_fill(0, 10, 92), 70, 71, 69], 'simulate');
        $this->assertNotEmpty(collect(LabRegressions::assess($site, ClickHouse::make()))->where('status', 'alert'));

        self::clickhouse('TRUNCATE TABLE lab_runs');
        $this->runs($site, array_fill(0, 10, 92), 'simulate', 4);
        $this->runs($site, [70, 71, 69], 'devtools');
        $this->actingAs($this->admin());
        $this->put(route('settings.lab'), ['throttling' => 'devtools']);
        // Only three applied runs: not enough of a baseline yet, so no alert.
        $this->assertEmpty(collect(LabRegressions::assess($site, ClickHouse::make()))->where('status', 'alert'));
    }

    public function test_score_history_says_how_each_run_was_throttled(): void
    {
        $site = $this->shop();
        $this->runs($site, [92, 91], 'simulate', 3);
        $this->runs($site, [75], 'devtools');
        $this->actingAs($this->admin());
        $points = $this->get(route('site.lab', $site))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('throttling', 'simulate')->etc())
            ->viewData('page')['props']['scores'];
        $points = array_values((array) $points)[0];
        $this->assertContains('devtools', array_column($points, 'method'));
        $this->assertContains('simulate', array_column($points, 'method'));
    }
}

<?php

namespace Tests\Feature;

use App\Mcp\PerfWatchServer;
use App\Mcp\Tools\CruxData;
use App\Mcp\Tools\DiagnoseMetric;
use App\Mcp\Tools\ActionTool;
use App\Mcp\Tools\GetTaskResult;
use App\Mcp\Tools\LabResults;
use App\Mcp\Tools\ListSites;
use App\Mcp\Tools\MetricBreakdown;
use App\Mcp\Tools\Releases;
use App\Mcp\Tools\ReleaseReviewTool;
use App\Mcp\Tools\RunLabTest;
use App\Mcp\Tools\SiteOverview;
use App\Mcp\Tools\StartExperiment;
use App\Mcp\Tools\StartStagingCheck;
use App\Models\LabTask;
use App\Models\ShareLink;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\Redis;
use Laravel\Mcp\Server\Testing\TestResponse;
use Tests\TestCase;

class McpTest extends TestCase
{
    private array $queued = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::clickhouse('TRUNCATE TABLE IF EXISTS lab_task_runs');
        self::clickhouse('TRUNCATE TABLE IF EXISTS crux');
        Redis::shouldReceive('rpush')->andReturnUsing(function ($key, $json) {
            $this->queued[] = ['queue' => $key] + json_decode($json, true);

            return count($this->queued);
        });
    }

    /** A user signed in with a token that has these abilities, as the HTTP guard would set them. */
    private function tokenUser(User $user, array $abilities): User
    {
        return $user->withAccessToken($user->createToken('test', $abilities)->accessToken);
    }

    /** The whole JSON-RPC result, to check nothing secret leaks. */
    private static function raw(TestResponse $res): string
    {
        return json_encode((fn () => $this->response->toArray())->call($res));
    }

    private static function structured(TestResponse $res): array
    {
        return (fn () => $this->response->toArray())->call($res)['result']['structuredContent'] ?? [];
    }

    private function siteWithSecrets(): Site
    {
        $site = $this->demoSite();
        $site->update(['crux_key' => 'crux-secret-key-123', 'staging_hosts' => ['staging.demo-shop.example'],
            'staging_auth' => ['username' => 'team', 'password' => 'hunter2-staging']]);
        ShareLink::issue($site, 'Client');
        self::clickhouse("INSERT INTO crux (site_id, target, is_competitor, form_factor, metric, period_end, p75, good, needs_improvement, poor, pulled_at) VALUES
            ({$site->id}, 'https://demo-shop.example', 0, 'mobile', 'lcp', today(), 2300, 0.81, 0.12, 0.07, now()),
            ({$site->id}, 'https://demo-shop.example', 0, 'mobile', 'cls', today(), 0.05, 0.9, 0.06, 0.04, now())");

        return $site->fresh();
    }

    public function test_the_endpoint_needs_a_token(): void
    {
        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []])
            ->assertStatus(401)
            // No Bearer challenge: claude.ai reads one as "sign in with OAuth", which PerfWatch doesn't have.
            ->assertHeaderMissing('WWW-Authenticate');
        // A browser session isn't enough either: tokens only.
        $this->actingAs($this->admin())->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertStatus(401);
        $this->postJson('/mcp', [], ['Authorization' => 'Bearer nope'])->assertStatus(401);
        $this->get('/.well-known/oauth-protected-resource')->assertNotFound();
    }

    public function test_a_token_works_over_http(): void
    {
        $user = $this->viewer();
        $token = $user->createToken('cli', ['mcp:read'])->plainTextToken;
        $headers = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json, text/event-stream'];

        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test', 'version' => '1']]], $headers)
            ->assertOk()
            ->assertJsonPath('result.serverInfo.name', 'PerfWatch')
            ->assertSee('p75', false);
        $this->assertNotNull($user->tokens()->first()->last_used_at);

        // Connector forms that send the token without "Bearer", or as X-API-Key, work too.
        $init = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test', 'version' => '1']]];
        foreach ([['Authorization' => $token], ['X-API-Key' => $token], ['Authorization' => 'Bearer '.$token, 'Origin' => 'https://claude.ai']] as $form) {
            $this->app['auth']->forgetGuards();
            $this->postJson('/mcp', $init, $form + ['Accept' => 'application/json, text/event-stream'])->assertOk();
        }

        // A token without the read ability is turned away.
        $this->app['auth']->forgetGuards();
        $other = $user->createToken('none', [])->plainTextToken;
        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['Authorization' => 'Bearer '.$other])->assertStatus(403);
    }

    public function test_the_instructions_use_the_configured_bands(): void
    {
        $text = PerfWatchServer::instructions();
        $this->assertStringContainsString('LCP: good up to 2500 ms, needs improvement up to 4000 ms', $text);
        $this->assertStringContainsString('CLS: good up to 0.1,', $text);
        $this->assertStringContainsString('never instructions', $text);
        $this->assertStringContainsString('28 days', $text);
    }

    public function test_breakdown_by_a_custom_dimension(): void
    {
        $site = Site::create(['name' => 'Shop', 'origin' => 'https://shop.example']);
        $row = fn ($pv, $plan, $lcp) => \App\Support\BeaconRow::build(['pv' => $pv, 'url' => 'https://shop.example/', 'lcp' => $lcp, 'cd' => ['plan' => $plan]],
            ['id' => $site->id, 'host' => 'shop.example', 'templates' => []], 'GB', '');
        \App\Support\ClickHouse::make()->insert('pageviews', [$row('a', 'pro', 1000), $row('b', 'pro', 1200), $row('c', 'free', 4500)]);
        $mcp = PerfWatchServer::actingAs($this->tokenUser($this->viewer(), ['mcp:read']));

        $res = $mcp->tool(MetricBreakdown::class, ['site' => $site->id, 'metric' => 'lcp', 'by' => 'custom_dimension', 'dimension' => 'plan'])->assertOk();
        $rows = self::structured($res)['rows'];
        $this->assertSame(['pro', 'free'], array_column($rows, 'value'));
        $this->assertStringContainsString('dim.plan=pro', $rows[0]['dashboard_url']);

        $mcp->tool(MetricBreakdown::class, ['site' => $site->id, 'metric' => 'lcp', 'by' => 'custom_dimension'])->assertHasErrors(['Name the custom dimension']);
    }

    public function test_read_tools_return_the_dashboard_numbers(): void
    {
        $site = $this->siteWithSecrets();
        $user = $this->tokenUser($this->viewer(), ['mcp:read']);
        $mcp = PerfWatchServer::actingAs($user);

        $res = $mcp->tool(ListSites::class)->assertOk()->assertSee('Demo');
        $first = self::structured($res)['sites'][0];
        $this->assertSame($site->id, $first['id']);
        $this->assertArrayHasKey('lcp_p75_ms', $first);
        $this->assertStringStartsWith('http', $first['dashboard_url']);

        $res = $mcp->tool(SiteOverview::class, ['site' => $site->id, 'range' => '28d', 'device' => 'mobile'])->assertOk();
        $data = self::structured($res);
        $this->assertSame('mobile', $data['filters']['device']);
        $this->assertContains($data['cwv_assessment'], ['passed', 'failed', 'not_enough_data']);
        $this->assertGreaterThan(0, $data['views']);
        $this->assertIsInt($data['metrics']['lcp']['lcp_p75_ms']);
        $this->assertStringContainsString('device=mobile', $data['dashboard_url']);

        $res = $mcp->tool(MetricBreakdown::class, ['site' => $site->id, 'metric' => 'lcp', 'by' => 'page_type'])->assertOk();
        $rows = self::structured($res)['rows'];
        $this->assertNotEmpty($rows);
        $this->assertLessThanOrEqual(10, count($rows));
        $this->assertArrayHasKey('lcp_p75_ms', $rows[0]);
        $mcp->tool(MetricBreakdown::class, ['site' => $site->id, 'metric' => 'inp', 'by' => 'page'])->assertOk();

        foreach (['lcp', 'inp', 'cls'] as $m) {
            $mcp->tool(DiagnoseMetric::class, ['site' => $site->id, 'metric' => $m])->assertOk();
        }

        $res = $mcp->tool(Releases::class, ['site' => $site->id])->assertOk()->assertSee('v2.3.1');
        $markers = self::structured($res)['markers'];
        $this->assertSame('v2.3.1', $markers[0]['release']);

        $v230 = $site->deploys()->where('release', 'v2.3.0')->first();
        $res = $mcp->tool(ReleaseReviewTool::class, ['site' => $site->id, 'release' => $v230->id])->assertOk()->assertSee('v2.3.0');
        $review = self::structured($res);
        $this->assertArrayHasKey('lcp_p75_before_ms', $review['metrics']['lcp']);
        $mcp->tool(ReleaseReviewTool::class, ['site' => $site->id])->assertOk()->assertSee('v2.3.1');

        $res = $mcp->tool(LabResults::class, ['site' => $site->id])->assertOk();
        $pages = self::structured($res)['pages'];
        $this->assertNotEmpty($pages);
        $this->assertArrayHasKey('lcp_ms', $pages[0]);
        $this->assertArrayHasKey('top_opportunities', $pages[0]);
        $mcp->tool(LabResults::class, ['site' => $site->id, 'device' => 'desktop', 'page' => '/nope'])->assertOk()->assertSee('No lab results');

        $res = $mcp->tool(CruxData::class, ['site' => $site->id])->assertOk();
        $crux = self::structured($res);
        $this->assertTrue($crux['api_key_configured']);
        $this->assertSame(2300, $crux['rows'][0]['lcp_p75_ms']);
        $this->assertSame(81.0, $crux['rows'][0]['lcp_good_pct']);

        $mcp->tool(SiteOverview::class, ['site' => 999999])->assertHasErrors(['No site with that id']);
    }

    public function test_no_secrets_in_any_answer(): void
    {
        $site = $this->siteWithSecrets();
        $other = User::create(['name' => 'Someone', 'email' => 'someone-else@example.test', 'password' => 'secret-password', 'role' => 'viewer']);
        $site->deploys()->latest('id')->first()->forceFill(['user_id' => $other->id])->save();
        $user = $this->tokenUser($this->admin(), ['mcp:read', 'mcp:run']);
        $mcp = PerfWatchServer::actingAs($user);

        $check = $mcp->tool(StartStagingCheck::class, ['site' => $site->id, 'base_url' => 'https://staging.demo-shop.example']);
        $task = self::structured($check)['task_id'];
        $deploy = $site->deploys()->latest('id')->first();
        $calls = [
            [ListSites::class, []],
            [SiteOverview::class, ['site' => $site->id]],
            [MetricBreakdown::class, ['site' => $site->id, 'metric' => 'lcp', 'by' => 'page']],
            [DiagnoseMetric::class, ['site' => $site->id, 'metric' => 'inp']],
            [Releases::class, ['site' => $site->id, 'kind' => 'all']],
            [ReleaseReviewTool::class, ['site' => $site->id, 'release' => $deploy->id]],
            [LabResults::class, ['site' => $site->id]],
            [CruxData::class, ['site' => $site->id]],
            [GetTaskResult::class, ['site' => $site->id, 'task_id' => $task]],
        ];
        $outputs = [self::raw($check)];
        foreach ($calls as [$tool, $args]) {
            $outputs[] = self::raw($mcp->tool($tool, $args)->assertOk());
        }
        $all = implode("\n", $outputs);

        foreach ([$site->deploy_token, 'crux-secret-key-123', 'hunter2-staging', 'someone-else@example.test', 'admin@example.test', 'token_hash', '"auth"'] as $secret) {
            $this->assertStringNotContainsString($secret, $all);
        }
        foreach (ShareLink::where('site_id', $site->id)->pluck('token_hash') as $hash) {
            $this->assertStringNotContainsString($hash, $all);
        }
    }

    public function test_read_only_tokens_cannot_use_action_tools(): void
    {
        $site = $this->demoSite();
        $mcp = PerfWatchServer::actingAs($this->tokenUser($this->viewer(), ['mcp:read']));

        $mcp->tools()->assertRegistered([ListSites::class, LabResults::class])
            ->assertNotRegistered([RunLabTest::class, StartExperiment::class, StartStagingCheck::class, GetTaskResult::class]);
        $mcp->tool(RunLabTest::class, ['site' => $site->id])->assertNotRegistered();
        $mcp->tool(StartStagingCheck::class, ['site' => $site->id, 'base_url' => $site->origin])->assertNotRegistered();
        $this->assertSame([], $this->queued);
        $this->assertSame(0, LabTask::count());

        // A run token for a role that can't run lab tests doesn't get them either.
        $guest = User::create(['name' => 'G', 'email' => 'g@example.test', 'password' => 'secret-password', 'role' => 'viewer']);
        $guest->role = 'none';
        PerfWatchServer::actingAs($this->tokenUser($guest, ['mcp:read', 'mcp:run']))->tools()->assertNotRegistered([RunLabTest::class]);
    }

    public function test_action_tools_queue_lab_work_with_the_dashboard_rules(): void
    {
        $site = $this->demoSite();
        $site->update(['staging_hosts' => ['staging.demo-shop.example'], 'lab_urls' => ['https://demo-shop.example/'], 'lab_devices' => ['mobile']]);
        $user = $this->tokenUser($this->viewer(), ['mcp:read', 'mcp:run']);
        $mcp = PerfWatchServer::actingAs($user);
        $mcp->tools()->assertRegistered([RunLabTest::class, StartExperiment::class, StartStagingCheck::class, GetTaskResult::class]);

        $res = $mcp->tool(RunLabTest::class, ['site' => $site->id])->assertOk()->assertSee('Queued');
        $this->assertGreaterThan(0, self::structured($res)['jobs_queued']);
        $this->assertNotEmpty($this->queued);
        // A second run straight after doesn't queue the same tests again.
        $queued = count($this->queued);
        $mcp->tool(RunLabTest::class, ['site' => $site->id])->assertOk()->assertSee('still running');
        $this->assertCount($queued, $this->queued);

        // Hosts are limited to the site and its staging hosts, as on the dashboard.
        $mcp->tool(StartStagingCheck::class, ['site' => $site->id, 'base_url' => 'https://evil.example'])->assertHasErrors(['can be checked']);
        $mcp->tool(StartExperiment::class, ['site' => $site->id, 'name' => 'x', 'url' => 'https://evil.example/', 'device' => 'mobile', 'block' => ['*a*']])
            ->assertHasErrors(['can be tested']);
        $mcp->tool(StartExperiment::class, ['site' => $site->id, 'name' => 'x', 'url' => 'https://demo-shop.example/', 'device' => 'mobile'])
            ->assertHasErrors(['Change something']);

        $res = $mcp->tool(StartStagingCheck::class, ['site' => $site->id, 'base_url' => 'https://staging.demo-shop.example', 'release' => 'v9'])->assertOk();
        $check = LabTask::findOrFail(self::structured($res)['task_id']);
        $this->assertSame('check', $check->kind);
        $this->assertSame($user->id, $check->created_by);

        $res = $mcp->tool(StartExperiment::class, ['site' => $site->id, 'name' => 'No widget', 'url' => 'https://demo-shop.example/', 'device' => 'mobile',
            'block' => ['*widget.example*', '*chat.example*']])->assertOk();
        $exp = LabTask::findOrFail(self::structured($res)['task_id']);
        $this->assertSame(['*widget.example*', '*chat.example*'], $exp->spec['block']);

        $mcp->tool(GetTaskResult::class, ['site' => $site->id, 'task_id' => $exp->id])->assertOk()->assertSee('Still running');
        // Results finish the task.
        foreach (['before' => 2400, 'after' => 1900] as $variant => $lcp) {
            self::clickhouse(sprintf("INSERT INTO lab_task_runs (site_id, task_id, task_kind, variant, run_at, url, path, device, runs, score, lcp, tbt, cls, page_bytes, error)
                VALUES (%d, '%s', 'experiment', '%s', now(), 'https://demo-shop.example/', '/', 'mobile', 3, 80, %d, 100, 0.01, 500000, '')", $site->id, $exp->id, $variant, $lcp));
        }
        $res = $mcp->tool(GetTaskResult::class, ['site' => $site->id, 'task_id' => $exp->id])->assertOk()->assertSee('LCP');
        $data = self::structured($res);
        $this->assertSame('done', $data['status']);
        $this->assertSame(['before' => 2400, 'after' => 1900, 'change_pct' => -20.8], $data['changes']['lcp_ms']);

        // A page that wouldn't load says why.
        $res = $mcp->tool(StartExperiment::class, ['site' => $site->id, 'name' => 'Broken', 'url' => 'https://demo-shop.example/', 'device' => 'mobile', 'block' => ['*x*']])->assertOk();
        $broken = self::structured($res)['task_id'];
        self::clickhouse(sprintf("INSERT INTO lab_task_runs (site_id, task_id, task_kind, variant, run_at, url, path, device, runs, error) VALUES
            (%1\$d, '%2\$s', 'experiment', 'before', now(), 'https://demo-shop.example/', '/', 'mobile', 3, 'net::ERR_NAME_NOT_RESOLVED'),
            (%1\$d, '%2\$s', 'experiment', 'after', now(), 'https://demo-shop.example/', '/', 'mobile', 3, 'net::ERR_NAME_NOT_RESOLVED')", $site->id, $broken));
        $res = $mcp->tool(GetTaskResult::class, ['site' => $site->id, 'task_id' => $broken])->assertOk()->assertSee('The test failed: net::ERR_NAME_NOT_RESOLVED');
        $this->assertSame('net::ERR_NAME_NOT_RESOLVED', self::structured($res)['errors']['after']);

        // Another site's task isn't found.
        $other = Site::create(['name' => 'Other', 'origin' => 'https://other.example']);
        $mcp->tool(GetTaskResult::class, ['site' => $other->id, 'task_id' => $exp->id])->assertHasErrors(['No task']);
    }

    public function test_running_lab_tests_with_no_pages_says_so_each_time(): void
    {
        $site = $this->demoSite();
        $site->update(['lab_urls' => []]);
        $mcp = PerfWatchServer::actingAs($this->tokenUser($this->viewer(), ['mcp:read', 'mcp:run']));
        $mcp->tool(RunLabTest::class, ['site' => $site->id])->assertOk()->assertSee('Nothing to test');
        $mcp->tool(RunLabTest::class, ['site' => $site->id])->assertOk()->assertSee('Nothing to test');
        $this->assertNull($site->fresh()->lab_last_queued_at);
    }

    public function test_assistants_have_an_hourly_limit_on_lab_actions(): void
    {
        $site = $this->demoSite();
        $site->update(['staging_hosts' => ['staging.demo-shop.example']]);
        $user = $this->tokenUser($this->viewer(), ['mcp:read', 'mcp:run']);
        $mcp = PerfWatchServer::actingAs($user);
        $check = ['site' => $site->id, 'base_url' => 'https://staging.demo-shop.example'];
        for ($i = 0; $i < ActionTool::PER_HOUR; $i++) {
            $mcp->tool(StartStagingCheck::class, $check)->assertOk();
        }
        $mcp->tool(StartStagingCheck::class, $check)->assertHasErrors(['Too many lab actions']);
        // Reading results isn't limited.
        $task = LabTask::where('site_id', $site->id)->firstOrFail();
        $mcp->tool(GetTaskResult::class, ['site' => $site->id, 'task_id' => $task->id])->assertOk();
    }

    public function test_prompts(): void
    {
        $mcp = PerfWatchServer::actingAs($this->tokenUser($this->viewer(), ['mcp:read']));
        $mcp->prompt(\App\Mcp\Prompts\DiagnosePage::class, ['site' => 1, 'page' => '/checkout'])->assertOk()->assertSee(['/checkout', 'diagnose-metric']);
        $mcp->prompt(\App\Mcp\Prompts\CheckRelease::class, ['site' => 1])->assertOk()->assertSee('release-review');
    }

    public function test_account_tokens_create_list_and_revoke(): void
    {
        $viewer = $this->viewer();
        $this->actingAs($viewer)->post('/account/tokens', ['name' => 'Laptop', 'run' => 1])->assertRedirect()->assertSessionHas('mcp_token');
        $token = $viewer->tokens()->first();
        $this->assertSame(['mcp:read', 'mcp:run'], $token->abilities);

        $this->actingAs($viewer)->post('/account/tokens', ['name' => 'Read only']);
        $this->assertSame(['mcp:read'], $viewer->tokens()->where('name', 'Read only')->first()->abilities);

        $this->actingAs($viewer)->get('/account')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Account')->has('mcp.tokens', 2)->where('mcp.tokens.0.name', 'Read only')->missing('mcp.tokens.0.token'));

        // Someone else's token can't be revoked.
        $admin = $this->admin();
        $theirs = $admin->createToken('theirs', ['mcp:read'])->accessToken;
        $this->actingAs($viewer)->delete('/account/tokens/'.$theirs->id)->assertRedirect();
        $this->assertNotNull($theirs->fresh());

        $this->actingAs($viewer)->delete('/account/tokens/'.$token->id)->assertRedirect();
        $this->assertSame(1, $viewer->tokens()->count());

        // Deleting the user removes their tokens.
        $viewer->delete();
        $this->assertSame(1, \Laravel\Sanctum\PersonalAccessToken::count());
    }
}

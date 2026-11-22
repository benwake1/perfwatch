<?php

namespace Tests\Feature;

use App\Models\LabFlow;
use App\Models\ShareLink;
use App\Models\Site;
use App\Models\User;
use App\Support\ClientIp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Trusted proxies, browser headers, sign-in limits, sessions and what share links can see. */
class HardeningTest extends TestCase
{
    public function test_responses_carry_browser_protections(): void
    {
        $this->admin(); // with no accounts /login sends you to setup
        $this->get('/login')->assertOk()
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeaderMissing('Strict-Transport-Security'); // only over HTTPS

        $this->get('https://localhost/login')->assertHeader('Strict-Transport-Security', 'max-age=31536000');
        $this->assertStringContainsString("frame-ancestors 'self'", (string) $this->get('/login')->headers->get('Content-Security-Policy'));
    }

    public function test_only_trusted_proxies_can_set_the_visitor_ip(): void
    {
        Route::get('/_test/ip', fn (Request $r) => response($r->ip()));

        // Straight to the server from the internet: the header is the client's own claim.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5'])->withHeader('X-Forwarded-For', '198.51.100.7')
            ->get('/_test/ip')->assertSee('203.0.113.5');
        // Through Cloudflare, or a proxy on the private network: believed.
        $this->withServerVariables(['REMOTE_ADDR' => '173.245.48.10'])->withHeader('X-Forwarded-For', '198.51.100.7')
            ->get('/_test/ip')->assertSee('198.51.100.7');
        $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.1'])->withHeader('X-Forwarded-For', '198.51.100.8')
            ->get('/_test/ip')->assertSee('198.51.100.8');

        config(['perf.trusted_proxies' => '*']);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5'])->withHeader('X-Forwarded-For', '198.51.100.9')
            ->get('/_test/ip')->assertSee('198.51.100.9');
    }

    public function test_cf_connecting_ip_counts_only_from_cloudflare(): void
    {
        $from = fn (string $peer) => ClientIp::of(Request::create('/', 'POST', server: ['REMOTE_ADDR' => $peer, 'HTTP_CF_CONNECTING_IP' => '198.51.100.7']));

        $this->assertSame('198.51.100.7', $from('162.158.1.1'));
        $this->assertSame('203.0.113.5', $from('203.0.113.5'));
    }

    public function test_an_account_locks_after_repeated_wrong_passwords_from_any_address(): void
    {
        $this->admin();
        for ($i = 0; $i < \App\Http\Controllers\AuthController::FAILS_PER_ACCOUNT; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.$i"])
                ->post('/login', ['email' => 'admin@example.test', 'password' => 'wrong-'.$i])->assertSessionHasErrors('email');
        }
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.200'])
            ->post('/login', ['email' => 'Admin@example.test', 'password' => 'secret-password'])->assertSessionHasErrors('email');
        $this->assertGuest();

        // Other accounts aren't affected.
        $this->viewer();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.201'])
            ->post('/login', ['email' => 'viewer@example.test', 'password' => 'secret-password'])->assertRedirect();
        $this->assertAuthenticated();
    }

    public function test_a_password_change_signs_out_other_sessions(): void
    {
        $user = $this->viewer();
        $this->actingAs($user)->get('/account')->assertOk();

        // Changed somewhere else: this session's stored hash no longer matches.
        $user->forceFill(['password' => 'a-brand-new-password'])->save();
        $this->get('/account')->assertRedirect(route('login'));
    }

    public function test_changing_your_own_password_keeps_you_signed_in(): void
    {
        $user = $this->viewer();
        $this->actingAs($user)->get('/account')->assertOk();
        $this->put(route('account.password'), [
            'current_password' => 'secret-password', 'password' => 'a-brand-new-password', 'password_confirmation' => 'a-brand-new-password',
        ])->assertSessionHasNoErrors();
        $this->get('/account')->assertOk();
    }

    public function test_typed_flow_text_is_only_shown_to_admins(): void
    {
        $site = Site::create(['name' => 'Shop', 'origin' => 'https://www.shop.example']);
        LabFlow::create(['site_id' => $site->id, 'name' => 'Sign in', 'devices' => ['mobile'], 'enabled' => true, 'steps' => [
            ['action' => 'visit', 'url' => 'https://www.shop.example/login'],
            ['action' => 'type', 'selector' => '#password', 'text' => 'staging-secret'],
        ]]);

        $this->actingAs($this->admin())->get(route('site.flows', $site))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('flows.0.steps.1.text', 'staging-secret')->etc());

        auth()->logout();
        $this->flushSession();
        [, $token] = ShareLink::issue($site, 'Client');
        $this->get(route('share.open', $token));
        $this->get(route('site.flows', $site))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('flows.0.steps.1.text', '••••••')->where('flows.0.steps.1.selector', '#password')->etc())
            ->assertDontSee('staging-secret');

        $this->actingAs(User::create(['name' => 'V', 'email' => 'v2@example.test', 'password' => 'secret-password', 'role' => 'viewer']))
            ->get(route('site.flows', $site))->assertDontSee('staging-secret');
    }
}

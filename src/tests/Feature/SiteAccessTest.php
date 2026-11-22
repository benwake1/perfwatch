<?php

namespace Tests\Feature;

use App\Mail\WeeklyDigest;
use App\Mcp\PerfWatchServer;
use App\Mcp\Tools\ListSites;
use App\Mcp\Tools\SiteOverview;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Client logins: a viewer limited to some sites sees nothing of the others. */
class SiteAccessTest extends TestCase
{
    private function sites(): array
    {
        return [Site::create(['name' => 'Acme', 'origin' => 'https://acme.example']), Site::create(['name' => 'Bravo', 'origin' => 'https://bravo.example'])];
    }

    private function client(Site $site): User
    {
        $u = User::create(['name' => 'Client', 'email' => 'client@example.test', 'password' => 'secret-password', 'role' => 'viewer', 'all_sites' => false]);
        $u->sites()->sync([$site->id]);

        return $u;
    }

    public function test_a_limited_viewer_only_sees_their_sites(): void
    {
        [$acme, $bravo] = $this->sites();
        $client = $this->client($acme);

        // One site: the list goes straight to it.
        $this->actingAs($client)->get('/')->assertRedirect(route('site', $acme));
        $this->get(route('site', $acme))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->has('sites', 1)->where('sites.0.name', 'Acme')->etc());
        foreach (['site', 'site.pages', 'site.lab', 'site.report', 'site.install'] as $route) {
            $this->get(route($route, $bravo))->assertNotFound();
        }
        $this->post(route('site.lab.run', $bravo))->assertNotFound();
        $this->post(route('report.pdf', $bravo))->assertNotFound();
        $this->get('/sites/999999')->assertNotFound();
        $this->get(route('account'))->assertInertia(fn (Assert $p) => $p->has('sites', 1)->etc());
    }

    public function test_all_sites_viewers_and_admins_are_unchanged(): void
    {
        [$acme, $bravo] = $this->sites();
        $this->actingAs($this->viewer())->get(route('site', $bravo))->assertOk();
        $this->get('/')->assertOk();

        // An admin sees every site even if a stale list is left over.
        $admin = $this->admin();
        $admin->update(['all_sites' => false]);
        $this->actingAs($admin)->get(route('site', $bravo))->assertOk();
    }

    public function test_mcp_tools_only_answer_for_the_clients_sites(): void
    {
        [$acme, $bravo] = $this->sites();
        $client = $this->client($acme);
        $client = $client->withAccessToken($client->createToken('t', ['mcp:read'])->accessToken);

        $res = PerfWatchServer::actingAs($client)->tool(ListSites::class, []);
        $res->assertOk()->assertSee('Acme')->assertDontSee('Bravo');
        PerfWatchServer::actingAs($client)->tool(SiteOverview::class, ['site' => $bravo->id])->assertHasErrors(['No site with that id']);
    }

    public function test_digest_and_alerts_only_cover_the_clients_sites(): void
    {
        [$acme, $bravo] = $this->sites();
        $client = $this->client($acme);
        $client->update(['digest' => true]);
        Mail::fake();

        $this->artisan('perf:digest')->assertSuccessful();
        Mail::assertSent(WeeklyDigest::class, fn (WeeklyDigest $m) => $m->hasTo($client->email)
            && count($m->sites) === 1 && $m->sites[0]['site']->name === 'Acme');

        $this->actingAs($client)->get(route('account.digest.preview'))->assertSee('Acme')->assertDontSee('Bravo');
    }

    public function test_admins_pick_the_sites_on_the_users_page(): void
    {
        [$acme, $bravo] = $this->sites();
        $this->actingAs($this->admin());
        $this->post(route('user.store'), ['name' => 'New', 'email' => 'new@example.test', 'role' => 'viewer', 'all_sites' => false, 'sites' => [$bravo->id]])
            ->assertSessionHasNoErrors();
        $new = User::where('email', 'new@example.test')->first();
        $this->assertFalse($new->all_sites);
        $this->assertSame([$bravo->id], $new->siteIds());

        $this->put(route('user.update', $new), ['all_sites' => true, 'sites' => []])->assertSessionHasNoErrors();
        $this->assertNull($new->fresh()->siteIds());
        $this->put(route('user.update', $new), ['all_sites' => false, 'sites' => [$acme->id]])
            ->assertSessionHas('status', 'New can see Acme.');

        $this->get(route('users'))->assertInertia(fn (Assert $p) => $p->has('sites', 2)
            ->where('users.1.allSites', false)->where('users.1.siteIds', [$acme->id])->etc());
    }

    public function test_alert_sites_can_only_be_sites_you_can_see(): void
    {
        [$acme, $other] = $this->sites();
        $client = $this->client($acme);

        $this->actingAs($client)->put(route('account.alerts'), ['sites' => [$acme->id, $other->id]])->assertSessionHasErrors('sites.1');
        $this->assertNull($client->fresh()->alert_sites);
        $this->put(route('account.alerts'), ['sites' => [$acme->id]])->assertSessionHasNoErrors();
        $this->assertSame([$acme->id], $client->fresh()->alert_sites);
    }
}

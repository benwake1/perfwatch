<?php

namespace Tests\Feature;

use App\Models\Site;
use App\Models\User;
use Tests\TestCase;

/** Site URLs carry the site's name (/sites/8-ostro-demo/...), but only the id decides which site it is. */
class SiteUrlTest extends TestCase
{
    private const PAGE = ['Accept' => 'text/html'];

    public function test_urls_name_the_site(): void
    {
        $site = Site::create(['name' => 'Ostro Demo — Café!', 'origin' => 'https://demo.example']);

        $this->assertSame("{$site->id}-ostro-demo-cafe", $site->getRouteKey());
        $this->assertStringEndsWith("/sites/{$site->id}-ostro-demo-cafe/settings", route('site.settings', $site));

        $site->update(['name' => '———']);
        $this->assertSame((string) $site->id, $site->getRouteKey());
    }

    public function test_only_the_id_is_read_back(): void
    {
        $this->assertSame(8, Site::idFromRouteKey('8'));
        $this->assertSame(8, Site::idFromRouteKey('8-ostro-demo'));
        $this->assertSame(8, Site::idFromRouteKey('8-an-old-name'));
        foreach (['', 'ostro-demo', '08', '8ostro', '8-Ostro', '-8', '8.5', '99999999999'] as $bad) {
            $this->assertNull(Site::idFromRouteKey($bad), $bad);
        }
    }

    public function test_old_and_renamed_urls_move_to_the_current_one(): void
    {
        $site = Site::create(['name' => 'Ostro demo', 'origin' => 'https://demo.example']);
        $this->actingAs($this->admin());
        $id = $site->id;
        $named = "/sites/$id-ostro-demo";

        $this->get("$named/settings", self::PAGE)->assertOk();
        $this->get("/sites/$id/settings?x=1", self::PAGE)->assertRedirect("http://localhost$named/settings?x=1");
        $this->get("/sites/$id-old-name", self::PAGE)->assertRedirect("http://localhost$named");
        $inertia = ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(\App\Http\Middleware\HandleInertiaRequests::class)->version(request()), 'X-Requested-With' => 'XMLHttpRequest'];
        $this->get("/sites/$id/settings", $inertia)->assertRedirect("http://localhost$named/settings");

        // Not page loads: answered where they were asked.
        $this->get("/sites/$id/settings", ['Accept' => 'application/json'])->assertOk();
        $this->put("/sites/$id", ['name' => 'Ostro demo', 'origin' => 'https://demo.example', 'sample_rate' => 100, 'lab_interval_minutes' => 360])
            ->assertRedirect(route('site.settings', $site));

        $this->get("/sites/$id/settings?signature=x", self::PAGE)->assertOk();
        $this->get('/sites/ostro-demo/settings', self::PAGE)->assertNotFound();
        $this->get('/sites/'.($id + 1).'-ostro-demo/settings', self::PAGE)->assertNotFound();
    }

    public function test_a_limited_viewer_still_only_sees_their_sites(): void
    {
        $acme = Site::create(['name' => 'Acme', 'origin' => 'https://acme.example']);
        $bravo = Site::create(['name' => 'Bravo', 'origin' => 'https://bravo.example']);
        $client = User::create(['name' => 'Client', 'email' => 'client@example.test', 'password' => 'secret-password', 'role' => 'viewer', 'all_sites' => false]);
        $client->sites()->sync([$acme->id]);
        $this->actingAs($client);

        $this->get(route('site', $acme), self::PAGE)->assertOk();
        $this->get(route('site', $bravo), self::PAGE)->assertNotFound();
        // A name doesn't get round it: only the id counts.
        $this->get("/sites/{$bravo->id}-acme", self::PAGE)->assertNotFound();
    }
}

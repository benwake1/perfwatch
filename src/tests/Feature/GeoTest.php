<?php

namespace Tests\Feature;

use App\Http\Controllers\BeaconController;
use App\Support\Geo;
use Illuminate\Http\Request;
use Tests\TestCase;

/** Country per page view: Cloudflare's header first, else DB-IP's database. Never the address itself. */
class GeoTest extends TestCase
{
    private function request(array $headers = []): Request
    {
        $r = Request::create('/api/beacon', 'POST');
        foreach ($headers as $k => $v) {
            $r->headers->set($k, $v);
        }

        return $r;
    }

    public function test_cloudflare_header_wins(): void
    {
        $this->assertSame('FR', BeaconController::country($this->request(['CF-IPCountry' => 'fr']), '8.8.8.8'));
        $this->assertSame('DE', BeaconController::country($this->request(['X-Country' => 'DE']), '8.8.8.8'));
    }

    public function test_unknown_and_tor_codes_are_not_countries(): void
    {
        config(['perf.geoip' => false]);
        $this->assertSame('', BeaconController::country($this->request(['CF-IPCountry' => 'XX']), '8.8.8.8'));
        $this->assertSame('', BeaconController::country($this->request(['CF-IPCountry' => 'T1']), '8.8.8.8'));
    }

    public function test_no_database_means_no_country(): void
    {
        Geo::reset();
        if (is_file(Geo::path())) {
            $this->markTestSkipped('A country database is installed here.');
        }
        $this->assertSame('', Geo::country('8.8.8.8'));
    }

    public function test_private_and_bad_addresses_are_skipped(): void
    {
        $this->assertSame('', Geo::country('10.1.2.3'));
        $this->assertSame('', Geo::country('127.0.0.1'));
        $this->assertSame('', Geo::country('not an ip'));
        $this->assertSame('', Geo::country(''));
    }

    public function test_switched_off(): void
    {
        config(['perf.geoip' => false]);
        $this->assertSame('', Geo::country('8.8.8.8'));
        $this->artisan('perf:geoip')->expectsOutputToContain('off')->assertSuccessful();
    }
}

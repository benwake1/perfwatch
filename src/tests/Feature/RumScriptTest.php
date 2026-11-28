<?php

namespace Tests\Feature;

use App\Models\Site;
use Tests\TestCase;

/** /rum.js: the built script with the site's settings in front of it. */
class RumScriptTest extends TestCase
{
    private string $bundle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bundle = tempnam(sys_get_temp_dir(), 'rum').'.js';
        file_put_contents($this->bundle, '(function(){/* rum */})();');
        config(['perf.rum_script' => $this->bundle]);
    }

    protected function tearDown(): void
    {
        @unlink($this->bundle);
        parent::tearDown();
    }

    public function test_the_snippet_only_carries_the_key(): void
    {
        $site = Site::create(['name' => 'Shop', 'origin' => 'https://shop.example', 'sample_rate' => 0.25, 'conversions_enabled' => true]);
        $this->assertSame(
            '<script async src="https://perf.example/rum.js?key='.$site->public_key.'"></script>',
            $site->snippet('https://perf.example/'),
        );
    }

    public function test_rum_js_carries_the_site_settings(): void
    {
        $site = Site::create(['name' => 'Shop', 'origin' => 'https://shop.example', 'sample_rate' => 0.25, 'conversions_enabled' => true, 'capture_console' => false, 'spa_enabled' => true]);

        $res = $this->get('/rum.js?key='.$site->public_key)->assertOk();
        $this->assertStringStartsWith('text/javascript', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('max-age=300', $res->headers->get('Cache-Control'));
        $this->assertNull($res->headers->get('Set-Cookie'));
        $this->assertSame(
            '(window.__perfwatchSites=window.__perfwatchSites||{})["'.$site->public_key.'"]={"sample":0.25,"conv":1,"console":0,"spa":1};'."\n(function(){/* rum */})();",
            $res->getContent(),
        );
    }

    public function test_an_unknown_or_odd_key_gets_the_script_alone(): void
    {
        Site::create(['name' => 'Shop', 'origin' => 'https://shop.example']);
        $this->assertSame('(function(){/* rum */})();', $this->get('/rum.js?key=nope')->assertOk()->getContent());
        $this->assertSame('(function(){/* rum */})();', $this->get('/rum.js?key=%22%3B%3C%2Fscript%3E')->assertOk()->getContent());
        $this->assertSame('(function(){/* rum */})();', $this->get('/rum.js')->assertOk()->getContent());
    }

    public function test_a_matching_etag_gets_304(): void
    {
        $site = Site::create(['name' => 'Shop', 'origin' => 'https://shop.example']);
        $etag = $this->get('/rum.js?key='.$site->public_key)->headers->get('ETag');
        $this->get('/rum.js?key='.$site->public_key, ['If-None-Match' => $etag])->assertStatus(304);
    }

    public function test_saving_settings_reaches_rum_js_straight_away(): void
    {
        $site = Site::create(['name' => 'Shop', 'origin' => 'https://shop.example']);
        $this->assertStringContainsString('"conv":0', $this->get('/rum.js?key='.$site->public_key)->getContent());

        $this->actingAs($this->admin());
        $this->put(route('site.update', $site), ['name' => 'Shop', 'origin' => 'https://shop.example', 'sample_rate' => 50, 'lab_interval_minutes' => 360, 'conversions_enabled' => true])->assertSessionHasNoErrors();

        $body = $this->get('/rum.js?key='.$site->public_key)->getContent();
        $this->assertStringContainsString('"sample":0.5', $body);
        $this->assertStringContainsString('"conv":1', $body);
    }
}

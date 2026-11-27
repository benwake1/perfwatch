<?php

namespace Tests\Feature;

use App\Support\Brand;
use App\Support\Report;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** The app's own name, icon and colour, and an agency's branding used for the dashboard too. */
class BrandTest extends TestCase
{
    public function test_by_default_it_is_perfwatch_with_the_stylesheets_colour(): void
    {
        config(['app.name' => 'Laravel']);
        $this->assertSame('PerfWatch', Brand::name());
        $this->assertNull(Brand::icon());
        $this->assertSame('', Brand::css());

        $this->admin(); // with no users, /login sends you to set up the first admin
        $page = $this->get('/login')->assertOk();
        $page->assertSee('<meta name="application-name" content="PerfWatch">', false);
        $page->assertSee('<link rel="icon" href="data:image/svg+xml,', false);
        $page->assertDontSee('--brand:', false);
        $page->assertInertia(fn (Assert $p) => $p->where('appBrand', ['name' => 'PerfWatch', 'icon' => null])->etc());
    }

    public function test_app_name_in_env_renames_it(): void
    {
        config(['app.name' => 'Speedy']);
        $this->assertSame('Speedy', Brand::name());
    }

    public function test_report_branding_stays_on_the_report_until_the_dashboard_box_is_ticked(): void
    {
        config(['app.name' => 'PerfWatch']);
        $this->actingAs($this->admin());
        $this->post(route('settings.report'), ['agency' => 'Northwind', 'accent' => '#7C3AED'])->assertSessionHasNoErrors();
        $this->assertSame('PerfWatch', Brand::name());

        $icon = UploadedFile::fake()->createWithContent('icon.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"/>');
        $this->post(route('settings.report'), ['agency' => 'Northwind', 'accent' => '#7C3AED', 'icon' => $icon, 'dashboard' => true])->assertSessionHasNoErrors();
        $this->assertTrue((bool) Report::brand()['dashboard']);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', Report::brand()['icon']);

        $page = $this->get(route('sites'))->assertOk();
        $page->assertSee('<meta name="application-name" content="Northwind">', false);
        $page->assertSee('html:root{--brand:#7c3aed', false);
        $page->assertInertia(fn (Assert $p) => $p->where('appBrand.name', 'Northwind')->where('appBrand.icon', Report::brand()['icon'])->etc());

        // The report page's form gets the switch and the icon back, and its own "brand" prop doesn't hide the app's.
        $site = \App\Models\Site::create(['name' => 'Shop', 'origin' => 'https://shop.example']);
        $this->get(route('site.report', $site))->assertInertia(fn (Assert $p) => $p->where('appBrand.name', 'Northwind')->where('brand.dashboard', true)->where('brand.icon', Report::brand()['icon'])->etc());

        // Unticking puts PerfWatch back; removing the icon clears it.
        $this->post(route('settings.report'), ['agency' => 'Northwind', 'accent' => '#7C3AED', 'remove_icon' => true]);
        $this->assertNull(Report::brand()['icon']);
        $this->get(route('site.report', $site))->assertSee('content="PerfWatch"', false)->assertDontSee('--brand:', false);
    }

    public function test_any_accent_stays_visible_in_both_themes(): void
    {
        foreach (['#ffff00', '#000000', '#7c3aed', '#e0e0e0', '#2563eb'] as $accent) {
            $light = Brand::reach($accent, '#f4f4f5', '#000000');
            $dark = Brand::reach($accent, '#27272a', '#ffffff');
            $this->assertGreaterThanOrEqual(3.0, self::ratio($light, '#f4f4f5'), "$accent in light mode");
            $this->assertGreaterThanOrEqual(3.0, self::ratio($dark, '#27272a'), "$accent in dark mode");
            // The mark's line on the accent stands out too.
            $this->assertGreaterThanOrEqual(3.0, self::ratio(Brand::ink($light), $light), "$accent mark");
        }
        // A colour that already works is left alone.
        $this->assertSame('#2563eb', Brand::reach('#2563eb', '#f4f4f5', '#000000'));
    }

    public function test_emails_use_the_name(): void
    {
        Report::saveBrand(['agency' => 'Northwind', 'accent' => '#7c3aed', 'dashboard' => true]);
        $this->assertSame('Northwind', Brand::name());
        $this->assertSame('Reset your Northwind password', (new \App\Mail\ResetPassword($this->admin(), 'https://x.test/reset'))->envelope()->subject);
    }

    private static function ratio(string $a, string $b): float
    {
        $rgb = fn ($h) => array_map('hexdec', str_split(ltrim($h, '#'), 2));

        return Brand::contrast($rgb($a), $rgb($b));
    }
}

<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Support\BeaconRow;
use App\Support\ClickHouse;
use Illuminate\Console\Command;

class Demo extends Command
{
    protected $signature = 'perf:demo {--views=20000 : Synthetic page views to generate over 28 days}';

    protected $description = 'Create a "Demo shop" site filled with realistic synthetic data, to explore the dashboard';

    public function handle(): int
    {
        $site = Site::firstOrCreate(['origin' => 'https://demo-shop.example'], [
            'name' => 'Demo shop',
            'lab_urls' => [],
            'competitors' => [],
            'conversions_enabled' => true,
        ]);
        // Sites made by older versions of this command didn't track conversions.
        $site->update(['conversions_enabled' => true]);
        if ($site->templates()->doesntExist()) {
            $site->templates()->create(['name' => 'Checkout', 'pattern' => '/checkout/**', 'owner' => 'Team Payments', 'position' => 0]);
        }
        $site->deploys()->updateOrCreate(['release' => 'v2.2.4'], ['note' => 'Checkout copy tweaks', 'deployed_at' => now()->subDays(20)]);
        $site->deploys()->updateOrCreate(['release' => 'v2.3.0'], ['note' => 'New product gallery', 'deployed_at' => now()->subDays(13)]);
        $site->deploys()->updateOrCreate(['release' => 'v2.3.1'], ['note' => 'Lazy-load the gallery', 'deployed_at' => now()->subDays(5)]);

        $info = ['id' => $site->id, 'host' => 'demo-shop.example', 'templates' => $site->templates()->get(['name', 'pattern'])->toArray(),
            'keep_params' => $site->query_params ?? Site::DEFAULT_QUERY_PARAMS, 'conversions' => true];
        $base = 'https://demo-shop.example';
        $paths = ['/', '/products/runner-1', '/products/trail-2', '/products/sandal-9', '/c/men/shoes', '/c/women', '/checkout/basket', '/checkout/pay', '/about', '/blog/2026/speed'];
        $declared = ['/products/runner-1' => 'Product page', '/products/trail-2' => 'Product page', '/products/sandal-9' => 'Product page'];
        $scripts = ['', "$base/js/app.js", 'https://widget.chat-vendor.example/w.js', 'https://cdn.consent-vendor.example/cmp.js', 'https://tags.ab-test.example/t.js'];
        $elements = ['button.add-to-basket', 'a.nav-link', 'input#search', 'button#accept-cookies', 'div.size-picker > button'];
        $countries = ['GB', 'GB', 'GB', 'US', 'DE', 'NL', 'FR'];
        $navs = ['navigate', 'navigate', 'navigate', 'navigate', 'reload', 'back-forward', 'back-forward-cache', 'prerender'];
        $uas = [
            'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36',
            'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Version/18.0 Mobile/15E148 Safari/604.1',
            'Mozilla/5.0 (Windows NT 10.0) AppleWebKit/537.36 Chrome/131.0 Safari/537.36',
            'Mozilla/5.0 (Macintosh; Intel Mac OS X 14.5; rv:133.0) Gecko/20100101 Firefox/133.0',
        ];
        $now = (int) (microtime(true) * 1000);

        $rows = [];
        $total = (int) $this->option('views');
        // Varnish caches most pages; checkout always goes to the server. The CDN passes HTML through.
        $hitRate = fn (string $path) => str_starts_with($path, '/checkout') ? 0 : (str_starts_with($path, '/products') ? 0.7 : 0.9);
        $i = 0;
        while (count($rows) < $total) {
            // One visit: 1-5 page views a few seconds to minutes apart, in one tab session.
            $visitAge = mt_rand(0, 28 * 86_400_000);
            $mobile = mt_rand(1, 10) <= 6;
            $sid = "demo-$now-s".$i;
            // Most visitors shop in pounds; some switch the store to euros.
            $cur = mt_rand(1, 5) === 1 ? 'EUR' : 'GBP';
            $pages = mt_rand(1, 5);
            $landingLcp = null;
            for ($v = 0; $v < $pages; $v++) {
                $age = max(0, $visitAge - $v * mt_rand(10_000, 120_000));
                $path = $paths[array_rand($paths)];
                // v2.3.0 slowed product pages down (13 days ago); v2.3.1 fixed most of it (5 days ago).
                $slowGallery = $age < 13 * 86_400_000 && $age >= 5 * 86_400_000;
                $release = $age < 5 * 86_400_000 ? 'v2.3.1' : ($age < 13 * 86_400_000 ? 'v2.3.0' : 'v2.2.4');
                $nav = $v === 0 ? 'navigate' : $navs[array_rand($navs)];
                $instant = in_array($nav, ['back-forward-cache', 'prerender'], true);
                $isProduct = str_starts_with($path, '/products');
                $script = $scripts[array_rand($scripts)];
                $hit = ! $instant && mt_rand(0, 999) < $hitRate($path) * 1000;
                $ttfb = $instant ? mt_rand(0, 30) : ($hit ? mt_rand(40, $mobile ? 260 : 160) : mt_rand(350, $mobile ? 1600 : 1000));
                $timing = $instant ? [] : [
                    ['n' => 'cfCacheStatus', 'd' => 0, 's' => str_starts_with($path, '/blog') && mt_rand(0, 1) ? 'HIT' : 'DYNAMIC'],
                    ['n' => 'varnish', 'd' => 0, 's' => str_starts_with($path, '/checkout') ? 'BYPASS' : ($hit ? 'HIT' : 'MISS')],
                ];
                $query = ['', '', '', '?utm_source=newsletter&utm_medium=email', '?page=2', '?email=someone%40example.com&token=abc123'][mt_rand(0, 5)];

                $b = [
                    'key' => 'demo', 'pv' => "demo-$now-$i-$v", 'started' => $now - $age, 'url' => $base.$path.$query,
                    'device' => $mobile ? 'mobile' : 'desktop', 'conn' => ['4g', '4g', '4g', '3g'][mt_rand(0, 3)],
                    'release' => $release, 'nav' => $nav, 'pt' => $declared[$path] ?? '',
                    'pc' => str_starts_with($path, '/checkout') ? '0' : '1', 'server_timing' => $timing,
                    'sid' => $sid, 'land' => $v === 0 ? 1 : 0, 'cur' => $cur,
                    'ttfb' => $ttfb, 'fcp' => $ttfb + mt_rand(200, 1500),
                    'lcp' => $instant ? mt_rand(50, 400) : $ttfb + mt_rand(500, ($mobile ? 3400 : 2000) + ($slowGallery && $isProduct ? 1600 : 0)),
                    'cls' => (mt_rand(0, 9) < 7 ? mt_rand(0, 60) : mt_rand(60, 400)) / 1000,
                    'lcp_el' => $isProduct ? 'img.product-hero' : ($path === '/' ? 'img.home-banner' : 'h1.page-title'),
                    'lcp_url' => $isProduct ? "$base/media/product-".mt_rand(1, 3).'.jpg?v=2' : ($path === '/' ? "$base/media/banner.webp" : ''),
                    'lcp_ttfb' => $ttfb, 'lcp_load_delay' => mt_rand(0, 900), 'lcp_load_time' => mt_rand(50, 800), 'lcp_render_delay' => mt_rand(10, 600),
                    'cls_el' => ['div.promo-bar', 'img.product-hero', 'div#reviews', ''][mt_rand(0, 3)],
                ];
                if ($v === 0) {
                    $landingLcp = $b['lcp'];
                }
                if (mt_rand(1, 3) > 1) {
                    $b += [
                        'inp' => mt_rand(40, $mobile ? 800 : 350), 'inp_el' => $elements[array_rand($elements)],
                        'inp_type' => mt_rand(0, 4) ? 'pointer' : 'keyboard', 'inp_load_state' => ['complete', 'dom-content-loaded', 'loading'][mt_rand(0, 2)],
                        'inp_input_delay' => mt_rand(0, 90), 'inp_processing' => mt_rand(10, 320), 'inp_presentation' => mt_rand(5, 60),
                        'inp_script_url' => $script, 'inp_script_dur' => $script ? mt_rand(20, 300) : null,
                        'inp_script_invoker' => $script ? 'BUTTON.onclick' : '',
                    ];
                }
                $row = BeaconRow::build($b, $info, $countries[array_rand($countries)], $uas[array_rand($uas)], $now - $age);
                if ($row) {
                    $rows[] = $row;
                }
            }
            // Faster first pages convert more often: about 6% good, 3.5% needs improvement, 1.8% poor.
            $p = $landingLcp <= 2500 ? 60 : ($landingLcp <= 4000 ? 35 : 18);
            if (mt_rand(0, 999) < $p) {
                $age = max(0, $visitAge - $pages * 60_000);
                $row = BeaconRow::build([
                    'key' => 'demo', 'pv' => "demo-$now-$i-done", 'started' => $now - $age, 'url' => "$base/checkout/success",
                    'device' => $mobile ? 'mobile' : 'desktop', 'nav' => 'navigate', 'sid' => $sid, 'land' => 0, 'cur' => $cur,
                    'ttfb' => mt_rand(300, 900), 'lcp' => mt_rand(900, 2400), 'cls' => 0.01,
                    'cv' => 'order', 'cvv' => mt_rand(2500, 15000) / 100, 'pc' => '0',
                    'server_timing' => [['n' => 'varnish', 'd' => 0, 's' => 'BYPASS']],
                ], $info, $countries[array_rand($countries)], $uas[array_rand($uas)], $now - $age);
                if ($row) {
                    $rows[] = $row;
                }
            }
            $i++;
        }

        $ch = ClickHouse::make();
        foreach (array_chunk($rows, 5000) as $chunk) {
            $ch->insert('pageviews', $chunk);
        }

        $this->info(sprintf('Demo shop (site #%d) now has %d page views over 28 days. Open the dashboard to explore.', $site->id, count($rows)));

        return self::SUCCESS;
    }
}

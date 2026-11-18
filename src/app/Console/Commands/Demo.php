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
        ]);
        if ($site->templates()->doesntExist()) {
            $site->templates()->create(['name' => 'Checkout', 'pattern' => '/checkout/**', 'owner' => 'Team Payments', 'position' => 0]);
        }
        $site->deploys()->firstOrCreate(['release' => 'v2.3.0'], ['note' => 'New product gallery', 'deployed_at' => now()->subDays(6)]);

        $info = ['id' => $site->id, 'host' => 'demo-shop.example', 'templates' => $site->templates()->get(['name', 'pattern'])->toArray()];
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
        for ($i = 0; $i < $total; $i++) {
            $age = mt_rand(0, 28 * 86_400_000);
            $mobile = mt_rand(1, 10) <= 6;
            $path = $paths[array_rand($paths)];
            $afterRelease = $age < 6 * 86_400_000; // v2.3.0 slowed product pages down
            $nav = $navs[array_rand($navs)];
            $instant = in_array($nav, ['back-forward-cache', 'prerender'], true);
            $isProduct = str_starts_with($path, '/products');
            $script = $scripts[array_rand($scripts)];
            $ttfb = $instant ? mt_rand(0, 30) : mt_rand(120, $mobile ? 1300 : 800);

            $b = [
                'key' => 'demo', 'pv' => "demo-$now-$i", 'started' => $now - $age, 'url' => $base.$path,
                'device' => $mobile ? 'mobile' : 'desktop', 'conn' => ['4g', '4g', '4g', '3g'][mt_rand(0, 3)],
                'release' => $afterRelease ? 'v2.3.0' : 'v2.2.4', 'nav' => $nav, 'pt' => $declared[$path] ?? '',
                'ttfb' => $ttfb, 'fcp' => $ttfb + mt_rand(200, 1500),
                'lcp' => $instant ? mt_rand(50, 400) : mt_rand(700, ($mobile ? 4200 : 2600) + ($afterRelease && $isProduct ? 1400 : 0)),
                'cls' => (mt_rand(0, 9) < 7 ? mt_rand(0, 60) : mt_rand(60, 400)) / 1000,
                'lcp_el' => $isProduct ? 'img.product-hero' : ($path === '/' ? 'img.home-banner' : 'h1.page-title'),
                'lcp_url' => $isProduct ? "$base/media/product-".mt_rand(1, 3).'.jpg' : ($path === '/' ? "$base/media/banner.webp" : ''),
                'lcp_ttfb' => $ttfb, 'lcp_load_delay' => mt_rand(0, 900), 'lcp_load_time' => mt_rand(50, 800), 'lcp_render_delay' => mt_rand(10, 600),
                'cls_el' => ['div.promo-bar', 'img.product-hero', 'div#reviews', ''][mt_rand(0, 3)],
            ];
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

        $ch = ClickHouse::make();
        foreach (array_chunk($rows, 5000) as $chunk) {
            $ch->insert('perf.pageviews', $chunk);
        }

        $this->info(sprintf('Demo shop (site #%d) now has %d page views over 28 days. Open the dashboard to explore.', $site->id, count($rows)));

        return self::SUCCESS;
    }
}

<?php

namespace Tests\Feature;

use App\Support\ClickHouse;
use App\Support\SetupChecks;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Install problems the Overview points out from the data it already has. */
class SetupChecksTest extends TestCase
{
    private const LINKS = ['install' => '/i', 'settings' => '/s', 'conversions' => '/c', 'cache' => '/cache'];

    private const SITE = ['templates' => 1, 'sample_rate' => 1.0, 'conversions' => false];

    private function ids(array $stats, array $site = []): array
    {
        return array_column(SetupChecks::evaluate($stats + ['views' => 1000], $site + self::SITE, self::LINKS), 'id');
    }

    public function test_too_little_data_says_nothing(): void
    {
        $this->assertSame([], SetupChecks::evaluate(['views' => 50, 'auto_typed' => 50], ['templates' => 0] + self::SITE, self::LINKS));
    }

    public function test_a_page_type_that_went_quiet_is_flagged_while_the_rest_reports(): void
    {
        $types = [
            ['type' => 'product', 'before' => 1400, 'recent' => 200],
            ['type' => 'checkout', 'before' => 140, 'recent' => 0],
        ];
        $this->assertSame(['quiet:checkout'], $this->ids(['types' => $types]));

        // The whole site went quiet: that's a missing snippet or an outage, which other alerts cover.
        $types[0]['recent'] = 10;
        $this->assertSame([], $this->ids(['types' => $types]));
    }

    public function test_guessed_page_types_only_without_url_patterns(): void
    {
        $this->assertSame(['page-types'], $this->ids(['auto_typed' => 950], ['templates' => 0]));
        $this->assertSame([], $this->ids(['auto_typed' => 950], ['templates' => 2]));
        $this->assertSame([], $this->ids(['auto_typed' => 500], ['templates' => 0]));
    }

    public function test_conversions_on_with_visits_but_none_converting(): void
    {
        $this->assertSame(['no-conversions'], $this->ids(['visits' => 400, 'conversions_14d' => 0], ['conversions' => true]));
        $this->assertSame([], $this->ids(['visits' => 400, 'conversions_14d' => 3], ['conversions' => true]));
        $this->assertSame([], $this->ids(['visits' => 400, 'conversions_14d' => 0], ['conversions' => false]));
    }

    public function test_sampling_that_keeps_too_few_page_views(): void
    {
        $this->assertSame(['sampling'], $this->ids([], ['sample_rate' => 0.1]));
        $this->assertSame([], $this->ids(['views' => 50_000], ['sample_rate' => 0.1]));
    }

    public function test_cacheable_tags_without_cache_status(): void
    {
        $this->assertSame(['cache-status'], $this->ids(['cacheable_sent' => 900, 'cache_status_sent' => 0]));
        $this->assertSame([], $this->ids(['cacheable_sent' => 900, 'cache_status_sent' => 40]));
    }

    public function test_the_queries_run_and_the_overview_carries_the_checks(): void
    {
        $site = $this->demoSite();
        $stats = SetupChecks::stats($site, ClickHouse::make());
        $this->assertGreaterThan(0, $stats['views']);
        $this->assertIsArray($stats['types']);

        $this->actingAs($this->admin());
        $this->get(route('site', $site))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Overview', false)->has('setupChecks')->etc());
    }
}

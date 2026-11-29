<?php

namespace App\Support;

use App\Models\Site;
use Illuminate\Support\Facades\Cache;

/**
 * Install problems PerfWatch can see in the data it already gets, each with
 * what to do about it. Shown on the Overview to signed-in people, apart from
 * "what needs attention" (which is about how fast the site is). Worked out
 * from the last 16 days whatever the filters say, and cached for ten minutes.
 */
class SetupChecks
{
    /** Below this many page views a week there isn't enough to judge. */
    public const MIN_WEEK = 200;

    /** @return array<int, array{id:string, title:string, detail:string, href:?string, action:?string}> */
    public static function for(Site $site): array
    {
        $stats = Cache::remember("perf:setup:{$site->id}", 600, fn () => self::stats($site, ClickHouse::make()));

        $checks = self::evaluate($stats, [
            'templates' => $site->templates()->count(),
            'sample_rate' => (float) $site->sample_rate,
            'conversions' => (bool) $site->conversions_enabled,
        ], [
            'install' => route('site.install', $site, false),
            'settings' => route('site.settings', $site, false),
            'conversions' => route('site.conversions', $site, false),
            'cache' => route('site.cache', $site, false),
        ]);

        return array_merge($checks, self::leftOut(
            Hosts::recentlyLeftOut($site->id, Site::lookup((string) $site->public_key) ?? []),
            route('site.settings', $site, false),
        ));
    }

    /**
     * Page views left out because their host looks like a staging copy. Usually that's
     * right, but a demo or preview site someone wants counted should be added to the list.
     *
     * @param  list<array{host:string, views:int}>  $hosts  from Hosts::recentlyLeftOut()
     */
    public static function leftOut(array $hosts, string $settings): array
    {
        $out = [];
        foreach (array_slice(array_filter($hosts, fn ($h) => $h['views'] >= 20), 0, 2) as $h) {
            $out[] = [
                'id' => 'left-out:'.$h['host'],
                'title' => sprintf('Page views from %s are left out', $h['host']),
                'detail' => sprintf('%s this week. Its name looks like a staging or demo copy, so they aren\'t counted with the live site. If it is a site you want measured, add it to "Count page views from" in Site settings; if it is a copy of the live database, nothing needs doing.', number_format($h['views'])),
                'href' => $settings.'#s-live-hosts', 'action' => 'Site settings',
            ];
        }

        return $out;
    }

    /** The counts the checks need, in two small queries. */
    public static function stats(Site $site, ClickHouse $ch): array
    {
        $p = ['site' => $site->id];
        $week = $ch->select("
            SELECT count() AS views,
                   countIf(template = 'Home' OR startsWith(template, '/')) AS auto_typed,
                   uniqExactIf(session_id, session_id != '') AS visits,
                   countIf(cacheable != '') AS cacheable_sent,
                   countIf(server_cache != '' OR cdn_cache != '') AS cache_status_sent
            FROM pageviews WHERE site_id = {site:UInt32} AND started_at >= now() - INTERVAL 7 DAY
        ", $p)[0] ?? [];
        $week['conversions_14d'] = (int) ($ch->select("
            SELECT count() AS n FROM pageviews
            WHERE site_id = {site:UInt32} AND started_at >= now() - INTERVAL 14 DAY AND conversion != ''
        ", $p)[0]['n'] ?? 0);
        // Page types that were reporting in the 14 days before the last two, and how many of each came in since.
        $week['types'] = $ch->select("
            SELECT template AS type,
                   countIf(started_at < now() - INTERVAL 2 DAY) AS before,
                   countIf(started_at >= now() - INTERVAL 2 DAY) AS recent
            FROM pageviews
            WHERE site_id = {site:UInt32} AND started_at >= now() - INTERVAL 16 DAY
            GROUP BY template HAVING before >= 100 ORDER BY before DESC LIMIT 50
        ", $p);

        return $week;
    }

    /**
     * @param  array  $stats  from stats()
     * @param  array{templates:int, sample_rate:float, conversions:bool}  $site
     * @param  array<string, string>  $links
     */
    public static function evaluate(array $stats, array $site, array $links): array
    {
        $views = (int) ($stats['views'] ?? 0);
        if ($views < self::MIN_WEEK) {
            return [];
        }
        $out = [];

        // A page type that went quiet while the rest of the site kept reporting: usually
        // a Content Security Policy (checkout on Magento 2.4.7+) or a template without the snippet.
        $types = $stats['types'] ?? [];
        $before = array_sum(array_column($types, 'before'));
        $recent = array_sum(array_column($types, 'recent'));
        if ($before > 0 && $recent >= 0.5 * ($before / 14 * 2)) {
            $quiet = array_values(array_filter($types, fn ($t) => (int) $t['recent'] === 0 && (int) $t['before'] >= 100));
            foreach (array_slice($quiet, 0, 3) as $t) {
                $out[] = [
                    'id' => 'quiet:'.$t['type'],
                    'title' => sprintf('No page views from %s in two days', $t['type']),
                    'detail' => sprintf('It had %s in the two weeks before, and the rest of the site is still reporting. Check the snippet is on those pages. If they are checkout or order success pages, a Content Security Policy may be blocking rum.js there: allow this server in script-src and connect-src.', number_format((int) $t['before'])),
                    'href' => $links['install'], 'action' => 'Install steps',
                ];
            }
        }

        // Every page type is a guess from the URL.
        if ($site['templates'] === 0 && ($stats['auto_typed'] ?? 0) >= 0.9 * $views) {
            $out[] = [
                'id' => 'page-types',
                'title' => 'Page types are guessed from URLs',
                'detail' => 'Groups such as /products/* work, but naming page types (product, category, checkout) makes every breakdown clearer. Add <meta name="page-type"> to your templates (the Magento module and the Shopify steps do it for you), or add URL patterns in Site settings.',
                'href' => $links['install'], 'action' => 'How to add them',
            ];
        }

        // Conversions are on and visits arrive, but nothing has converted in two weeks.
        if ($site['conversions'] && ($stats['visits'] ?? 0) >= 300 && ($stats['conversions_14d'] ?? 0) === 0) {
            $out[] = [
                'id' => 'no-conversions',
                'title' => 'No conversions in two weeks',
                'detail' => sprintf('%s visits were tracked in the last week, but none reached a page marked as a conversion. Mark the order success or thank-you page.', number_format((int) $stats['visits'])),
                'href' => $links['conversions'], 'action' => 'Mark the page',
            ];
        }

        // Sampling leaves too few page views to give steady numbers.
        if ($site['sample_rate'] < 1 && $views < 7 * 300) {
            $out[] = [
                'id' => 'sampling',
                'title' => sprintf('Sampling keeps about %s page views a day', number_format(round($views / 7))),
                'detail' => sprintf('Only %d%% of page views are collected. With this much traffic the numbers will jump around: collect more of them.', round($site['sample_rate'] * 100)),
                'href' => $links['settings'].'#s-sample', 'action' => 'Site settings',
            ];
        }

        // The page says whether it can be cached, but not whether it was.
        $sent = (int) ($stats['cacheable_sent'] ?? 0);
        if ($sent >= 0.5 * $views && (int) ($stats['cache_status_sent'] ?? 0) === 0) {
            $out[] = [
                'id' => 'cache-status',
                'title' => 'Cache hits aren\'t reported',
                'detail' => 'Pages say whether they can be cached, but not whether each one came from the cache. Add a Server-Timing header from Varnish, your CDN or the PerfWatch Magento module to see hit rates and what a miss costs.',
                'href' => $links['cache'], 'action' => 'Cache setup',
            ];
        }

        return $out;
    }
}

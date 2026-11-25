<?php

namespace App\Support\A11y;

use App\Models\Site;
use App\Support\LabTasks;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Pages to scan from an XML sitemap (fetched or uploaded), a CSV or a plain
 * list. Only http(s) URLs on the site's own host or its staging hosts are
 * kept, so an import can't point the scanner somewhere else.
 */
class UrlImport
{
    public const MAX_URLS = 5000;

    /** Nested sitemaps followed from a sitemap index. */
    public const MAX_SITEMAPS = 25;

    public const MAX_BYTES = 20 * 1024 * 1024;

    /** URLs from text whose format is guessed: sitemap XML, CSV, or one URL per line. */
    public static function parse(string $content): array
    {
        $content = self::gunzip($content);
        $trim = ltrim($content, "\xEF\xBB\xBF \t\r\n");
        if (str_starts_with($trim, '<')) {
            return self::fromXml($trim)['urls'];
        }

        return self::fromText($trim);
    }

    /** One URL per line, or a CSV: the column named url/loc/address/page, else the first cell that looks like a URL. */
    public static function fromText(string $text): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $urls = [];
        $col = null;
        foreach ($lines as $i => $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = str_contains($line, ',') || str_contains($line, "\t") || str_contains($line, ';')
                ? str_getcsv($line, str_contains($line, "\t") ? "\t" : (str_contains($line, ';') && ! str_contains($line, ',') ? ';' : ','), '"', '')
                : [$line];
            $cells = array_map(fn ($c) => trim((string) $c, " \t\"'"), $cells);
            if ($i === 0 || $col === null) {
                foreach ($cells as $k => $c) {
                    if (in_array(strtolower($c), ['url', 'loc', 'address', 'page', 'page url', 'link'], true)) {
                        $col = $k;
                        continue 2;
                    }
                }
            }
            $pick = $col !== null ? ($cells[$col] ?? '') : (collect($cells)->first(fn ($c) => preg_match('#^https?://#i', $c)) ?? '');
            if ($pick !== '') {
                $urls[] = $pick;
            }
        }

        return $urls;
    }

    /** <urlset> gives page URLs; <sitemapindex> gives more sitemaps to fetch. */
    public static function fromXml(string $xml): array
    {
        $prev = libxml_use_internal_errors(true);
        try {
            // No network and no entity expansion: a sitemap is data, not a document to resolve.
            $doc = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_COMPACT);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
        if ($doc === false) {
            throw ValidationException::withMessages(['file' => 'That XML could not be read as a sitemap.']);
        }
        $urls = [];
        $sitemaps = [];
        $root = strtolower($doc->getName());
        foreach ($doc->children() as $child) {
            $loc = trim((string) ($child->loc ?? $child->children('http://www.sitemaps.org/schemas/sitemap/0.9')->loc ?? ''));
            if ($loc === '') {
                continue;
            }
            if ($root === 'sitemapindex') {
                $sitemaps[] = $loc;
            } else {
                $urls[] = $loc;
            }
        }

        return ['urls' => $urls, 'sitemaps' => $sitemaps];
    }

    /**
     * Fetch a sitemap from the site's own (or a staging) host, following a
     * sitemap index. Each fetch is checked: same hosts, no private addresses.
     *
     * @throws ValidationException
     */
    public static function fetchSitemap(Site $site, string $url): array
    {
        $queue = [$url];
        $seen = [];
        $urls = [];
        $errors = [];
        $redirects = [];
        while ($queue && count($seen) < self::MAX_SITEMAPS && count($urls) < self::MAX_URLS) {
            $next = array_shift($queue);
            if (isset($seen[$next])) {
                continue;
            }
            $seen[$next] = true;
            if (! LabTasks::allowed($site, $next)) {
                $errors[] = "Skipped $next: not on this site's host or a staging host.";
                continue;
            }
            LabTasks::assertPublic($next, 'sitemap_url');
            try {
                // Redirects are followed by hand below, so each hop is checked like the first.
                $res = Http::timeout(20)->withOptions(['allow_redirects' => false])
                    ->withHeaders(['User-Agent' => 'PerfWatch-Lab sitemap reader'])
                    ->get($next);
            } catch (Throwable $e) {
                $errors[] = "Could not fetch $next: ".$e->getMessage();
                continue;
            }
            if ($res->redirect() && ($loc = $res->header('Location')) !== '') {
                $hops = ($redirects[$next] ?? 0) + 1;
                $to = self::resolve($next, $loc);
                if ($hops > 3) {
                    $errors[] = "$next redirects too many times.";
                } else {
                    $redirects[$to] = $hops;
                    array_unshift($queue, $to);
                }
                continue;
            }
            if (! $res->successful()) {
                $errors[] = "$next answered {$res->status()}.";
                continue;
            }
            $body = $res->body();
            if (strlen($body) > self::MAX_BYTES) {
                $errors[] = "$next is larger than 20 MB; only the first part was read.";
                $body = substr($body, 0, self::MAX_BYTES);
            }
            try {
                $parsed = self::fromXml(ltrim(self::gunzip($body)));
            } catch (ValidationException) {
                $errors[] = "$next is not a sitemap.";
                continue;
            }
            array_push($urls, ...$parsed['urls']);
            array_push($queue, ...$parsed['sitemaps']);
        }
        if ($seen === [] || ($urls === [] && $errors !== [])) {
            throw ValidationException::withMessages(['sitemap_url' => $errors[0] ?? 'No pages found in that sitemap.']);
        }

        return ['urls' => $urls, 'errors' => $errors, 'sitemaps' => count($seen)];
    }

    /**
     * Keep the usable URLs: http(s), on an allowed host, no fragment, each once,
     * up to MAX_URLS. Returns the kept list and how many were dropped.
     */
    public static function clean(Site $site, array $urls): array
    {
        $kept = [];
        $dropped = 0;
        foreach ($urls as $u) {
            $u = trim(html_entity_decode((string) $u, ENT_QUOTES | ENT_XML1));
            $u = preg_replace('/#.*$/', '', $u);
            if ($u === '' || ! filter_var($u, FILTER_VALIDATE_URL) || ! LabTasks::allowed($site, $u) || LabTasks::privateHost((string) parse_url($u, PHP_URL_HOST))) {
                $dropped++;
                continue;
            }
            if (! parse_url($u, PHP_URL_PATH)) {
                $u .= '/';
            }
            if (isset($kept[$u])) {
                continue;
            }
            if (count($kept) >= self::MAX_URLS) {
                $dropped++;
                continue;
            }
            $kept[$u] = true;
        }

        return ['urls' => array_keys($kept), 'dropped' => $dropped];
    }

    /** A Location header against the URL that sent it. */
    private static function resolve(string $base, string $loc): string
    {
        if (preg_match('#^https?://#i', $loc)) {
            return $loc;
        }
        $p = parse_url($base);
        $root = $p['scheme'].'://'.$p['host'].(isset($p['port']) ? ':'.$p['port'] : '');
        if (str_starts_with($loc, '//')) {
            return $p['scheme'].':'.$loc;
        }
        if (str_starts_with($loc, '/')) {
            return $root.$loc;
        }

        return $root.rtrim(dirname($p['path'] ?? '/'), '/').'/'.$loc;
    }

    private static function gunzip(string $s): string
    {
        if (str_starts_with($s, "\x1f\x8b")) {
            $out = @gzdecode($s, self::MAX_BYTES);

            return $out === false ? '' : $out;
        }

        return $s;
    }
}

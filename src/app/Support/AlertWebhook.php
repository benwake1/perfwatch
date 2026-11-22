<?php

namespace App\Support;

use App\Models\Setting;
use App\Models\Site;
use Closure;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Alerts posted to a chat channel: a Slack incoming webhook, a Teams
 * Workflows webhook, Discord, or anything that takes {"text": ...}. The URL
 * is a secret (anyone with it can post), so it's stored encrypted.
 */
class AlertWebhook
{
    public const SETTING = 'alert_webhook';

    /** Tests swap DNS for this: fn (string $host) => ['203.0.113.5', ...]. */
    public static ?Closure $resolver = null;

    public static function url(): ?string
    {
        try {
            return Setting::get(self::SETTING);
        } catch (Throwable) {
            return null;
        }
    }

    public static function save(?string $url): void
    {
        Setting::put(self::SETTING, $url);
    }

    /**
     * The webhooks an alert about this site goes to: the site's own, the
     * install-wide one, or both, by the site's mode. A site without its own
     * webhook uses the install-wide one. Null site (a system alert): the
     * install-wide one.
     *
     * @return list<string>
     */
    public static function urlsFor(?Site $site): array
    {
        $global = self::url();
        $own = $site?->alert_webhook;
        if (! $own) {
            return $global ? [$global] : [];
        }
        $urls = $site->alert_webhook_mode === 'instead' ? [$own] : [$own, $global];

        return array_values(array_unique(array_filter($urls)));
    }

    /** Post an alert about a site to its webhooks. Returns what was done, e.g. ['posted to the webhook', 'webhook failed: ...']. */
    public static function notify(?Site $site, string $title, string $text): array
    {
        $done = [];
        foreach (self::urlsFor($site) as $url) {
            $error = self::send($title, $text, $url);
            $done[] = $error ? "webhook failed: $error" : 'posted to the webhook';
        }

        return $done;
    }

    /** What kind of channel the URL points at, from its host. */
    public static function kind(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return match (true) {
            $host === 'hooks.slack.com' => 'slack',
            str_ends_with($host, '.webhook.office.com') || str_ends_with($host, '.logic.azure.com')
                || str_ends_with($host, '.powerplatform.com') || str_ends_with($host, '.powerautomate.com') => 'teams',
            in_array($host, ['discord.com', 'discordapp.com'], true) => 'discord',
            default => 'other',
        };
    }

    public static function label(string $kind): string
    {
        return ['slack' => 'Slack', 'teams' => 'Microsoft Teams', 'discord' => 'Discord', 'other' => 'webhook'][$kind];
    }

    /** "hooks.slack.com/…/abcd": enough to recognise it, not enough to post with. */
    public static function mask(string $url): string
    {
        return parse_url($url, PHP_URL_HOST).'/…'.substr($url, -4);
    }

    public static function payload(string $kind, string $title, string $text): array
    {
        return match ($kind) {
            'slack' => ['text' => "*$title*\n$text"],
            'discord' => ['content' => mb_substr("**$title**\n$text", 0, 2000)],
            'teams' => ['type' => 'message', 'attachments' => [[
                'contentType' => 'application/vnd.microsoft.card.adaptive',
                'content' => [
                    '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
                    'type' => 'AdaptiveCard', 'version' => '1.4',
                    'body' => [
                        ['type' => 'TextBlock', 'text' => $title, 'weight' => 'Bolder', 'size' => 'Medium', 'wrap' => true],
                        // Adaptive Cards' markdown needs a blank line between paragraphs.
                        ['type' => 'TextBlock', 'text' => str_replace("\n", "\n\n", $text), 'wrap' => true],
                    ],
                ],
            ]]],
            default => ['title' => $title, 'text' => "$title\n\n$text"],
        };
    }

    /** The host's addresses: A and AAAA records, or the host itself when it's an IP. */
    public static function resolve(string $host): array
    {
        $host = trim($host, '[]');
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }
        if (self::$resolver) {
            return (self::$resolver)($host);
        }
        $ips = [];
        foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $r) {
            $ips[] = $r['ip'] ?? $r['ipv6'] ?? null;
        }

        return array_values(array_filter($ips));
    }

    /**
     * Where to connect: one public address of the URL's host, or why not.
     * The webhook is posted from inside the server's network, so an address
     * on it (the database, Redis, a cloud metadata service) is refused unless
     * WEBHOOK_ALLOW_PRIVATE is on. Returns [ip, null] or [null, reason].
     */
    public static function target(string $url): array
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $ips = $host === '' ? [] : self::resolve($host);
        if (! $ips) {
            return [null, "Couldn't find the address of ".($host ?: 'that URL').'.'];
        }
        if (! config('perf.webhook_allow_private')) {
            foreach ($ips as $ip) {
                if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                    return [null, "$host is on a private network ($ip). Webhooks can only go to public addresses (set WEBHOOK_ALLOW_PRIVATE=true to allow it)."];
                }
            }
        }

        return [$ips[0], null];
    }

    /** Post to the saved URL (or $url). Returns null on success, else why it failed. */
    public static function send(string $title, string $text, ?string $url = null): ?string
    {
        $url ??= self::url();
        if (! $url) {
            return 'No webhook is set up.';
        }
        [$ip, $error] = self::target($url);
        if ($error) {
            return $error;
        }
        // Connect to the address just checked, so a second DNS answer can't point it somewhere else.
        $host = trim((string) parse_url($url, PHP_URL_HOST), '[]');
        $port = parse_url($url, PHP_URL_PORT) ?: (str_starts_with(strtolower($url), 'http://') ? 80 : 443);
        $pin = $host.':'.$port.':'.(str_contains($ip, ':') ? "[$ip]" : $ip);
        try {
            $res = Http::timeout(10)->connectTimeout(5)->withoutRedirecting()->asJson()
                ->withOptions(['curl' => [CURLOPT_RESOLVE => [$pin]]])
                ->post($url, self::payload(self::kind($url), $title, $text));
        } catch (Throwable $e) {
            return mb_substr($e->getMessage(), 0, 200);
        }

        return $res->successful() ? null : 'The webhook answered '.$res->status().($res->body() !== '' ? ': '.mb_substr(strip_tags($res->body()), 0, 200) : '');
    }
}

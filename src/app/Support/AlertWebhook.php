<?php

namespace App\Support;

use App\Models\Setting;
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

    /** Post to the saved URL (or $url). Returns null on success, else why it failed. */
    public static function send(string $title, string $text, ?string $url = null): ?string
    {
        $url ??= self::url();
        if (! $url) {
            return 'No webhook is set up.';
        }
        try {
            $res = Http::timeout(10)->connectTimeout(5)->withoutRedirecting()->asJson()
                ->post($url, self::payload(self::kind($url), $title, $text));
        } catch (Throwable $e) {
            return mb_substr($e->getMessage(), 0, 200);
        }

        return $res->successful() ? null : 'The webhook answered '.$res->status().($res->body() !== '' ? ': '.mb_substr(strip_tags($res->body()), 0, 200) : '');
    }
}

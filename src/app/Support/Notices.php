<?php

namespace App\Support;

use App\Models\Notice;
use App\Models\Site;

/**
 * Keeps a site's notices of one kind in step with what a check found this
 * run: new findings open a notice, findings that went away resolve theirs,
 * and a dismissed notice comes back only if it got clearly worse since.
 */
class Notices
{
    /** Dismissed notices come back when the number gets this much worse again. */
    public const WORSE_AGAIN = 0.2;

    /** Resolved and dismissed notices are kept this long, for the history. */
    public const KEEP_DAYS = 30;

    /**
     * @param  array<string, array{level: string, title: string, detail: string, href: ?string, value: float, data?: array}>  $found  keyed by a stable key
     */
    public static function sync(Site $site, string $kind, array $found, ?int $now = null): void
    {
        $now = now()->setTimestamp($now ?? time());
        $existing = Notice::where('site_id', $site->id)->where('kind', $kind)->get()->keyBy('key');

        foreach ($found as $key => $f) {
            $n = $existing[$key] ?? new Notice(['site_id' => $site->id, 'kind' => $kind, 'key' => $key, 'first_seen_at' => $now]);
            if ($n->exists && $n->resolved_at) {
                // Back after recovering: a fresh notice.
                $n->fill(['first_seen_at' => $now, 'resolved_at' => null, 'dismissed_at' => null, 'dismissed_by' => null, 'dismissed_value' => null]);
            }
            if ($n->dismissed_at && $n->dismissed_value !== null && $f['value'] >= $n->dismissed_value * (1 + self::WORSE_AGAIN)) {
                $n->fill(['dismissed_at' => null, 'dismissed_by' => null, 'dismissed_value' => null]);
            }
            $n->fill([
                'level' => $f['level'], 'title' => mb_substr($f['title'], 0, 255), 'detail' => mb_substr($f['detail'], 0, 500),
                'href' => $f['href'] ?? null, 'value' => $f['value'], 'data' => $f['data'] ?? null, 'last_seen_at' => $now,
            ])->save();
        }

        Notice::where('site_id', $site->id)->where('kind', $kind)->whereNull('resolved_at')
            ->whereNotIn('key', array_map('strval', array_keys($found)))->update(['resolved_at' => $now]);

        Notice::where('site_id', $site->id)->where('kind', $kind)
            ->where('last_seen_at', '<', $now->copy()->subDays(self::KEEP_DAYS))->delete();
    }

    /** Open notices per site id, for the sites list. */
    public static function counts(): array
    {
        return Notice::open()->selectRaw('site_id, count(*) AS n')->groupBy('site_id')->pluck('n', 'site_id')->map(fn ($n) => (int) $n)->all();
    }
}

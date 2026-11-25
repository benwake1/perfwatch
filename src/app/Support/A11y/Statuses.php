<?php

namespace App\Support\A11y;

use App\Models\A11yIssueStatus;

/**
 * Issue statuses: someone is fixing it, it isn't a real problem (a false
 * positive: left out of the grade and the release check), or it's accepted
 * for now (graded, but doesn't stop a release). Keyed by the issue id the
 * list shows, so a status follows the issue from scan to scan.
 */
class Statuses
{
    public const ALL = [
        'in_progress' => 'Being fixed',
        'false_positive' => 'Not a real problem',
        'accepted' => 'Accepted for now',
    ];

    /** Issues the grade leaves out. */
    public const NOT_GRADED = ['false_positive'];

    /** Issues that don't stop a release. */
    public const NOT_BLOCKING = ['false_positive', 'accepted'];

    /** @return array<string, array{status: string, label: string, note: ?string, by: ?string, at: string, assignee: ?array{id: int, name: string}}> */
    public static function forSite(int $siteId): array
    {
        return A11yIssueStatus::where('site_id', $siteId)->with(['user:id,name', 'assignee:id,name'])->get()
            ->mapWithKeys(fn ($s) => [$s->issue_key => ['status' => $s->status, 'label' => self::ALL[$s->status] ?? $s->status,
                'note' => $s->note, 'by' => $s->user?->name, 'at' => $s->updated_at->format('j M Y'),
                'assignee' => $s->assignee ? ['id' => $s->assignee->id, 'name' => $s->assignee->name] : null]])->all();
    }

    /** @return list<string> issue keys with one of these statuses */
    public static function keys(int $siteId, array $statuses): array
    {
        return A11yIssueStatus::where('site_id', $siteId)->whereIn('status', $statuses)->pluck('issue_key')->all();
    }
}

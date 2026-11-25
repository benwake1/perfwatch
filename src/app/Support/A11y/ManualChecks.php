<?php

namespace App\Support\A11y;

use App\Models\A11yManualCheck;
use App\Models\LabTask;

/**
 * Results people record for success criteria automated checks can't decide
 * (are the captions right, does the link text make sense, does the focus
 * order follow the page). A result counts for the scan it was recorded
 * against and later ones, for a year: pages change, so it has to be checked
 * again. Automation wins: a criterion the scan finds failing stays failing
 * whatever was recorded by hand.
 */
class ManualChecks
{
    public const RESULTS = ['pass' => 'Passes', 'fail' => 'Fails', 'na' => 'Not on these pages'];

    /** Months a result by hand counts for. */
    public const MONTHS = 12;

    /**
     * Every result recorded for a site, by criterion, and whether it counts for this scan.
     *
     * @return array<string, array{result: string, impact: ?string, note: ?string, by: ?string, at: string, expires: string, applies: bool, expired: bool}>
     */
    public static function forSite(int $siteId, ?LabTask $task = null): array
    {
        return A11yManualCheck::where('site_id', $siteId)->with('user:id,name')->get()
            ->mapWithKeys(fn ($m) => [$m->criterion => [
                'result' => $m->result, 'impact' => $m->impact, 'note' => $m->note, 'by' => $m->user?->name,
                'at' => $m->updated_at->format('j M Y'), 'expires' => $m->updated_at->copy()->addMonths(self::MONTHS)->format('j M Y'),
                'applies' => $task ? self::applies($m, $task) : false,
                'expired' => $m->updated_at->copy()->addMonths(self::MONTHS)->isPast(),
            ]])->all();
    }

    /** The results that count for a scan, for grading: criterion → result and impact. */
    public static function forTask(LabTask $task): array
    {
        return array_map(fn ($m) => ['result' => $m['result'], 'impact' => $m['impact']],
            array_filter(self::forSite($task->site_id, $task), fn ($m) => $m['applies']));
    }

    public static function applies(A11yManualCheck $m, LabTask $task): bool
    {
        return $task->created_at->gte($m->applies_from) && $task->created_at->lte($m->updated_at->copy()->addMonths(self::MONTHS));
    }
}

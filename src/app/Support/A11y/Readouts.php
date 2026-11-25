<?php

namespace App\Support\A11y;

use App\Models\LabTask;
use App\Support\ClickHouse;
use Throwable;

/**
 * What a screen reader would say on a page (Guidepup's Virtual Screen Reader,
 * run by the lab worker), and a summary of it: the headings outline, landmarks,
 * controls with no name and vague link text. The summary is hints for a person to
 * check, not part of the grade: axe already grades what can be decided automatically.
 */
class Readouts
{
    /** The worker stops reading after this many lines. */
    public const MAX_LINES = 1500;

    public const LANDMARKS = ['banner', 'navigation', 'main', 'contentinfo', 'complementary', 'search', 'region', 'form'];

    /** Roles a screen reader announces with nothing after them when the element has no name. */
    public const NAMEABLE = ['link', 'button', 'image', 'img', 'textbox', 'searchbox', 'combobox', 'listbox', 'checkbox', 'radio',
        'switch', 'slider', 'spinbutton', 'menuitem', 'tab', 'figure', 'dialog'];

    /** State words read after a role or name, ignored when asking "did it have a name?". */
    private const STATES = ['required', 'checked', 'not checked', 'partially checked', 'expanded', 'collapsed', 'disabled', 'pressed',
        'not pressed', 'selected', 'not selected', 'invalid', 'read only', 'current page', 'current', 'busy', 'has popup'];

    /** Link text that says nothing out of context (WCAG 2.4.4). */
    private const VAGUE = ['click here', 'here', 'read more', 'more', 'learn more', 'find out more', 'continue', 'details', 'more info',
        'more information', 'link', 'this', 'go', 'view', 'view more', 'see more'];

    /** Pages in a scan with a screen reader view, by URL then device. */
    public static function pages(LabTask $task, ClickHouse $ch): array
    {
        try {
            return array_map(fn ($r) => ['url' => $r['url'], 'devices' => array_values(array_intersect(['desktop', 'mobile'], $r['devices']))],
                $ch->select('SELECT url, groupUniqArray(device) AS devices FROM a11y_readouts
                    WHERE site_id = {site:UInt32} AND task_id = {task:String} GROUP BY url ORDER BY url LIMIT 2000',
                    ['site' => $task->site_id, 'task' => $task->id]));
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    /** The lines read out on one page and device, or null when there's none. */
    public static function lines(LabTask $task, ClickHouse $ch, string $url, string $device): ?array
    {
        $r = $ch->select('SELECT lines FROM a11y_readouts WHERE site_id = {site:UInt32} AND task_id = {task:String}
            AND url = {url:String} AND device = {device:String} ORDER BY run_at DESC LIMIT 1',
            ['site' => $task->site_id, 'task' => $task->id, 'url' => $url, 'device' => $device])[0] ?? null;

        return $r ? array_values(array_map('strval', $r['lines'])) : null;
    }

    /** Headings, landmarks, counts and the things worth a person's look. */
    public static function summarise(array $lines): array
    {
        $headings = $landmarks = $unnamed = $vague = [];
        $counts = ['links' => 0, 'buttons' => 0, 'fields' => 0, 'images' => 0, 'headings' => 0];

        foreach ($lines as $line) {
            if (str_starts_with($line, 'end of ')) {
                continue;
            }
            if (preg_match('/^heading(?:, (.*))?, level (\d)$/', $line, $m)) {
                $headings[] = ['text' => $m[1], 'level' => (int) $m[2]];
                $counts['headings']++;

                continue;
            }
            $parts = explode(', ', $line);
            $role = array_shift($parts);
            if (in_array($role, self::LANDMARKS, true)) {
                $landmarks[] = ['role' => $role, 'name' => implode(', ', $parts)];

                continue;
            }
            $name = implode(', ', array_filter($parts, fn ($p) => ! in_array($p, self::STATES, true)));
            match ($role) {
                'link' => $counts['links']++,
                'button' => $counts['buttons']++,
                'textbox', 'searchbox', 'combobox', 'listbox', 'checkbox', 'radio', 'switch', 'slider', 'spinbutton' => $counts['fields']++,
                'image', 'img' => $counts['images']++,
                default => null,
            };
            if (in_array($role, self::NAMEABLE, true) && $name === '') {
                $unnamed[$role] = ($unnamed[$role] ?? 0) + 1;
            }
            if ($role === 'link' && $name !== '') {
                $key = mb_strtolower(preg_replace('/^\s+|[\s.…>›→]+$/u', '', $name));
                if (in_array($key, self::VAGUE, true)) {
                    $vague[$key] ??= ['text' => $name, 'n' => 0];
                    $vague[$key]['n']++;
                }
            }
        }

        $notes = [];
        if (! array_filter($landmarks, fn ($l) => $l['role'] === 'main')) {
            $notes[] = 'No main landmark, so screen reader users can’t jump straight to the content.';
        }
        $h1 = count(array_filter($headings, fn ($h) => $h['level'] === 1));
        if ($h1 === 0) {
            $notes[] = 'No level 1 heading, so the page has no announced title in its outline.';
        } elseif ($h1 > 1) {
            $notes[] = "$h1 level 1 headings. One is usual, naming what the page is about.";
        }
        $prev = 0;
        foreach ($headings as $h) {
            if ($prev && $h['level'] > $prev + 1) {
                $notes[] = "The outline skips from level $prev to level {$h['level']} at “".($h['text'] ?: 'a heading with no text').'”.';
                break;
            }
            $prev = $h['level'];
        }
        if ($empty = count(array_filter($headings, fn ($h) => $h['text'] === ''))) {
            $notes[] = "$empty ".($empty === 1 ? 'heading has' : 'headings have').' no text.';
        }
        $navs = array_count_values(array_map(fn ($l) => $l['name'], array_filter($landmarks, fn ($l) => $l['role'] === 'navigation')));
        if (array_sum($navs) > 1 && max($navs) > 1) {
            $notes[] = array_sum($navs).' navigation landmarks without distinct names, so they all sound the same. Label each (e.g. “Main”, “Footer”).';
        }
        foreach ($unnamed as $role => $n) {
            $notes[] = "$n ".($n === 1 ? "$role is" : self::plural($role).' are').' read out with no name: a screen reader just says “'.$role.'”.';
        }
        if ($vague) {
            $notes[] = 'Links that don’t say where they go out of context: '.implode(', ', array_map(fn ($v) => "“{$v['text']}”".($v['n'] > 1 ? " ×{$v['n']}" : ''), array_values($vague))).'.';
        }
        if (count($lines) >= self::MAX_LINES) {
            $notes[] = 'Only the first '.number_format(self::MAX_LINES).' lines were read; the page goes on after that.';
        }

        return ['headings' => $headings, 'landmarks' => $landmarks, 'counts' => $counts, 'notes' => $notes, 'lines' => count($lines)];
    }

    private static function plural(string $role): string
    {
        return match ($role) {
            'switch' => 'switches',
            'listbox' => 'listboxes',
            'textbox' => 'textboxes',
            'searchbox' => 'searchboxes',
            'combobox' => 'comboboxes',
            'checkbox' => 'checkboxes',
            default => $role.'s',
        };
    }
}

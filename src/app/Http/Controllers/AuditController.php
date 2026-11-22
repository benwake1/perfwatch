<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Site;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** The audit log page (admins only): who changed what, newest first. */
class AuditController extends Controller
{
    public function index(Request $request)
    {
        $f = $request->validate([
            'user' => ['nullable', 'string', 'max:20'],
            'site' => ['nullable', 'integer'],
            'action' => ['nullable', 'string', 'max:60', 'regex:/^[a-z_.]+$/'],
        ]);

        $q = AuditLog::query()->with('user:id,name')->orderByDesc('id');
        if (($f['user'] ?? '') === 'none') {
            $q->whereNull('user_id');
        } elseif (! empty($f['user'])) {
            $q->where('user_id', (int) $f['user']);
        }
        if (! empty($f['site'])) {
            $q->where('site_id', (int) $f['site']);
        }
        if (! empty($f['action'])) {
            // "site" matches every site.* action; a full name matches just that one.
            $f['action'] === 'site' || ! str_contains($f['action'], '.')
                ? $q->where('action', 'like', $f['action'].'.%')
                : $q->where('action', $f['action']);
        }

        $siteNames = Site::pluck('name', 'id');

        $page = $q->paginate(50)->withQueryString();
        $rows = $page->getCollection()->map(fn (AuditLog $l) => [
            'id' => $l->id,
            'at' => $l->created_at->format('j M Y, H:i:s'),
            'ago' => $l->created_at->diffForHumans(),
            'user' => $l->user?->name ?? ($l->user_id ? "User #{$l->user_id} (removed)" : 'System'),
            'action' => $l->action,
            'subject' => $l->subject_label ?: ($l->subject_type ? "{$l->subject_type} #{$l->subject_id}" : null),
            'site' => $l->site_id ? ($siteNames[$l->site_id] ?? "Site #{$l->site_id} (removed)") : null,
            'changes' => $l->changes ?: null,
            'ip' => $l->ip,
            'agent' => $l->user_agent,
        ])->values();

        return Inertia::render('Audit', [
            'rows' => $rows,
            'page' => ['current' => $page->currentPage(), 'last' => $page->lastPage(), 'total' => $page->total(),
                'prev' => $page->previousPageUrl() ? $this->rel($page->previousPageUrl()) : null,
                'next' => $page->nextPageUrl() ? $this->rel($page->nextPageUrl()) : null],
            'filters' => ['user' => $f['user'] ?? '', 'site' => (string) ($f['site'] ?? ''), 'action' => $f['action'] ?? ''],
            'users' => User::orderBy('name')->get(['id', 'name'])->map(fn ($u) => ['id' => (string) $u->id, 'name' => $u->name])->values(),
            'sites' => $siteNames->map(fn ($n, $id) => ['id' => (string) $id, 'name' => $n])->sortBy('name')->values(),
            'actions' => AuditLog::query()->distinct()->orderBy('action')->pluck('action')->values(),
            'retentionDays' => (int) config('perf.audit_retention_days', 365),
            'url' => route('audit', [], false),
        ]);
    }

    private function rel(string $url): string
    {
        $query = parse_url($url, PHP_URL_QUERY);

        return (string) parse_url($url, PHP_URL_PATH).($query ? "?$query" : '');
    }
}

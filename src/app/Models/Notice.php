<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Something in a site worth a look, shown in the dashboard until it recovers or someone dismisses it. */
class Notice extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'value' => 'float',
            'dismissed_value' => 'float',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'resolved_at' => 'datetime',
            'dismissed_at' => 'datetime',
        ];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function dismisser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dismissed_by');
    }

    /** Still a problem, and nobody has said "got it". */
    public function scopeOpen(Builder $q): Builder
    {
        return $q->whereNull('resolved_at')->whereNull('dismissed_at');
    }

    /** For the dashboard. */
    public function props(Site $site): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'level' => $this->level,
            'title' => $this->title,
            'detail' => $this->detail,
            'href' => $this->href,
            'since' => $this->first_seen_at->diffForHumans(),
            'dismissUrl' => route('notice.dismiss', [$site, $this], false),
        ];
    }
}

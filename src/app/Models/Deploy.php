<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A marker on the charts: a release from CI, or a note someone added. */
class Deploy extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['deployed_at' => 'datetime', 'reviewed_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function isNote(): bool
    {
        return $this->kind === 'note';
    }

    /** For the charts: slot label, text and kind. */
    public function marker(\App\Support\Filters $f): array
    {
        return ['t' => $f->bucketLabel($this->deployed_at), 'release' => $this->release, 'kind' => $this->kind ?? 'release'];
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A person's result for one WCAG success criterion on a site. */
class A11yManualCheck extends Model
{
    protected $fillable = ['site_id', 'criterion', 'result', 'impact', 'note', 'user_id', 'applies_from', 'task_id', 'pages', 'tools'];

    protected function casts(): array
    {
        return ['applies_from' => 'datetime', 'pages' => 'array'];
    }

    public function evidence(): HasMany
    {
        return $this->hasMany(A11yEvidence::class, 'manual_check_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A person's result for one WCAG success criterion on a site. */
class A11yManualCheck extends Model
{
    protected $fillable = ['site_id', 'criterion', 'result', 'impact', 'note', 'user_id', 'applies_from'];

    protected function casts(): array
    {
        return ['applies_from' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

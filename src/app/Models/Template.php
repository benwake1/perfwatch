<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Template extends Model
{
    protected $guarded = [];

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** Does this template's pattern match a URL path? */
    public function matches(string $path): bool
    {
        return \App\Support\BeaconRow::matches($this->pattern, $path);
    }
}

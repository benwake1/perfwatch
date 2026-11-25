<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A screenshot backing up a result recorded by hand. */
class A11yEvidence extends Model
{
    protected $table = 'a11y_evidence';

    protected $fillable = ['manual_check_id', 'name', 'mime', 'bytes', 'data', 'user_id'];

    protected $hidden = ['data'];

    public function check(): BelongsTo
    {
        return $this->belongsTo(A11yManualCheck::class, 'manual_check_id');
    }
}

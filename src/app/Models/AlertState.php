<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A lab budget or field target that is currently missed and has been alerted about. */
class AlertState extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['missed_at' => 'datetime'];
    }
}

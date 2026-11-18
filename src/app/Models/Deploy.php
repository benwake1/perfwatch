<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Deploy extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['deployed_at' => 'datetime'];
    }
}

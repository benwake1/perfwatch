<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A scripted journey, such as search, add to basket, checkout. */
class LabFlow extends Model
{
    protected $guarded = [];

    public const ACTIONS = ['visit', 'click', 'type', 'wait'];

    protected function casts(): array
    {
        return ['devices' => 'array', 'steps' => 'array', 'enabled' => 'boolean'];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** The task id its results are stored under. */
    public function taskId(): string
    {
        return 'flow-'.$this->id;
    }

    /** The first page it opens. */
    public function startUrl(): ?string
    {
        foreach ($this->steps ?? [] as $s) {
            if (($s['action'] ?? '') === 'visit') {
                return $s['url'];
            }
        }

        return null;
    }
}

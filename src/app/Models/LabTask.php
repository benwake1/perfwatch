<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A staging check or an experiment; results arrive in ClickHouse lab_task_runs. */
class LabTask extends Model
{
    use HasUuids;

    protected $guarded = [];

    /** A task still waiting after this long has lost a job (a worker restart, say). */
    public const TIMEOUT_MINUTES = 45;

    protected function casts(): array
    {
        return ['spec' => 'array', 'result' => 'array', 'finished_at' => 'datetime', 'expected' => 'integer'];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What people decided about one accessibility issue on a site. */
class A11yIssueStatus extends Model
{
    protected $fillable = ['site_id', 'issue_key', 'status', 'rule', 'note', 'user_id', 'assigned_to'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }
}

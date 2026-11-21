<?php

namespace App\Http\Controllers;

use App\Models\Notice;
use App\Models\Site;
use Illuminate\Http\Request;

/** "Got it" on a dashboard notice: hidden for everyone until it gets clearly worse again. */
class NoticeController extends Controller
{
    public function dismiss(Request $request, Site $site, Notice $notice)
    {
        abort_unless($notice->site_id === $site->id, 404);
        $notice->update(['dismissed_at' => now(), 'dismissed_by' => $request->user()->id, 'dismissed_value' => $notice->value]);

        return back()->with('status', 'Hidden. It comes back if it gets clearly worse.');
    }
}

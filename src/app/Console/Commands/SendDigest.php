<?php

namespace App\Console\Commands;

use App\Mail\WeeklyDigest;
use App\Models\Site;
use App\Models\User;
use App\Support\ClickHouse;
use App\Support\Digest;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

class SendDigest extends Command
{
    protected $signature = 'perf:digest {--user= : Only this email address, even if they haven\'t opted in}';

    protected $description = 'Email the weekly summary to everyone who turned it on';

    public function handle(): int
    {
        $users = $this->option('user')
            ? User::where('email', strtolower($this->option('user')))->get()
            : User::where('digest', true)->get();
        if ($users->isEmpty()) {
            $this->info('Nobody has the weekly email turned on.');

            return self::SUCCESS;
        }
        if (! Digest::mailReady()) {
            $this->warn('Email is not set up (MAIL_MAILER is "'.config('mail.default').'"), so the digest only goes to the log. See DEPLOY.md.');
        }

        $ch = ClickHouse::make();
        // Each site is summarised once, then each person gets the sites they can see.
        $sites = Site::orderBy('name')->get()->mapWithKeys(fn ($s) => [$s->id => Digest::forSite($s, $ch)]);
        foreach ($users as $user) {
            $ids = $user->siteIds();
            $mine = $ids === null ? $sites : $sites->only($ids);
            if ($mine->isEmpty()) {
                continue;
            }
            Mail::to($user)->send(new WeeklyDigest($user, $mine->values()->all()));
            $this->line("Sent to {$user->email}");
        }

        return self::SUCCESS;
    }
}

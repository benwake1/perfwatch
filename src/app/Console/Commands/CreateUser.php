<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\TwoFactor;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class CreateUser extends Command
{
    protected $signature = 'perf:user {email} {--name= : Display name} {--admin : Give the user admin rights}';

    protected $description = 'Add a user, or reset an existing user\'s password, and print a temporary password';

    public function handle(): int
    {
        $email = strtolower($this->argument('email'));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('That is not a valid email address.');

            return self::FAILURE;
        }

        $password = Str::password(16, symbols: false);
        $user = User::firstOrNew(['email' => $email]);
        $isNew = ! $user->exists;

        $user->name = $this->option('name') ?: ($user->name ?: Str::before($email, '@'));
        $user->password = $password;
        if ($this->option('admin') || ! User::where('role', 'admin')->exists()) {
            $user->role = 'admin';
        } elseif ($isNew) {
            $user->role = 'viewer';
        }
        $user->save();
        // This is the way back in for someone locked out, so it clears two-factor too.
        $hadTwoFactor = $user->hasTwoFactor();
        if ($hadTwoFactor || $user->two_factor_secret) {
            TwoFactor::disable($user);
        }

        $this->info(($isNew ? 'Created' : 'Reset password for')." {$user->email} ({$user->role}).");
        $this->line("Temporary password: $password");
        if ($hadTwoFactor) {
            $this->line('Two-factor was turned off. They can set it up again from their account page.');
        }

        return self::SUCCESS;
    }
}

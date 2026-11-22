<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    public const ROLES = ['admin' => 'Admin', 'viewer' => 'Viewer'];

    protected $fillable = ['name', 'email', 'password', 'role', 'digest', 'alerts', 'alert_sites'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'digest' => 'boolean',
            'alerts' => 'boolean',
            'alert_sites' => 'array',
        ];
    }

    protected static function booted(): void
    {
        // AI assistant tokens go with the account.
        static::deleting(fn (User $user) => $user->tokens()->delete());
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    /** Lab tests, checks, experiments and flows: every role may start them today. */
    public function canRunLab(): bool
    {
        return in_array($this->role, ['admin', 'viewer'], true);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    public const ROLES = ['admin' => 'Admin', 'tester' => 'Accessibility tester', 'viewer' => 'Viewer'];

    protected $fillable = ['name', 'email', 'password', 'role', 'digest', 'alerts', 'alert_sites', 'all_sites'];

    protected $hidden = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'digest' => 'boolean',
            'alerts' => 'boolean',
            'alert_sites' => 'array',
            'all_sites' => 'boolean',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'array',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // AI assistant tokens go with the account.
        static::deleting(fn (User $user) => $user->tokens()->delete());
    }

    /** Two-factor is on only once the person has confirmed a code from their app. */
    public function hasTwoFactor(): bool
    {
        return $this->two_factor_secret !== null && $this->two_factor_confirmed_at !== null;
    }

    /** The reset-password email, in PerfWatch's own style. */
    public function sendPasswordResetNotification($token): void
    {
        \Illuminate\Support\Facades\Mail::to($this)->send(new \App\Mail\ResetPassword($this, route('password.reset', ['token' => $token, 'email' => $this->email])));
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    /** Accessibility testers record results by hand and mark issues, without managing the site. */
    public function canTestA11y(): bool
    {
        return in_array($this->role, ['admin', 'tester'], true);
    }

    /** Lab tests, checks, experiments and flows: every role may start them today. */
    public function canRunLab(): bool
    {
        return in_array($this->role, ['admin', 'tester', 'viewer'], true);
    }

    /** The sites picked for this person (only used when all_sites is off). */
    public function sites(): BelongsToMany
    {
        return $this->belongsToMany(Site::class);
    }

    /** Admins, and anyone with "All sites", see every site, including ones added later. */
    public function seesAllSites(): bool
    {
        return $this->isAdmin() || $this->all_sites !== false;
    }

    /** The site ids this person can see, or null for every site. */
    public function siteIds(): ?array
    {
        if ($this->seesAllSites()) {
            return null;
        }

        return $this->siteIdCache ??= $this->sites()->pluck('sites.id')->map(fn ($id) => (int) $id)->all();
    }

    private ?array $siteIdCache = null;

    public function canSee(Site|int $site): bool
    {
        $ids = $this->siteIds();

        return $ids === null || in_array($site instanceof Site ? $site->id : $site, $ids, true);
    }
}

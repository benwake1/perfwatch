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

    public const ROLES = ['admin' => 'Admin', 'viewer' => 'Viewer'];

    protected $fillable = ['name', 'email', 'password', 'role', 'digest', 'alerts', 'alert_sites', 'all_sites'];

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
            'all_sites' => 'boolean',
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

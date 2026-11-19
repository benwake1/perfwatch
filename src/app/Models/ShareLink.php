<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** A read-only link to one site's dashboard. Only the token's hash is stored. */
class ShareLink extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'last_used_at' => 'datetime'];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Create a link and return [model, token]. The token is not stored, so show it now. */
    public static function issue(Site $site, string $label, ?\DateTimeInterface $expires = null, ?User $by = null): array
    {
        $token = Str::random(40);
        $link = self::create([
            'site_id' => $site->id, 'token_hash' => hash('sha256', $token), 'label' => $label,
            'expires_at' => $expires, 'created_by' => $by?->id,
        ]);

        return [$link, $token];
    }

    public static function findActive(string $token): ?self
    {
        $link = self::where('token_hash', hash('sha256', $token))->first();

        return $link && $link->isActive() ? $link : null;
    }

    public function isActive(): bool
    {
        return $this->expires_at === null || $this->expires_at->isFuture();
    }
}

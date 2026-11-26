<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Site extends Model
{
    protected $guarded = [];

    /** Query-string parameters kept on stored URLs for new sites: campaign tags and pagination. */
    public const DEFAULT_QUERY_PARAMS = ['utm_*', 'page', 'p'];

    protected $hidden = ['deploy_token', 'crux_key', 'staging_auth', 'alert_webhook'];

    protected function casts(): array
    {
        return [
            'crux_key' => 'encrypted',
            'alert_webhook' => 'encrypted',
            'sample_rate' => 'float',
            'lab_urls' => 'array',
            'lab_devices' => 'array',
            'competitors' => 'array',
            'psi_enabled' => 'boolean',
            'lab_competitors' => 'boolean',
            'lab_competitors_desktop' => 'boolean',
            'targets' => 'array',
            'query_params' => 'array',
            'conversions_enabled' => 'boolean',
            'capture_console' => 'boolean',
            'spa_enabled' => 'boolean',
            'uptime_enabled' => 'boolean',
            'status_page_enabled' => 'boolean',
            'status_page_response_times' => 'boolean',
            'status_page_indexable' => 'boolean',
            'uptime_changed_at' => 'datetime',
            'uptime_checked_at' => 'datetime',
            'lab_auto_urls' => 'array',
            'cert_expires_at' => 'datetime',
            'cert_checked_at' => 'datetime',
            'report_recipients' => 'array',
            'exclude' => 'array',
            'lab_last_queued_at' => 'datetime',
            'lab_budgets' => 'array',
            'staging_hosts' => 'array',
            'staging_auth' => 'encrypted:array',
            'a11y_laws' => 'array',
            'a11y_urls' => 'array',
            'a11y_weekly' => 'boolean',
            'a11y_shared' => 'boolean',
            'a11y_interact' => 'boolean',
            'a11y_flashes' => 'boolean',
            'a11y_on_release' => 'boolean',
            'a11y_absent' => 'array',
            'a11y_last_queued_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Site $site) {
            $site->public_key ??= Str::lower(Str::random(20));
            $site->deploy_token ??= Str::random(48);
            $site->lab_devices ??= ['mobile', 'desktop'];
            $site->query_params ??= self::DEFAULT_QUERY_PARAMS;
            $site->origin = rtrim($site->origin, '/');
        });
    }

    /** Only the sites this person may see (all of them for admins and "All sites" accounts). */
    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        $ids = $user?->siteIds();

        return $ids === null ? $query : $query->whereKey($ids);
    }

    public function templates(): HasMany
    {
        return $this->hasMany(Template::class)->orderBy('position')->orderBy('id');
    }

    public function deploys(): HasMany
    {
        return $this->hasMany(Deploy::class);
    }

    public function flows(): HasMany
    {
        return $this->hasMany(LabFlow::class)->orderBy('name');
    }

    public function shareLinks(): HasMany
    {
        return $this->hasMany(ShareLink::class)->latest();
    }

    /** Performance targets, each ['type' => page type or '*', 'metric' => 'lcp', 'value' => 2000]. */
    public function targetList(): array
    {
        return array_values(array_filter($this->targets ?? [], fn ($t) => isset($t['type'], $t['metric'], $t['value'])));
    }

    public function host(): string
    {
        return (string) parse_url($this->origin, PHP_URL_HOST);
    }

    /** The one-line install snippet. Works pasted into HTML, a tag manager or a CMS. */
    public function snippet(string $baseUrl): string
    {
        $query = 'key='.$this->public_key;
        if ($this->sample_rate < 1) {
            $query .= '&sample='.rtrim(rtrim(number_format($this->sample_rate, 3, '.', ''), '0'), '.');
        }
        if ($this->conversions_enabled) {
            $query .= '&conv=1';
        }
        if ($this->capture_console) {
            $query .= '&console=1';
        }
        if ($this->spa_enabled) {
            $query .= '&spa=1';
        }

        return sprintf('<script async src="%s/rum.js?%s"></script>', rtrim($baseUrl, '/'), $query);
    }
}

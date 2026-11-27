<?php

namespace App\Mail;

use App\Support\Brand;
use App\Models\User;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Monday summary: Core Web Vitals per site for the last 7 days, and what needs attention. */
class WeeklyDigest extends Mailable
{
    /** @param  array<int, array>  $sites  from Digest::forSite() */
    public function __construct(public User $user, public array $sites) {}

    public function envelope(): Envelope
    {
        $failing = count(array_filter($this->sites, fn ($s) => self::assessment($s['summary']) === 'poor'));

        return new Envelope(subject: Brand::name().' weekly: '.($failing
            ? "$failing of ".count($this->sites).' '.(count($this->sites) === 1 ? 'site fails' : 'sites fail').' Core Web Vitals'
            : (count($this->sites) === 1 ? $this->sites[0]['site']->name.' passes Core Web Vitals' : 'all sites pass Core Web Vitals')));
    }

    public function content(): Content
    {
        return new Content(view: 'perf.mail.digest');
    }

    /** 'good', 'poor' or 'none' (not enough data), as on the overview. */
    public static function assessment(array $summary): string
    {
        $ratings = [];
        foreach (['lcp', 'inp', 'cls'] as $m) {
            if (! ($summary[$m.'_n'] ?? 0)) {
                return 'none';
            }
            $ratings[] = \App\Support\Fmt::rating($m, $summary[$m]);
        }

        return count(array_filter($ratings, fn ($r) => $r === 'good')) === 3 ? 'good' : 'poor';
    }
}

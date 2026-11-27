<?php

namespace App\Mail;

use App\Support\Brand;
use App\Models\User;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** The link to choose a new password. */
class ResetPassword extends Mailable
{
    public function __construct(public User $user, public string $url) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Reset your '.Brand::name().' password');
    }

    public function content(): Content
    {
        return new Content(view: 'perf.mail.reset', with: ['minutes' => (int) config('auth.passwords.users.expire', 60)]);
    }
}

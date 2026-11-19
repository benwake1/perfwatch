@extends('perf.layout')
@section('title', 'Your account · PerfWatch')

@section('content')
<h1>Your account</h1>
<p class="sub">{{ $user->name }} · {{ $user->email }} · {{ \App\Models\User::ROLES[$user->role] ?? $user->role }}</p>

@if ($errors->any())
  <div class="error">@foreach ($errors->all() as $e) {{ $e }}<br> @endforeach</div>
@endif

<section class="panel">
  <h2>Weekly email</h2>
  <p class="sub">A short summary every Monday: Core Web Vitals for each site over the last 7 days, targets, and what needs attention. <a href="{{ route('account.digest.preview') }}" target="_blank">Preview it</a></p>
  @unless (\App\Support\Digest::mailReady())
    <p class="hint">Email isn't set up on this server yet, so nothing is sent until an admin adds the <code>MAIL_*</code> settings (see DEPLOY.md).</p>
  @endunless
  <form method="post" action="{{ route('account.digest') }}" class="form">
    @csrf @method('PUT')
    <label class="inline" style="font-weight:400"><input type="hidden" name="digest" value="0"><input type="checkbox" name="digest" value="1" @checked($user->digest) onchange="this.form.submit()"> Email me the weekly summary at {{ $user->email }}</label>
  </form>
</section>

<section class="panel">
  <h2>Change password</h2>
  <form method="post" action="{{ route('account.password') }}" class="form">
    @csrf @method('PUT')
    <label>Current password <input name="current_password" type="password" required autocomplete="current-password"></label>
    <label>New password <input name="password" type="password" required minlength="10" autocomplete="new-password"><span class="hint">At least 10 characters.</span></label>
    <label>Confirm new password <input name="password_confirmation" type="password" required minlength="10" autocomplete="new-password"></label>
    <div><button type="submit" class="primary">Change password</button></div>
  </form>
</section>
@endsection

@extends('perf.layout')
@section('title', 'Your account · PerfWatch')

@section('content')
<h1>Your account</h1>
<p class="sub">{{ $user->name }} · {{ $user->email }} · {{ \App\Models\User::ROLES[$user->role] ?? $user->role }}</p>

@if ($errors->any())
  <div class="error">@foreach ($errors->all() as $e) {{ $e }}<br> @endforeach</div>
@endif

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

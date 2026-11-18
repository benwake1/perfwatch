@extends('perf.layout')
@section('title', 'Set up PerfWatch')

@section('content')
<div class="authcard">
  <h1>Welcome to PerfWatch</h1>
  <p class="sub">Create the first admin account. You can add your team from the Users page afterwards.</p>

  @if ($errors->any())
    <div class="error">@foreach ($errors->all() as $e) {{ $e }}<br> @endforeach</div>
  @endif

  <form method="post" action="{{ route('setup') }}" class="form">
    @csrf
    <label>Your name
      <input name="name" required maxlength="100" autofocus value="{{ old('name') }}">
    </label>
    <label>Email
      <input name="email" type="email" required autocomplete="username" value="{{ old('email') }}">
    </label>
    <label>Password
      <input name="password" type="password" required minlength="10" autocomplete="new-password">
      <span class="hint">At least 10 characters.</span>
    </label>
    <label>Confirm password
      <input name="password_confirmation" type="password" required minlength="10" autocomplete="new-password">
    </label>
    <button type="submit" class="primary">Create admin account</button>
  </form>
</div>
@endsection

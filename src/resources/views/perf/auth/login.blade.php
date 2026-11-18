@extends('perf.layout')
@section('title', 'Sign in · PerfWatch')

@section('content')
<div class="authcard">
  <h1>Sign in</h1>
  <p class="sub">Real-user, lab and CrUX performance for your sites.</p>

  @if ($errors->any())
    <div class="error">{{ $errors->first() }}</div>
  @endif

  @if ($providers)
    <div class="sso">
      @foreach ($providers as $p)
        <a class="ssobtn" href="{{ route('sso.redirect', $p) }}">Continue with {{ \App\Support\Sso::LABELS[$p] }}</a>
      @endforeach
    </div>
    <div class="divider"><span>or use your email</span></div>
  @endif

  <form method="post" action="{{ route('login') }}" class="form">
    @csrf
    <label>Email
      <input name="email" type="email" required autofocus autocomplete="username" value="{{ old('email') }}">
    </label>
    <label>Password
      <input name="password" type="password" required autocomplete="current-password">
    </label>
    <label class="check"><input type="checkbox" name="remember" value="1" checked> Keep me signed in</label>
    <button type="submit" class="primary">Sign in</button>
  </form>
  <p class="hint" style="margin-top:16px">No account? Ask a PerfWatch admin to add you.</p>
</div>
@endsection

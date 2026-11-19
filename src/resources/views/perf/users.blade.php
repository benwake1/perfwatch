@extends('perf.layout')
@section('title', 'Users · PerfWatch')

@section('content')
<h1>Users</h1>
<p class="sub">Admins add sites, change settings and manage users. Viewers see every dashboard and can run lab tests.</p>

@if ($errors->any())
  <div class="error">{{ $errors->first() }}</div>
@endif

<section class="panel">
  <table>
    <thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Last sign-in</th><th></th></tr></thead>
    <tbody>
    @foreach ($users as $u)
      <tr>
        <td><strong>{{ $u->name }}</strong>@if ($u->is(auth()->user()))<span class="tag">you</span>@endif</td>
        <td>{{ $u->email }}</td>
        <td>
          <form method="post" action="{{ route('user.update', $u) }}" class="inline">
            @csrf @method('PUT')
            <select name="role" onchange="this.form.submit()" aria-label="Role for {{ $u->name }}">
              @foreach (\App\Models\User::ROLES as $value => $label)
                <option value="{{ $value }}" @selected($u->role === $value)>{{ $label }}</option>
              @endforeach
            </select>
          </form>
        </td>
        <td style="color:var(--muted)">{{ $u->last_login_at ? $u->last_login_at->diffForHumans() : 'Never' }}</td>
        <td class="num">
          @unless ($u->is(auth()->user()))
            <form method="post" action="{{ route('user.destroy', $u) }}" onsubmit="return confirm('Remove {{ addslashes($u->name) }}?')">
              @csrf @method('DELETE')<button type="submit" class="sm danger">Remove</button>
            </form>
          @endunless
        </td>
      </tr>
    @endforeach
    </tbody>
  </table>
</section>

<section class="panel">
  <h2>Add a person</h2>
  <p class="sub">They get a temporary password, shown once after you add them.@if ($providers) They can also sign in with {{ collect($providers)->map(fn ($p) => \App\Support\Sso::LABELS[$p])->join(' or ') }} using this email.@endif</p>
  <form method="post" action="{{ route('user.store') }}" class="form row">
    @csrf
    <label>Name <input name="name" required maxlength="100" value="{{ old('name') }}"></label>
    <label>Email <input name="email" type="email" required value="{{ old('email') }}"></label>
    <label style="flex:0 1 140px">Role
      <select name="role">
        @foreach (\App\Models\User::ROLES as $value => $label)
          <option value="{{ $value }}" @selected(old('role', 'viewer') === $value)>{{ $label }}</option>
        @endforeach
      </select>
    </label>
    <div><button type="submit" class="primary">Add person</button></div>
  </form>
</section>

<section class="panel">
  <h2>Single sign-on</h2>
  @if ($providers)
    <p class="sub" style="margin:0">Enabled: {{ collect($providers)->map(fn ($p) => \App\Support\Sso::LABELS[$p])->join(', ') }}.
      @if ($domains)
        Anyone with an email at {{ implode(', ', $domains) }} gets a viewer account the first time they sign in.
      @else
        Only people already added here can sign in with it. Set <code>SSO_ALLOWED_DOMAINS</code> in <code>.env</code> to let your whole company in.
      @endif
    </p>
  @else
    <p class="sub" style="margin:0">Off. To let people sign in with Google or GitHub, set <code>GOOGLE_CLIENT_ID</code> and <code>GOOGLE_CLIENT_SECRET</code> (or the <code>GITHUB_</code> pair) in <code>.env</code> and run <code>docker compose up -d</code>. Use <code>{{ rtrim(config('app.url'), '/') }}/auth/google/callback</code> as the redirect URL.</p>
  @endif
</section>
@endsection

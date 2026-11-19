@extends('perf.layout')
@section('title', 'Settings · PerfWatch')

@section('content')
<h1>Settings</h1>
<p class="sub">Settings that apply to every site: <a href="#backups">backups</a>, <a href="#email">email</a> and the Google CrUX key.</p>

@if ($errors->any())
  <div class="error">@foreach ($errors->all() as $e) {{ $e }}<br> @endforeach</div>
@endif

<section class="panel">
  <h2>Google CrUX API key</h2>
  <p class="sub">CrUX is Google's field data from Chrome users, the data Search uses for Core Web Vitals. A key is free: create one in a Google Cloud project with the <a href="https://developer.chrome.com/docs/crux/guides/crux-api" target="_blank" rel="noopener">Chrome UX Report API</a> enabled. Data is pulled once a day. Sites with Google PageSpeed Insights turned on use the same key, so it also needs the PageSpeed Insights API allowed.</p>
  <p class="sub">This is the default for every site. To keep a client's usage in their own Google Cloud project, give that site its own key in its settings instead.</p>

  <p>
    @switch($cruxSource)
      @case('settings') <strong>Saved key in use</strong> <code>{{ $cruxMasked }}</code> @break
      @case('env') <strong>Using <code>CRUX_API_KEY</code> from .env</strong> <code>{{ $cruxMasked }}</code>. Saving a key here replaces it. @break
      @default <strong>No default key.</strong> Only sites with their own key get CrUX data.
    @endswitch
  </p>

  <form method="post" action="{{ route('settings.update') }}" class="form">
    @csrf @method('PUT')
    <label>{{ $cruxSource ? 'Replace the key' : 'API key' }}
      <input name="crux_key" type="password" autocomplete="off" spellcheck="false" maxlength="200" placeholder="{{ $cruxSource ? 'Leave empty to keep the current key' : 'AIza…' }}">
      <span class="hint">It's checked with Google before it's saved, then stored encrypted.</span>
    </label>
    @if ($cruxSource === 'settings')
      <label class="inline" style="font-weight:400"><input type="checkbox" name="crux_remove" value="1"> Remove the saved key</label>
    @endif
    <div><button type="submit" class="primary">Save</button></div>
  </form>
</section>

@php
  $kb = fn ($b) => $b >= 1048576 ? round($b / 1048576, 1).' MB' : max(1, round($b / 1024)).' KB';
@endphp
<section class="panel" id="backups">
  <h2>Backups</h2>
  <p class="sub">Every night PerfWatch saves the database (sites, users, settings) and all performance data on this server, keeping the last {{ $backup['keep'] }}. A copy somewhere else means you can recover if the server itself is lost.</p>

  <div class="status {{ $backupLast ? ($backupLast['ok'] ? 'ok' : 'bad') : 'wait' }}" style="margin-bottom:14px">
    <span class="icon {{ $backupLast ? ($backupLast['ok'] ? 'good' : 'poor') : 'none' }}" aria-hidden="true">{{ $backupLast ? ($backupLast['ok'] ? '✓' : '✕') : '·' }}</span>
    <div>
      @if (! $backupLast)
        <strong>No backup yet.</strong> The first one runs tonight, or now with the button.
      @elseif ($backupLast['ok'])
        <strong>Last backup {{ \Illuminate\Support\Carbon::parse($backupLast['at'])->diffForHumans() }}</strong>, {{ $kb($backupLast['size']) }},
        {{ $backupLast['uploaded'] ? 'copied to '.$backupLast['uploaded'] : 'on this server only' }}.
      @else
        <strong>The last backup failed</strong> ({{ \Illuminate\Support\Carbon::parse($backupLast['at'])->diffForHumans() }}): {{ $backupLast['error'] }}
      @endif
      @if ($backupLocal)<br><span class="hint">{{ count($backupLocal) }} on this server, {{ $kb(array_sum(array_column($backupLocal, 'size'))) }} in all.</span>@endif
    </div>
    <form method="post" action="{{ route('settings.backup.run') }}" style="margin:0 0 0 auto">@csrf
      <button type="submit" @disabled($backupRequested)>{{ $backupRequested ? 'Backup running…' : 'Back up now' }}</button>
    </form>
  </div>

  <form method="post" action="{{ route('settings.backup') }}" class="form" id="backupform">
    @csrf @method('PUT')
    <fieldset class="choice">
      <legend>Copy each backup to</legend>
      @foreach (['' => 'Nowhere, keep them on this server', 's3' => 'S3-compatible storage (Cloudflare R2, Backblaze B2, Amazon S3…)', 'drive' => 'Google Drive'] as $v => $label)
        <label class="check"><input type="radio" name="dest" value="{{ $v }}" @checked(old('dest', $backup['dest']) === $v)> {{ $label }}</label>
      @endforeach
    </fieldset>

    <div data-dest="s3" class="form">
      <label>Provider
        <select name="provider">
          @foreach (['Cloudflare' => 'Cloudflare R2', 'AWS' => 'Amazon S3', 'Other' => 'Other (Backblaze B2, Wasabi, MinIO…)'] as $v => $label)
            <option value="{{ $v }}" @selected(old('provider', $backup['provider'] ?: 'Cloudflare') === $v)>{{ $label }}</option>
          @endforeach
        </select>
      </label>
      <label>Endpoint
        <input name="endpoint" value="{{ old('endpoint', $backup['endpoint']) }}" placeholder="https://<account id>.r2.cloudflarestorage.com" spellcheck="false">
        <span class="hint">R2: on the bucket's Settings page in Cloudflare. Not needed for Amazon S3.</span>
      </label>
      <div class="form row">
        <label>Bucket <input name="bucket" value="{{ old('bucket', $backup['bucket']) }}" placeholder="perfwatch-backups" spellcheck="false"></label>
        <label>Folder in the bucket <input name="path" value="{{ old('path', $backup['path']) }}" placeholder="optional" spellcheck="false"></label>
        <label>Region <input name="region" value="{{ old('region', $backup['region']) }}" placeholder="R2: auto" spellcheck="false"></label>
      </div>
      <div class="form row">
        <label>Access key ID <input name="key" value="{{ old('key', $backup['key']) }}" autocomplete="off" spellcheck="false"></label>
        <label>Secret access key <input name="secret" type="password" autocomplete="new-password" placeholder="{{ $backup['secret'] !== '' ? 'Leave empty to keep the saved one' : '' }}"></label>
      </div>
      <p class="hint" style="margin:0">For R2: create the bucket, then <b>Manage API tokens → Create API token</b> with <b>Object Read &amp; Write</b> on just that bucket.</p>
    </div>

    <div data-dest="drive" class="form">
      <label>Google Drive token
        <textarea name="drive_token" rows="3" spellcheck="false" placeholder="{{ $backup['drive_token'] !== '' ? 'Saved. Paste a new one only to replace it.' : '{"access_token":"…","refresh_token":"…",…}' }}"></textarea>
        <span class="hint">On your own computer, install <a href="https://rclone.org/install/" target="_blank" rel="noopener">rclone</a> (on a Mac: <code>brew install rclone</code>) and run <code>rclone authorize drive</code>. Sign in to the Google account the backups should go to, then paste everything it prints between the lines. This gives PerfWatch access to that Google Drive, so a separate account just for backups is safest.</span>
      </label>
      <label>Folder <input name="drive_folder" value="{{ old('drive_folder', $backup['drive_folder']) }}" placeholder="PerfWatch backups" spellcheck="false"></label>
    </div>

    <label style="max-width:200px">Keep the last <input name="keep" type="number" min="1" max="60" value="{{ old('keep', $backup['keep']) }}"> <span class="hint">backups (one a night)</span></label>
    <div><button type="submit" class="primary">Save and check</button></div>
    <p class="hint" style="margin:0">Saving writes a small test file to the destination first, so you know it works.</p>
  </form>
</section>

<section class="panel" id="email">
  <h2>Email</h2>
  <p class="sub">Used for the weekly summary people can turn on from their account page. Any SMTP service works, e.g. Postmark, Mailgun, Amazon SES, or your Microsoft 365 or Google Workspace account.</p>
  @if ($mailEnv)
    <p><strong>Using the MAIL_ settings from .env.</strong> Saving here replaces them.</p>
  @elseif ($mail['host'] === '')
    <p><strong>Email isn't set up</strong>, so nothing is sent.</p>
  @endif
  <form method="post" action="{{ route('settings.mail') }}" class="form">
    @csrf @method('PUT')
    <div class="form row">
      <label style="flex-basis:280px">SMTP server <input name="host" value="{{ old('host', $mail['host']) }}" placeholder="smtp.postmarkapp.com" spellcheck="false"></label>
      <label style="flex:0 1 110px">Port <input name="port" type="number" value="{{ old('port', $mail['port']) }}" placeholder="587"></label>
      <label style="flex:0 1 160px">Security
        <select name="encryption">
          @foreach (['tls' => 'STARTTLS (587)', 'ssl' => 'SSL/TLS (465)', 'none' => 'None'] as $v => $label)
            <option value="{{ $v }}" @selected(old('encryption', $mail['encryption'] ?: 'tls') === $v)>{{ $label }}</option>
          @endforeach
        </select>
      </label>
    </div>
    <div class="form row">
      <label>Username <input name="username" value="{{ old('username', $mail['username']) }}" autocomplete="off" spellcheck="false"></label>
      <label>Password <input name="password" type="password" autocomplete="new-password" placeholder="{{ $mail['password'] !== '' ? 'Leave empty to keep the saved one' : '' }}"></label>
    </div>
    <div class="form row">
      <label>From address <input name="from_address" type="email" value="{{ old('from_address', $mail['from_address']) }}" placeholder="perfwatch@yourcompany.com"></label>
      <label>From name <input name="from_name" value="{{ old('from_name', $mail['from_name']) }}" placeholder="PerfWatch"></label>
    </div>
    <div class="rowactions" style="justify-content:flex-start">
      <button type="submit" class="primary">Save</button>
      @if ($mail['host'] !== '')
        <button type="submit" name="remove" value="1" class="danger" formnovalidate onclick="return confirm('Remove the email settings?')">Remove</button>
      @endif
    </div>
  </form>
  @if ($mail['host'] !== '' || $mailEnv)
    <form method="post" action="{{ route('settings.mail.test') }}" style="margin-top:12px">@csrf
      <button type="submit">Send a test to {{ auth()->user()->email }}</button>
    </form>
  @endif
</section>

<script>
  (() => {
    const form = document.getElementById('backupform');
    const sync = () => {
      const v = form.querySelector('input[name=dest]:checked')?.value ?? '';
      form.querySelectorAll('[data-dest]').forEach(el => { el.hidden = el.dataset.dest !== v; });
    };
    form.addEventListener('change', sync);
    sync();
  })();
</script>

@if ($sites->isNotEmpty())
<section class="panel">
  <h2>Which key each site uses</h2>
  <table>
    <thead><tr><th>Site</th><th>CrUX key</th><th></th></tr></thead>
    <tbody>
    @foreach ($sites as $s)
      @php $src = \App\Support\Crux::sourceFor($s); @endphp
      <tr>
        <td><strong>{{ $s->name }}</strong></td>
        <td>
          @if ($src === 'site') Its own key <code>{{ \App\Support\Crux::mask($s->crux_key) }}</code>
          @elseif ($src) Default
          @else <span style="color:var(--muted)">None, so no CrUX data</span>
          @endif
        </td>
        <td class="num">
          <span class="inline" style="justify-content:flex-end;gap:12px">
            @if ($src)
              <form method="post" action="{{ route('settings.crux.pull') }}" class="inline">@csrf<input type="hidden" name="site" value="{{ $s->id }}"><button type="submit" class="plain">Pull now</button></form>
            @endif
            <a href="{{ route('site.settings', $s) }}">Change</a>
          </span>
        </td>
      </tr>
    @endforeach
    </tbody>
  </table>
</section>
@endif
@endsection

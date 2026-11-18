@extends('perf.layout')
@section('title', 'Settings · PerfWatch')

@section('content')
<h1>Settings</h1>
<p class="sub">Settings that apply to every site.</p>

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

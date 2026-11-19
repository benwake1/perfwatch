@extends('perf.layout')
@section('title', ($site->exists ? $site->name.' settings' : 'Add a site').' · PerfWatch')

@php
  $labText = old('lab_urls', implode("\n", $site->lab_urls ?? []));
  $compText = old('competitors', implode("\n", $site->competitors ?? []));
@endphp

@section('content')
@if ($site->exists)
  <p class="sub" style="margin:0 0 4px"><a href="{{ route('site', $site) }}">&larr; {{ $site->name }} dashboard</a></p>
  <h1>{{ $site->name }} settings</h1>
@else
  <p class="sub" style="margin:0 0 4px"><a href="{{ route('sites') }}">&larr; All sites</a></p>
  <h1>Add a site</h1>
  <p class="sub">Enter the site's address. You get a snippet to paste into its pages; data starts arriving with the first visit.</p>
@endif

@if ($errors->any())
  <div class="error">@foreach ($errors->all() as $e) {{ $e }}<br> @endforeach</div>
@endif

@if ($site->exists)
<section class="panel">
  <h2>Install</h2>
  <p class="sub">Paste this just before <code>&lt;/head&gt;</code> on every page, or add it once to your site's layout template or tag manager.</p>
  <div class="copyrow">
    <pre class="snippet" id="snippet"><code>{{ $site->snippet(config('app.url')) }}</code></pre>
    <button type="button" data-copy="snippet">Copy</button>
  </div>
  <p class="sub" style="margin-top:14px">Optional: mark releases on the charts by calling this from your deploy pipeline.</p>
  <div class="copyrow">
    <pre class="snippet" id="deploy"><code>curl -X POST {{ rtrim(config('app.url'), '/') }}/api/deploys -H "Authorization: Bearer {{ $site->deploy_token }}" -d release=$GIT_SHA</code></pre>
    <button type="button" data-copy="deploy">Copy</button>
  </div>
</section>
@endif

<section class="panel">
  <h2>{{ $site->exists ? 'Settings' : 'Site details' }}</h2>
  <form method="post" action="{{ $site->exists ? route('site.update', $site) : route('site.store') }}" class="form">
    @csrf
    @if ($site->exists) @method('PUT') @endif

    <label>Name
      <input name="name" required maxlength="100" value="{{ old('name', $site->name) }}" placeholder="Main store">
    </label>
    <label>Site address
      <input name="origin" type="url" required value="{{ old('origin', $site->origin) }}" placeholder="https://www.example.com">
      <span class="hint">Beacons from other domains are ignored. Subdomains of this address count.</span>
    </label>
    <label>Collect from this share of page views
      <span class="inline"><input name="sample_rate" type="number" min="1" max="100" step="1" required value="{{ old('sample_rate', round(($site->sample_rate ?? 1) * 100)) }}" style="width:90px"> %</span>
      <span class="hint">100% is fine for most sites. Lower it on very busy sites to save storage.</span>
    </label>
    <label>Pages to lab-test
      <textarea name="lab_urls" rows="4" placeholder="https://www.example.com/&#10;https://www.example.com/products/example">{{ $labText }}</textarea>
      <span class="hint">One full URL per line. Pick one page per important template. Leave empty to test the home page.</span>
    </label>
    <label>Lab test every
      <select name="lab_interval_minutes">
        @foreach ([60 => '1 hour', 180 => '3 hours', 360 => '6 hours', 720 => '12 hours', 1440 => 'day'] as $mins => $label)
          <option value="{{ $mins }}" @selected((int) old('lab_interval_minutes', $site->lab_interval_minutes ?? 360) === $mins)>{{ $label }}</option>
        @endforeach
      </select>
    </label>
    <label>Competitors to benchmark in CrUX
      <textarea name="competitors" rows="3" placeholder="https://www.competitor.com">{{ $compText }}</textarea>
      <span class="hint">One address per line. Each one adds two CrUX requests a day (mobile and desktop).</span>
    </label>
    @php
      $cruxGlobal = \App\Support\Crux::globalSource();
      $cruxOwn = $site->exists && $site->crux_key;
    @endphp
    <label>CrUX API key for this site
      <input name="crux_key" type="password" autocomplete="off" spellcheck="false" maxlength="200"
        placeholder="{{ $cruxOwn ? 'Saved ('.\App\Support\Crux::mask($site->crux_key).'), leave empty to keep it' : ($cruxGlobal ? 'Optional: leave empty to use the default key' : 'AIza…') }}">
      <span class="hint">
        @if ($cruxOwn) This site uses its own key.
        @elseif ($cruxGlobal) Leave empty to use the default key from <a href="{{ route('settings') }}">Settings</a>. Add one to keep this site's CrUX usage in its own Google Cloud project.
        @else There's no default key in <a href="{{ route('settings') }}">Settings</a>, so this site gets no CrUX data without one.
        @endif
        It's checked with Google before saving.
      </span>
    </label>
    @if ($cruxOwn)
      <label class="inline" style="font-weight:400"><input type="checkbox" name="crux_remove" value="1"> Remove this site's key{{ $cruxGlobal ? ' and use the default' : '' }}</label>
    @endif
    <label class="inline" style="font-weight:400"><input type="hidden" name="psi_enabled" value="0"><input type="checkbox" name="psi_enabled" value="1" @checked(old('psi_enabled', $site->psi_enabled))> Also run Google PageSpeed Insights on the lab pages</label>
    <span class="hint" style="margin-top:-8px">Once a day, and with "Run tests now". A second opinion from Google's own servers, shown next to the lab results. It uses the CrUX key above, which also needs the PageSpeed Insights API allowed in Google Cloud. Each page costs one request per device per day.</span>

    <div><button type="submit" class="primary">{{ $site->exists ? 'Save settings' : 'Add site and get snippet' }}</button></div>
  </form>
</section>

@if ($site->exists)
<section class="panel">
  <h2>Page templates</h2>
  <p class="sub">Group URLs into templates (product page, category, checkout) so results show per template and owning team. The first match wins; anything unmatched is "Other".</p>
  @if ($site->templates->isNotEmpty())
    <table>
      <thead><tr><th>Template</th><th>Pattern</th><th>Owner</th><th></th></tr></thead>
      <tbody>
      @foreach ($site->templates as $t)
        <tr>
          <td><strong>{{ $t->name }}</strong></td>
          <td><code>{{ $t->pattern }}</code></td>
          <td>{{ $t->owner ?: '–' }}</td>
          <td class="num"><div class="rowactions">
            <form method="post" action="{{ route('template.destroy', [$site, $t]) }}">@csrf @method('DELETE')<button type="submit" class="sm danger">Remove</button></form>
          </div></td>
        </tr>
      @endforeach
      </tbody>
    </table>
  @endif
  <form method="post" action="{{ route('template.store', $site) }}" class="form row" style="margin-top:12px">
    @csrf
    <label>Name <input name="name" required maxlength="100" placeholder="Product page"></label>
    <label>Path pattern <input name="pattern" required maxlength="255" placeholder="/products/*"></label>
    <label>Owner <input name="owner" maxlength="100" placeholder="Team Catalog"></label>
    <div><button type="submit">Add template</button></div>
  </form>
  <p class="hint"><code>*</code> matches one path segment, <code>**</code> matches any depth, and a pattern starting with <code>~</code> is a regular expression.</p>
</section>

<section class="panel" id="targets">
  <h2>Performance targets</h2>
  <p class="sub">Your own goals for the 75th percentile, stricter than Google's if you like. They show on the overview, in "What needs attention" when missed, and in the weekly email.</p>
  @php $F = \App\Support\Fmt::class; @endphp
  @if ($site->targetList())
    <table>
      <thead><tr><th>Page type</th><th>Metric</th><th class="num">Target p75</th><th></th></tr></thead>
      <tbody>
      @foreach ($site->targetList() as $i => $t)
        <tr>
          <td><strong>{{ $t['type'] === '*' ? 'Whole site' : $t['type'] }}</strong></td>
          <td>{{ $F::NAMES[$t['metric']] ?? $t['metric'] }}</td>
          <td class="num">{{ $F::value($t['metric'], $t['value']) }}</td>
          <td class="num"><div class="rowactions"><form method="post" action="{{ route('target.destroy', [$site, $i]) }}">@csrf @method('DELETE')<button type="submit" class="sm danger">Remove</button></form></div></td>
        </tr>
      @endforeach
      </tbody>
    </table>
  @endif
  <form method="post" action="{{ route('target.store', $site) }}" class="form row" style="margin-top:12px">
    @csrf
    <label>Page type
      <select name="type">
        <option value="*">Whole site</option>
        @foreach ($pageTypes ?? [] as $type)<option value="{{ $type }}">{{ $type }}</option>@endforeach
      </select>
    </label>
    <label>Metric
      <select name="metric">@foreach (['lcp', 'inp', 'cls', 'fcp', 'ttfb'] as $m)<option value="{{ $m }}">{{ $F::LABELS[$m] }}</option>@endforeach</select>
    </label>
    <label>Target p75 <input name="value" type="number" required min="0" step="any" placeholder="2000" style="width:110px">
    </label>
    <div><button type="submit">Save target</button></div>
  </form>
  <p class="hint">Milliseconds for LCP, INP, FCP and TTFB (2000 = 2 s); a plain number for CLS (0.05). Google's "good" limits are LCP 2500, INP 200, CLS 0.1, FCP 1800 and TTFB 800. Saving a target for the same page type and metric replaces it.</p>
</section>

<section class="panel" id="sharing">
  <h2>Share a read-only view</h2>
  <p class="sub">A link anyone can open to see this site's dashboard without an account, for a client or a colleague. It can't change anything, see other sites, the install snippet or settings. Turn a link off at any time.</p>
  @if (session('share_url'))
    <div class="copyrow">
      <pre class="snippet" id="shareurl"><code>{{ session('share_url') }}</code></pre>
      <button type="button" data-copy="shareurl">Copy</button>
    </div>
  @endif
  @if ($shares->isNotEmpty())
    <table>
      <thead><tr><th>For</th><th>Created</th><th>Expires</th><th>Last opened</th><th></th></tr></thead>
      <tbody>
      @foreach ($shares as $l)
        <tr>
          <td><strong>{{ $l->label }}</strong></td>
          <td>{{ $l->created_at->format('j M Y') }}{{ $l->creator ? ' by '.$l->creator->name : '' }}</td>
          <td>@if (! $l->expires_at) Never @elseif ($l->isActive()) {{ $l->expires_at->format('j M Y') }} @else <span class="hint">Expired</span> @endif</td>
          <td>{{ $l->last_used_at ? $l->last_used_at->diffForHumans() : 'Not yet' }}</td>
          <td class="num"><div class="rowactions"><form method="post" action="{{ route('share.destroy', [$site, $l]) }}" onsubmit="return confirm('Turn off this link? Anyone using it loses access.')">@csrf @method('DELETE')<button type="submit" class="sm danger">Turn off</button></form></div></td>
        </tr>
      @endforeach
      </tbody>
    </table>
  @endif
  <form method="post" action="{{ route('share.store', $site) }}" class="form row" style="margin-top:12px">
    @csrf
    <label>Who it's for <input name="label" required maxlength="100" placeholder="Acme marketing team"></label>
    <label>Expires
      <select name="days"><option value="30">In 30 days</option><option value="7">In 7 days</option><option value="90">In 90 days</option><option value="365">In a year</option><option value="0">Never</option></select>
    </label>
    <div><button type="submit">Create link</button></div>
  </form>
  <p class="hint">The link is shown once, when it's created. PerfWatch keeps only a fingerprint of it, so a lost link can't be shown again: turn it off and make a new one.</p>
</section>

<section class="panel">
  <h2>Remove site</h2>
  <p class="sub">Stops collecting and removes the site from the dashboard. The snippet on the site will be ignored.</p>
  <form method="post" action="{{ route('site.destroy', $site) }}" onsubmit="return confirm('Remove {{ addslashes($site->name) }}? This cannot be undone.')">
    @csrf @method('DELETE')
    <button type="submit" class="danger">Remove {{ $site->name }}</button>
  </form>
</section>
@endif
@endsection

@push('scripts')
<script>
document.querySelectorAll('[data-copy]').forEach((b) => b.addEventListener('click', async () => {
  const text = document.getElementById(b.dataset.copy).innerText.trim();
  try { await navigator.clipboard.writeText(text); b.textContent = 'Copied'; }
  catch { const r = document.createRange(); r.selectNodeContents(document.getElementById(b.dataset.copy)); getSelection().removeAllRanges(); getSelection().addRange(r); b.textContent = 'Press Cmd+C'; }
  setTimeout(() => (b.textContent = 'Copy'), 2000);
}));
</script>
@endpush

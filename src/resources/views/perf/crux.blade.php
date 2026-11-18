@extends('perf.shell')
@php $F = \App\Support\Fmt::class; $device = ($f->active['device'] ?? 'mobile') === 'desktop' ? 'desktop' : 'mobile'; @endphp
@section('title', 'Google CrUX · '.$site->name.' · PerfWatch')
@section('heading', 'Google CrUX')
@section('intro', 'Google\'s own field data from Chrome users: a rolling 28-day window, updated weekly. This is what Google Search uses for Core Web Vitals.')

@section('page')
@if (empty($crux))
  <section class="panel">
    @php $cruxSource = \App\Support\Crux::sourceFor($site); @endphp
    <p class="empty" style="padding-bottom:0">
      No CrUX data yet.
      @if (! $cruxSource)
        It needs a free Google CrUX API key.
        @can('admin') Add a default one in <a href="{{ route('settings') }}">Settings</a>, or one just for this site in its <a href="{{ route('site.settings', $site) }}">settings</a>. @else Ask an admin to add one. @endcan
      @else
        It's pulled once a day. Sites or pages with little Chrome traffic may have none.
      @endif
    </p>
    @php $last = \App\Support\Crux::lastPull($site->id); @endphp
    @if ($cruxSource && $last)
      <p class="hint" style="margin:10px 0 0">
        Last pull {{ \Illuminate\Support\Carbon::parse($last['at'])->diffForHumans() }}:
        @if ($last['errors'])
          Google returned an error. {{ \Illuminate\Support\Str::limit($last['errors'][0], 300) }}
        @elseif (count($last['not_found']) >= $last['targets'])
          the key works, but Google has no CrUX data for {{ $last['targets'] === 1 ? 'this site' : 'this site, its lab pages or competitors' }}. CrUX only covers sites with enough Chrome visitors over 28 days, so smaller or newer sites often have none. Your own real-visitor data on the other pages isn't affected.
        @else
          {{ number_format($last['rows']) }} rows saved.
        @endif
      </p>
    @endif
    @if ($cruxSource)
      @can('admin')
        <form method="post" action="{{ route('settings.crux.pull') }}" style="margin-top:10px">@csrf<input type="hidden" name="site" value="{{ $site->id }}"><button type="submit">Pull CrUX now</button></form>
      @endcan
    @endif
  </section>
@else
  <section class="panel">
    <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:center">
      <h2 style="margin:0">Your origin and competitors</h2>
      <div class="tabs">
        @foreach (['mobile' => 'Mobile', 'desktop' => 'Desktop'] as $d => $label)
          <a href="{{ $f->url('site.crux', [$site], ['device' => $d]) }}"><button type="button" class="{{ $device === $d ? 'on' : '' }}">{{ $label }}</button></a>
        @endforeach
      </div>
    </div>
    <table style="margin-top:10px">
      <thead><tr><th>Site or page</th>@foreach (['lcp', 'inp', 'cls', 'fcp', 'ttfb'] as $m)<th class="num">{{ $F::LABELS[$m] }}</th>@endforeach<th class="num">Assessment</th></tr></thead>
      <tbody>
      @foreach (collect($crux)->where('device', $device) as $c)
        @php $pass = collect(['lcp', 'inp', 'cls'])->every(fn ($m) => isset($c[$m]) && $F::rating($m, $c[$m]) === 'good'); @endphp
        <tr>
          <td><code>{{ preg_replace('#^https?://#', '', $c['target']) }}</code>@if ($c['competitor']) <span class="tag">competitor</span>@elseif ($c['target'] === $site->origin) <span class="tag">you</span>@endif</td>
          @foreach (['lcp', 'inp', 'cls', 'fcp', 'ttfb'] as $m)
            <td class="num"><span class="pill {{ $F::rating($m, $c[$m] ?? null) }}">{{ $F::value($m, $c[$m] ?? null) }}</span></td>
          @endforeach
          <td class="num"><span class="pill {{ $pass ? 'good' : 'poor' }}">{{ $pass ? 'Passed' : 'Failed' }}</span></td>
        </tr>
      @endforeach
      </tbody>
    </table>
  </section>
  <section class="panel">
    <h2>Your origin over time ({{ $device }})</h2>
    <div class="chartbox"><canvas id="cruxchart"></canvas></div>
  </section>
@endif
@endsection

@push('scripts')
<script>
(() => {
  const rows = {{ \Illuminate\Support\Js::from($history) }};
  const el = document.getElementById('cruxchart');
  if (!el || !rows.length) return;
  const css = (v) => getComputedStyle(document.documentElement).getPropertyValue(v).trim();
  const days = [...new Set(rows.map((r) => r.period_end))];
  const series = (m) => days.map((d) => (rows.find((r) => r.period_end === d && r.metric === m) || {}).p75 ?? null);
  new Chart(el, { type: 'line',
    data: { labels: days, datasets: [
      { label: 'LCP', data: series('lcp'), borderColor: css('--accent'), pointRadius: 0, tension: .3 },
      { label: 'INP', data: series('inp'), borderColor: css('--ni'), pointRadius: 0, tension: .3 },
      { label: 'CLS (right axis)', data: series('cls'), borderColor: css('--muted'), pointRadius: 0, tension: .3, yAxisID: 'y2' },
    ] },
    options: { maintainAspectRatio: false, animation: false, interaction: { mode: 'index', intersect: false },
      plugins: { legend: { position: 'bottom', labels: { color: css('--muted'), boxWidth: 10 } } },
      scales: { x: { grid: { display: false }, ticks: { color: css('--muted'), maxTicksLimit: 10 } },
        y: { beginAtZero: true, grid: { color: css('--line') }, ticks: { color: css('--muted'), callback: (v) => v + ' ms' } },
        y2: { position: 'right', beginAtZero: true, grid: { display: false }, ticks: { color: css('--muted') } } } } });
})();
</script>
@endpush

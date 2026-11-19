@extends('perf.shell')
@php
  $F = \App\Support\Fmt::class;
  [$g, $ni, $p, $n] = $F::split($summary, $metric);
  $v = $summary[$metric] ?? null;
  $chg = $F::delta($summary, $previous, $metric);
  [$goodT, $poorT] = $thresholds[$metric];
  $th = fn ($x) => $metric === 'cls' ? $x : ($x >= 1000 ? ($x / 1000).' s' : $x.' ms');
@endphp
@section('title', $F::NAMES[$metric].' · '.$site->name.' · PerfWatch')
@section('heading', $F::NAMES[$metric].' ('.$F::LABELS[$metric].')')
@section('intro')
  {{ $F::ABOUT[$metric] }} Good is {{ $th($goodT) }} or less; poor is over {{ $th($poorT) }}.
@endsection

@section('page')
<section class="panel">
  <div class="stat">
    <div>
      <div class="hint">75th percentile</div>
      <div class="big {{ $F::rating($metric, $v) }}">{{ $n ? $F::value($metric, $v) : '–' }}</div>
      @if ($chg !== null && abs($chg) >= 1)
        <div class="{{ $chg < 0 ? 'good' : 'poor' }}" style="font-size:12px;font-weight:600">{{ $chg > 0 ? '▲' : '▼' }} {{ round(abs($chg)) }}% vs previous period ({{ $F::value($metric, $previous[$metric]) }})</div>
      @endif
    </div>
    <div style="flex:1;min-width:260px">
      <div class="bar" role="img" aria-label="{{ round($g) }}% good, {{ round($ni) }}% needs improvement, {{ round($p) }}% poor" style="display:flex;height:10px;border-radius:5px;overflow:hidden;background:var(--line)">
        <span class="g" style="width:{{ $g }}%"></span><span class="n" style="width:{{ $ni }}%"></span><span class="p" style="width:{{ $p }}%"></span>
      </div>
      <div class="partlegend" style="margin-top:6px">
        <span><i style="background:var(--good)"></i>{{ round($g) }}% good</span>
        <span><i style="background:var(--ni)"></i>{{ round($ni) }}% needs improvement</span>
        <span><i style="background:var(--poor)"></i>{{ round($p) }}% poor</span>
        <span>{{ number_format($n) }} page views measured</span>
      </div>
    </div>
  </div>
</section>

<div class="grid2" style="margin-top:18px">
  <section class="panel" style="margin-top:0">
    <h2>Over time</h2>
    <p class="sub" style="margin:0">Bars: share of views in each rating. Solid line: p75. Dashed line: p75 in the period before, for comparison.</p>
    <div class="chartbox"><canvas id="trend" data-title="{{ $F::LABELS[$metric] }} over time" role="img" aria-label="{{ $F::LABELS[$metric] }} over time. Use the Table button for the numbers."></canvas></div>
  </section>
  <section class="panel" style="margin-top:0">
    <h2>Distribution</h2>
    <p class="sub" style="margin:0">How many page views fall at each value. Plain bars are good, striped need improvement, cross-hatched are poor.</p>
    <div class="chartbox"><canvas id="hist" data-title="{{ $F::LABELS[$metric] }} distribution" role="img" aria-label="Distribution of {{ $F::LABELS[$metric] }}. Use the Table button for the numbers."></canvas></div>
  </section>
</div>

@if ($metric === 'lcp' && ($parts['n'] ?? 0))
  @php
    $all = ['ttfb' => 'Time to first byte', 'load_delay' => 'Resource load delay', 'load_time' => 'Resource load time', 'render_delay' => 'Element render delay'];
    $sumAll = max(1, array_sum(array_map(fn ($k) => $parts[$k] ?? 0, array_keys($all))));
    $sumSlow = max(1, array_sum(array_map(fn ($k) => $parts['slow_'.$k] ?? 0, array_keys($all))));
    $biggest = collect($all)->keys()->sortByDesc(fn ($k) => $parts['slow_'.$k] ?? 0)->first();
  @endphp
  <section class="panel">
    <h2>Where LCP time goes</h2>
    <p class="sub">Average time in each phase. For slow page views the biggest part is <strong>{{ strtolower($all[$biggest]) }}</strong>{{ ['ttfb' => ': look at server response and caching.', 'load_delay' => ': the LCP image is discovered late. Preload it or remove lazy-loading.', 'load_time' => ': the LCP file is large or slow to download. Compress it or serve it from a CDN.', 'render_delay' => ': something blocks rendering after the file arrives (CSS, fonts or JavaScript).'][$biggest] }}</p>
    @foreach (['' => 'All page views', 'slow_' => 'Slow page views (LCP over '.$th($goodT).')'] as $prefix => $label)
      @php $sum = $prefix ? $sumSlow : $sumAll; @endphp
      <div class="hint" style="margin-top:8px">{{ $label }}</div>
      <div class="partbar">
        @foreach (array_keys($all) as $i => $k)
          <div class="c{{ $i + 1 }}" style="width:{{ 100 * ($parts[$prefix.$k] ?? 0) / $sum }}%" title="{{ $all[$k] }}: {{ $parts[$prefix.$k] }} ms">{{ $parts[$prefix.$k] }} ms</div>
        @endforeach
      </div>
    @endforeach
    <div class="partlegend">@foreach (array_values($all) as $i => $label)<span><i class="c{{ $i + 1 }}"></i>{{ $label }}</span>@endforeach</div>
    @if (count(array_filter($partsTrend, fn ($r) => $r['n'])) > 1)
      <h3 style="font-size:13px;margin:18px 0 0">Over time</h3>
      <p class="sub" style="margin:0">Average of each phase per slot. After a release, the part that grew is where to look.</p>
      <div class="chartbox short"><canvas id="partstrend" data-title="LCP parts over time" role="img" aria-label="Average LCP parts over time. Use the Table button for the numbers."></canvas></div>
    @endif
  </section>

  <div class="grid2" style="margin-top:18px">
    <section class="panel" style="margin-top:0">
      <h2>LCP elements</h2>
      <p class="sub">The element that was the largest paint, and how fast it was.</p>
      <table>
        <thead><tr><th>Element</th><th class="num">Views</th><th class="num">p75</th><th class="num">Render delay</th></tr></thead>
        <tbody>
        @foreach ($elements as $e)
          <tr><td><code>{{ $e['element'] }}</code><br><span class="hint">{{ $e['template'] }}</span></td><td class="num">{{ number_format($e['n']) }}</td>
            <td class="num"><span class="pill {{ $F::rating('lcp', $e['p75']) }}">{{ $F::value('lcp', $e['p75']) }}</span></td><td class="num">{{ $e['render_delay'] }} ms</td></tr>
        @endforeach
        </tbody>
      </table>
    </section>
    <section class="panel" style="margin-top:0">
      <h2>LCP resources</h2>
      <p class="sub">Images and other files that became the LCP element.</p>
      @if (empty($resources)) <p class="empty">LCP was text on every page view (no file to load).</p> @else
      <table>
        <thead><tr><th>File</th><th class="num">Views</th><th class="num">p75</th><th class="num">Load delay</th><th class="num">Load time</th></tr></thead>
        <tbody>
        @foreach ($resources as $r)
          <tr><td><code>{{ \Illuminate\Support\Str::limit(preg_replace('#^https?://#', '', $r['resource']), 70) }}</code></td><td class="num">{{ number_format($r['n']) }}</td>
            <td class="num"><span class="pill {{ $F::rating('lcp', $r['p75']) }}">{{ $F::value('lcp', $r['p75']) }}</span></td><td class="num">{{ $r['load_delay'] }} ms</td><td class="num">{{ $r['load_time'] }} ms</td></tr>
        @endforeach
        </tbody>
      </table>
      @endif
    </section>
  </div>
@endif

@if ($metric === 'inp' && ($parts['n'] ?? 0))
  @php
    $all = ['input_delay' => 'Input delay', 'processing' => 'Processing', 'presentation' => 'Presentation delay'];
    $sumSlow = max(1, array_sum(array_map(fn ($k) => $parts['slow_'.$k] ?? 0, array_keys($all))));
    $biggest = collect($all)->keys()->sortByDesc(fn ($k) => $parts['slow_'.$k] ?? 0)->first();
  @endphp
  <section class="panel">
    <h2>Where interaction time goes</h2>
    <p class="sub">For slow interactions the biggest part is <strong>{{ strtolower($all[$biggest]) }}</strong>{{ ['input_delay' => ': the main thread was busy when the visitor clicked, usually with other scripts.', 'processing' => ': the event handlers themselves are slow. Check the scripts below.', 'presentation' => ': rendering the next frame is slow (large DOM or layout changes).'][$biggest] }}</p>
    <div class="partbar">
      @foreach (array_keys($all) as $i => $k)
        <div class="c{{ $i + 1 }}" style="width:{{ 100 * ($parts['slow_'.$k] ?? 0) / $sumSlow }}%">{{ $parts['slow_'.$k] }} ms</div>
      @endforeach
    </div>
    <div class="partlegend">@foreach (array_values($all) as $i => $label)<span><i class="c{{ $i + 1 }}"></i>{{ $label }}</span>@endforeach</div>
    @if (count(array_filter($partsTrend, fn ($r) => $r['n'])) > 1)
      <h3 style="font-size:13px;margin:18px 0 0">Over time, all interactions</h3>
      <div class="chartbox short"><canvas id="partstrend" data-title="INP phases over time" role="img" aria-label="Average INP phases over time. Use the Table button for the numbers."></canvas></div>
    @endif
  </section>

  <section class="panel">
    <h2>Interactions by element</h2>
    <p class="sub">What visitors clicked or typed into, most slow interactions first.</p>
    <table>
      <thead><tr><th>Element</th><th class="num">Interactions</th><th class="num">Slow</th><th class="num">p75</th><th>Delay / processing / presentation</th><th>Longest script</th></tr></thead>
      <tbody>
      @foreach ($elements as $e)
        @php $tot = max(1, $e['input_delay'] + $e['processing'] + $e['presentation']); @endphp
        <tr>
          <td><code>{{ $e['element'] }}</code> <span class="tag">{{ $e['type'] ?: 'n/a' }}</span><br><span class="hint">{{ $e['template'] }}</span></td>
          <td class="num">{{ number_format($e['n']) }}</td>
          <td class="num">{{ number_format($e['slow']) }}</td>
          <td class="num"><span class="pill {{ $F::rating('inp', $e['p75']) }}">{{ $F::value('inp', $e['p75']) }}</span></td>
          <td><div class="phases"><span style="width:{{ 100 * $e['input_delay'] / $tot }}%"></span><span style="width:{{ 100 * $e['processing'] / $tot }}%"></span><span style="width:{{ 100 * $e['presentation'] / $tot }}%"></span></div><span class="hint">{{ $e['input_delay'] }} / {{ $e['processing'] }} / {{ $e['presentation'] }} ms</span></td>
          <td>@if ($e['script'])<code>{{ \Illuminate\Support\Str::limit(preg_replace('#^https?://#', '', $e['script']), 60) }}</code>@if ($e['third_party']) <span class="tag">3rd party</span>@endif @else <span class="hint">not attributed</span>@endif</td>
        </tr>
      @endforeach
      </tbody>
    </table>
  </section>

  @if (! empty($scripts))
  <section class="panel">
    <h2>Scripts running during interactions</h2>
    <p class="sub">The script that ran longest during each interaction, grouped by host. <a href="{{ $f->url('site.third', [$site]) }}">All scripts and third parties</a></p>
    @include('perf.partials.scripts', ['scripts' => $scripts])
  </section>
  @endif
@endif

@if ($metric === 'cls' && ! empty($elements))
  <section class="panel">
    <h2>Elements that shift</h2>
    <p class="sub">The element that moved most in each page view's largest layout shift. Give it a fixed size, or reserve space before content loads above it.</p>
    <table>
      <thead><tr><th>Element</th><th class="num">Page views</th><th class="num">Shifted noticeably</th><th class="num">Poor</th><th class="num">p75 CLS</th></tr></thead>
      <tbody>
      @foreach ($elements as $e)
        <tr><td><code>{{ $e['element'] }}</code><br><span class="hint">{{ $e['template'] }}</span></td><td class="num">{{ number_format($e['n']) }}</td><td class="num">{{ number_format($e['shifted']) }}</td><td class="num">{{ number_format($e['poor']) }}</td>
          <td class="num"><span class="pill {{ $F::rating('cls', $e['p75']) }}">{{ $F::value('cls', $e['p75']) }}</span></td></tr>
      @endforeach
      </tbody>
    </table>
  </section>
@endif

<h2 style="margin:26px 0 12px">Breakdowns</h2>
<div class="splits">
  @foreach ($splits as $column => $split)
    @include('perf.partials.split', ['column' => $column, 'label' => $split['label'], 'rows' => $split['rows'], 'sparks' => $split['sparks']])
  @endforeach
</div>
@endsection

@push('scripts')
<script>
(() => {
  const metric = {{ \Illuminate\Support\Js::from($metric) }};
  const rows = {{ \Illuminate\Support\Js::from($trend) }};
  const thresholds = {{ \Illuminate\Support\Js::from($thresholds) }};
  const deploys = {{ \Illuminate\Support\Js::from($deploys->map(fn ($d) => ['t' => $f->bucketLabel($d->deployed_at), 'release' => $d->release])) }};
  const prev = {{ \Illuminate\Support\Js::from($previousTrend) }};
  if (rows.length) pw.trend(document.getElementById('trend'), rows, metric, thresholds, deploys, prev.length ? prev : null);
  const partsTrend = {{ \Illuminate\Support\Js::from($partsTrend ?? []) }};
  const partsCanvas = document.getElementById('partstrend');
  if (partsCanvas) {
    const c = (v) => pw.css(v) || v;
    if (metric === 'lcp') pw.parts(partsCanvas, partsTrend, ['ttfb', 'load_delay', 'load_time', 'render_delay'],
      ['Time to first byte', 'Resource load delay', 'Resource load time', 'Element render delay'], ['#6f6f69', c('--accent'), '#8b74d6', '#d08a2c'], deploys);
    else pw.parts(partsCanvas, partsTrend, ['input_delay', 'processing', 'presentation'],
      ['Input delay', 'Processing', 'Presentation delay'], ['#6f6f69', c('--accent'), '#8b74d6'], deploys);
  }
  const hist = {{ \Illuminate\Support\Js::from($histogram) }};
  // A distribution of a handful of views is noise; say so instead of drawing one bar.
  const histTotal = hist.reduce((s, r) => s + Number(r.n), 0);
  if (histTotal >= 20) pw.histogram(document.getElementById('hist'), hist, metric, thresholds);
  else if (histTotal) document.getElementById('hist').parentElement.outerHTML =
    `<p class="empty">Only ${histTotal} page view${histTotal === 1 ? '' : 's'} in this range. The distribution appears from 20; try a longer range.</p>`;
})();
</script>
@endpush

@extends('perf.shell')
@php
  $F = \App\Support\Fmt::class;
  $core = ['lcp', 'inp', 'cls'];
  $ratings = array_map(fn ($m) => ($summary[$m.'_n'] ?? 0) ? $F::rating($m, $summary[$m] ?? null) : 'none', $core);
  $assessment = in_array('none', $ratings, true) ? 'none' : (count(array_filter($ratings, fn ($r) => $r === 'good')) === 3 ? 'good' : 'poor');
@endphp
@section('title', $site->name.' · PerfWatch')
@section('heading', 'Overview')
@section('intro')
  {!! $F::views($summary) !!} page views across {{ number_format($summary['pages'] ?? 0) }} pages from real visitors, {{ strtolower($f->rangeLabel()) }}. Values are the 75th percentile, the same measure Google uses.
@endsection

@section('page')
<div class="assessment {{ $assessment }}">
  @if ($assessment === 'good')
    ✓ Core Web Vitals assessment: Passed <span>LCP, INP and CLS are all good at the 75th percentile.</span>
  @elseif ($assessment === 'poor')
    ✕ Core Web Vitals assessment: Failed
    <span>{{ collect($core)->filter(fn ($m, $i) => $ratings[$i] !== 'good')->map(fn ($m) => $F::LABELS[$m])->join(', ', ' and ') }} {{ collect($ratings)->filter(fn ($r) => $r !== 'good')->count() === 1 ? 'needs' : 'need' }} work.</span>
  @else
    Core Web Vitals assessment: not enough data yet <span>Install the snippet and visit a few pages.</span> <a href="{{ route('site.install', $site) }}">Install</a>
  @endif
</div>
@if ($assessment !== 'none')
  {{-- Scorecard: Google's test is "p75 is good" for each of the three; % good is how close each one is. --}}
  <div class="scorecard">
    @foreach ($core as $i => $m)
      @php [$sg] = $F::split($summary, $m); $ok = $ratings[$i] === 'good'; @endphp
      <a class="sc" href="{{ $f->url('site.metric', [$site, 'metric' => $m]) }}">
        <span class="icon {{ $ok ? 'good' : ($ratings[$i] === 'ni' ? 'ni' : 'poor') }}" aria-hidden="true">{{ $ok ? '✓' : '✕' }}</span>
        <b>{{ $F::LABELS[$m] }}</b> <span class="pill {{ $ratings[$i] }}">{{ $F::value($m, $summary[$m]) }}</span>
        <span class="hint">{{ round($sg) }}% good{{ $ok ? '' : ', needs 75%' }}</span>
        <span class="sr-only" style="position:absolute;left:-9999px">{{ $ok ? 'passes' : 'fails' }}</span>
      </a>
    @endforeach
    <span class="hint" style="align-self:center">From real visitors, {{ strtolower($f->rangeLabel()) }}. Google's own assessment uses 28 days of Chrome users.</span>
  </div>
@endif

<div class="cards" style="margin-top:16px">
  @foreach (['lcp', 'inp', 'cls', 'fcp', 'ttfb'] as $m)
    @include('perf.partials.card')
  @endforeach
</div>

@if ($targets)
  <section class="panel">
    <h2>Targets</h2>
    <p class="sub">Your own goals for the 75th percentile, {{ strtolower($f->rangeLabel()) }}. @can('admin')Change them in <a href="{{ route('site.settings', $site) }}#targets">settings</a>.@endcan</p>
    <div class="targets">
      @foreach ($targets as $t)
        @php $state = $t['met'] === null ? 'none' : ($t['met'] ? 'good' : ($t['over'] >= 0.25 ? 'poor' : 'ni')); @endphp
        <a class="sc" href="{{ $f->url('site.metric', [$site, 'metric' => $t['metric']], $t['type'] === '*' ? [] : ['type' => $t['type']]) }}">
          <span class="icon {{ $state }}" aria-hidden="true">{{ $t['met'] === null ? '·' : ($t['met'] ? '✓' : '✕') }}</span>
          <span><b>{{ $t['type'] === '*' ? 'Whole site' : $t['type'] }}</b> · {{ $F::LABELS[$t['metric']] }}<br>
          <span class="hint">@if ($t['p75'] === null) No data in this period @else p75 <span class="pill {{ $F::rating($t['metric'], $t['p75']) }}">{{ $F::value($t['metric'], $t['p75']) }}</span> {{ $t['met'] ? 'within' : round($t['over'] * 100).'% over' }} @endif · target {{ $F::value($t['metric'], $t['value']) }}</span></span>
          <span class="sr-only" style="position:absolute;left:-9999px">{{ $t['met'] === null ? 'no data' : ($t['met'] ? 'met' : 'missed') }}</span>
        </a>
      @endforeach
    </div>
  </section>
@endif

<div class="grid2" style="margin-top:18px;grid-template-columns: minmax(0, 1.7fr) minmax(0, 1fr)">
  <section class="panel" style="margin-top:0">
    <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:baseline">
      <h2>Good experiences over time</h2>
      @if ($previousTrend)<label class="check hint" style="font-size:12px"><input type="checkbox" id="showprev"> Compare with previous period</label>@endif
    </div>
    <p class="sub" style="margin:0">Share of page views rated good, per metric. A metric passes Core Web Vitals when at least 75% of views are good. Labelled vertical lines are releases; outlined ones marked ✎ are notes. Click a metric card above for its full breakdown.</p>
    <div class="chartbox"><canvas id="trend" data-title="Good experiences over time" role="img" aria-label="Share of good page views over time for LCP, INP, CLS, FCP and TTFB. Use the Table button for the numbers."></canvas></div>
  </section>

  <section class="panel" style="margin-top:0">
    <h2>What needs attention</h2>
    @if (empty($insights))
      <p class="empty">Nothing stands out. Nice.</p>
    @else
      <ul class="insights">
        @foreach ($insights as $i)
          @php
            $href = $i['page'] === 'third' ? $f->url('site.third', [$site])
              : ($i['metric'] ? $f->url('site.metric', [$site, 'metric' => $i['metric']], $i['filter']) : null);
          @endphp
          <li>
            <span class="mark {{ $i['level'] }}"></span>
            <div>
              <strong>@if ($href)<a href="{{ $href }}" style="color:inherit">{{ $i['title'] }}</a>@else{{ $i['title'] }}@endif</strong>
              <span class="hint">{{ $i['detail'] }}</span>
            </div>
          </li>
        @endforeach
      </ul>
    @endif
  </section>
</div>

@if (count($heatmap) > 1)
  @php
    $types = collect($heatmap)->groupBy('type')->sortByDesc(fn ($g) => $g->sum('views'))->keys();
    $devices = collect($heatmap)->groupBy('device')->sortByDesc(fn ($g) => $g->sum('views'))->keys();
    $cell = collect($heatmap)->keyBy(fn ($r) => $r['type'].'|'.$r['device']);
  @endphp
  <section class="panel">
    <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:baseline">
      <h2>Where it's slow: page type × device</h2>
      <div class="tabs" id="heattabs">@foreach ($core as $i => $m)<button type="button" data-m="{{ $m }}" class="{{ $i ? '' : 'on' }}">{{ $F::LABELS[$m] }}</button>@endforeach</div>
    </div>
    <p class="sub">p75 for each combination, coloured by rating. Click a cell to see that metric for just those visits. Cells with fewer than 5 page views are left blank.</p>
    @foreach ($core as $i => $m)
      <table class="heat" data-m="{{ $m }}" @if ($i) hidden @endif>
        <thead><tr><th>Page type</th>@foreach ($devices as $d)<th style="text-align:center">{{ $d }}</th>@endforeach</tr></thead>
        <tbody>
        @foreach ($types as $t)
          <tr><td><strong>{{ $t }}</strong></td>
            @foreach ($devices as $d)
              @php $c = $cell[$t.'|'.$d] ?? null; $n = $c[$m.'_n'] ?? 0; $r = $n >= 5 ? $F::rating($m, $c[$m]) : 'none'; @endphp
              @if ($n >= 5)
                <td class="cell {{ $r }} click" data-href="{{ $f->url('site.metric', [$site, 'metric' => $m], ['type' => $t, 'device' => $d]) }}">
                  <span class="pill {{ $r }}" style="background:none">{{ $F::value($m, $c[$m]) }}</span><span class="n">{{ number_format($n) }} views</span></td>
              @else
                <td class="cell"><span class="hint">{{ $n ? '–' : '' }}</span></td>
              @endif
            @endforeach
          </tr>
        @endforeach
        </tbody>
      </table>
    @endforeach
  </section>
@endif

<section class="panel">
  <h2>Page types</h2>
  <p class="sub">Click a row to see everything for that page type. @can('admin')Page types come from the page's <code>page-type</code> meta tag, your <a href="{{ route('site.settings', $site) }}">template rules</a>, or automatic URL grouping.@endcan</p>
  @if (empty($pageTypes))
    <p class="empty">No data yet.</p>
  @else
  <table>
    <thead><tr><th>Page type</th><th class="num">Views</th>
      @foreach ($core as $m)<th class="num">{{ $F::LABELS[$m] }}</th><th style="width:110px"></th>@endforeach
    </tr></thead>
    <tbody>
    @foreach ($pageTypes as $t)
      <tr class="click" data-href="{{ $f->url('site', [$site], ['type' => $t['value']]) }}">
        <td><strong>{{ $t['value'] }}</strong></td>
        <td class="num">{!! $F::views($t) !!}</td>
        @foreach ($core as $m)
          @php [$g, $ni, $p] = $F::split($t, $m); @endphp
          <td class="num"><span class="pill {{ $F::rating($m, $t[$m]) }}">{{ $F::value($m, $t[$m]) }}</span></td>
          <td>@include('perf.partials.ratingbar')</td>
        @endforeach
      </tr>
    @endforeach
    </tbody>
  </table>
  @endif
</section>
@endsection

@push('scripts')
<script>
(() => {
  const rows = {{ \Illuminate\Support\Js::from($trend) }};
  const deploys = {{ \Illuminate\Support\Js::from($deploys->map(fn ($d) => $d->marker($f))) }};
  const metrics = ['lcp', 'inp', 'cls', 'fcp', 'ttfb'];
  const names = {{ \Illuminate\Support\Js::from(collect(['lcp', 'inp', 'cls', 'fcp', 'ttfb'])->mapWithKeys(fn ($m) => [$m => $F::LABELS[$m]])) }};
  const prev = {{ \Illuminate\Support\Js::from($previousTrend) }};
  const canvas = document.getElementById('trend');
  document.querySelectorAll('#heattabs button').forEach((b) => b.addEventListener('click', () => {
    document.querySelectorAll('#heattabs button').forEach((x) => x.classList.toggle('on', x === b));
    document.querySelectorAll('table.heat').forEach((t) => (t.hidden = t.dataset.m !== b.dataset.m));
  }));
  if (!rows.length) return;
  const box = document.getElementById('showprev');
  let chart = null;
  const draw = () => {
    chart?.destroy();
    chart = pw.goodShare(canvas, rows, metrics, names, deploys, box?.checked ? prev : null);
  };
  if (box) {
    try { box.checked = localStorage.getItem('pw.showprev') === '1'; } catch (e) {}
    box.addEventListener('change', () => { try { localStorage.setItem('pw.showprev', box.checked ? '1' : '0'); } catch (e) {} draw(); });
  }
  draw();
})();
</script>
@endpush

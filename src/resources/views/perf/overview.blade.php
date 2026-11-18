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
  {{ number_format($summary['views'] ?? 0) }} page views across {{ number_format($summary['pages'] ?? 0) }} pages from real visitors, {{ strtolower($f->rangeLabel()) }}. Values are the 75th percentile, the same measure Google uses.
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

<div class="cards" style="margin-top:16px">
  @foreach (['lcp', 'inp', 'cls', 'fcp', 'ttfb'] as $m)
    @include('perf.partials.card')
  @endforeach
</div>

<div class="grid2" style="margin-top:18px;grid-template-columns: minmax(0, 1.7fr) minmax(0, 1fr)">
  <section class="panel" style="margin-top:0">
    <h2>Good experiences over time</h2>
    <p class="sub" style="margin:0">Share of page views rated good, per metric. A metric passes Core Web Vitals when at least 75% of views are good. Labelled vertical lines are releases. Click a metric card above for its full breakdown.</p>
    <div class="chartbox"><canvas id="trend" role="img" aria-label="Share of good page views over time for LCP, INP, CLS, FCP and TTFB"></canvas></div>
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
        <td class="num">{{ number_format($t['views']) }}</td>
        @foreach ($core as $m)
          @php [$g, $ni, $p] = $F::split($t, $m); @endphp
          <td class="num"><span class="pill {{ $F::rating($m, $t[$m]) }}">{{ $F::value($m, $t[$m]) }}</span></td>
          <td><span class="minibar"><span style="width:{{ $g }}%;background:var(--good)"></span><span style="width:{{ $ni }}%;background:var(--ni)"></span><span style="width:{{ $p }}%;background:var(--poor)"></span></span></td>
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
  const deploys = {{ \Illuminate\Support\Js::from($deploys->map(fn ($d) => ['t' => $f->bucketLabel($d->deployed_at), 'release' => $d->release])) }};
  const metrics = ['lcp', 'inp', 'cls', 'fcp', 'ttfb'];
  const names = {{ \Illuminate\Support\Js::from(collect(['lcp', 'inp', 'cls', 'fcp', 'ttfb'])->mapWithKeys(fn ($m) => [$m => $F::LABELS[$m]])) }};
  const canvas = document.getElementById('trend');
  if (!rows.length) return;
  pw.goodShare(canvas, rows, metrics, names, deploys);
})();
</script>
@endpush

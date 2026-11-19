@extends('perf.shell')
@php $F = \App\Support\Fmt::class; @endphp
@section('title', 'Lab tests · '.$site->name.' · PerfWatch')
@section('heading', 'Lab tests')
@section('intro')
  Scheduled Lighthouse tests (median of 3 runs) every {{ $site->lab_interval_minutes >= 60 ? ($site->lab_interval_minutes / 60).' hours' : $site->lab_interval_minutes.' minutes' }}, next to what real visitors experienced on the same page over the {{ strtolower($f->rangeLabel()) }}.
  @if ($site->psi_enabled) Google PageSpeed Insights also tests the same pages once a day, as a second opinion from Google's servers. @endif
  @can('admin') Choose the pages {{ $site->psi_enabled ? '' : 'or turn on PageSpeed Insights ' }}in <a href="{{ route('site.settings', $site) }}">settings</a>. @endcan
@endsection
@section('actions')
  <form method="post" action="{{ route('site.lab.run', $site) }}">@csrf <button type="submit" class="primary">Run tests now</button></form>
@endsection

@section('page')
@if (empty($lab))
  <section class="panel"><p class="empty">No lab results yet. Click "Run tests now"; results appear here after a few minutes.</p></section>
@else
  @php
    $scoreClass = fn ($s) => $s === null ? '' : ($s >= 90 ? 'good' : ($s >= 50 ? 'ni' : 'poor'));
    $rank = ['good' => 0, 'ni' => 1, 'poor' => 2];
  @endphp
  @foreach ($lab as $idx => $r)
    @php $p = $r['psi']; @endphp
    <section class="panel">
      <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap">
        <div><h2 style="margin:0"><a href="{{ $r['url'] }}" target="_blank" rel="noopener">{{ $r['path'] }}</a> <span class="tag">{{ $r['device'] }}</span></h2>
          <span class="hint">@if ($r['runs_total']) Last tested {{ $r['last_run'] }} UTC · {{ $r['runs_total'] }} tests so far @else Not lab-tested yet @endif
            @if ($p) · PSI {{ $p['last_run'] }} UTC @endif</span></div>
        <div style="display:flex;gap:24px;text-align:right">
          @if ($r['runs_total'] && ! $r['error'])
            <div><div class="hint">Lighthouse score</div><div class="big {{ $scoreClass($r['score']) }}" style="font-size:30px;font-weight:700">{{ $r['score'] !== null ? round($r['score']) : '–' }}</div></div>
          @endif
          @if ($p && ! $p['error'])
            <div><div class="hint">Google PSI score</div><div class="big {{ $scoreClass($p['score']) }}" style="font-size:30px;font-weight:700">{{ $p['score'] !== null ? round($p['score']) : '–' }}</div></div>
          @endif
        </div>
      </div>
      @if ($p && $p['error'])
        <div class="error">Google PageSpeed Insights: {{ \Illuminate\Support\Str::limit($p['error'], 300) }}</div>
      @endif
      @if ($r['error'])
        <div class="error">{{ \Illuminate\Support\Str::limit($r['error'], 300) }}</div>
      @endif
      @php $labOk = $r['runs_total'] && ! $r['error']; $psiOk = $p && ! $p['error']; @endphp
      @if ($labOk || $psiOk)
      <div style="overflow-x:auto"><table style="margin-top:10px">
        <thead><tr><th></th><th class="num">LCP</th><th class="num">CLS</th><th class="num">TTFB</th><th class="num">FCP</th><th class="num">TBT</th><th class="num">INP</th><th class="num">Page weight</th></tr></thead>
        <tbody>
          @if ($labOk)
          <tr><td><strong>Lab</strong></td>
            @foreach (['lcp', 'cls', 'ttfb', 'fcp'] as $m)<td class="num"><span class="pill {{ $F::rating($m, $r[$m]) }}">{{ $F::value($m, $r[$m]) }}</span></td>@endforeach
            <td class="num">{{ $F::value('tbt', $r['tbt']) }}</td><td class="num hint">not measurable</td>
            <td class="num">{{ $F::bytes($r['page_bytes']) }} · {{ $r['requests'] }} requests</td></tr>
          @endif
          @if ($psiOk)
          <tr><td style="white-space:nowrap"><strong>Google PSI</strong> <a class="hint" href="https://pagespeed.web.dev/report?{{ http_build_query(['url' => $r['url'], 'form_factor' => $r['device'] === 'desktop' ? 'desktop' : 'mobile']) }}" target="_blank" rel="noopener">open ↗</a></td>
            @foreach (['lcp', 'cls', 'ttfb', 'fcp'] as $m)<td class="num"><span class="pill {{ $F::rating($m, $p[$m]) }}">{{ $F::value($m, $p[$m]) }}</span></td>@endforeach
            <td class="num">{{ $F::value('tbt', $p['tbt']) }}</td><td class="num hint">not measurable</td>
            <td class="num">{{ $F::bytes($p['page_bytes']) }} · {{ $p['requests'] }} requests</td></tr>
          @endif
          <tr><td><strong>Real visitors</strong> <span class="hint">p75</span></td>
            @foreach (['lcp', 'cls', 'ttfb'] as $m)<td class="num"><span class="pill {{ $F::rating($m, $r['field'][$m] ?? null) }}">{{ $F::value($m, $r['field'][$m] ?? null) }}</span></td>@endforeach
            <td class="num hint">–</td><td class="num hint">–</td>
            <td class="num"><span class="pill {{ $F::rating('inp', $r['field']['inp'] ?? null) }}">{{ $F::value('inp', $r['field']['inp'] ?? null) }}</span></td>
            <td class="num hint">{{ $r['field'] ? number_format($r['field']['views']).' page views' : 'no visits yet' }}</td></tr>
        </tbody>
      </table></div>
      @php
        // Where the lab and real visitors land in different ratings, say which way and why it usually happens.
        $src = $labOk ? $r : ($psiOk ? $p : null);
        $gaps = [];
        if ($src && $r['field'] && $r['field']['views'] >= 20) {
            foreach (['lcp', 'cls', 'ttfb'] as $m) {
                $lr = $F::rating($m, $src[$m]); $fr = $F::rating($m, $r['field'][$m]);
                if ($lr !== 'none' && $fr !== 'none' && $lr !== $fr) {
                    $gaps[] = ['m' => $m, 'fieldWorse' => $rank[$fr] > $rank[$lr], 'lab' => $src[$m], 'field' => $r['field'][$m]];
                }
            }
        }
      @endphp
      @if ($gaps)
        @php
          $list = fn ($set) => collect($set)->map(fn ($gp) => $F::LABELS[$gp['m']].' ('.$F::value($gp['m'], $gp['field']).' for visitors, '.$F::value($gp['m'], $gp['lab']).' in the lab)')->join(', ', ' and ');
          $worse = array_filter($gaps, fn ($gp) => $gp['fieldWorse']);
          $better = array_filter($gaps, fn ($gp) => ! $gp['fieldWorse']);
        @endphp
        <div class="labgap">
          @if ($worse)
            <div><strong>Real visitors fare worse than the lab</strong> on {{ $list($worse) }}. They're likely on slower devices or networks than the test, or get content the test doesn't: personalisation, consent banners, cache misses.</div>
          @endif
          @if ($better)
            <div @if ($worse) style="margin-top:6px" @endif><strong>The lab is harsher than real visitors</strong> on {{ $list($better) }}. The lab simulates a slow phone and most visitors are faster, so go by real visitors here.</div>
          @endif
        </div>
      @endif
      @php $history = $scores[$r['url'].'|'.$r['device']] ?? []; @endphp
      @if (count($history) > 1)
        <h3 style="font-size:13px;margin:16px 0 0">Score history</h3>
        <div class="chartbox short"><canvas class="labhist" data-i="{{ $idx }}" data-title="{{ $r['path'] }} {{ $r['device'] }} lab score" role="img" aria-label="Lab score history for {{ $r['path'] }} on {{ $r['device'] }}. Use the Table button for the numbers."></canvas></div>
      @endif
      @php $opps = $labOk && $r['opportunities'] ? $r['opportunities'] : ($psiOk ? $p['opportunities'] : []); @endphp
      @if ($opps)
        <h3 style="font-size:13px;margin:14px 0 4px">Top opportunities @if (! ($labOk && $r['opportunities']))<span class="hint" style="font-weight:400">from Google PSI</span>@endif</h3>
        <ul style="margin:0;padding-left:18px">
          @foreach (array_slice($opps, 0, 5) as $o)
            <li>{{ $o['title'] }}@if (! empty($o['ms'])) <span class="hint">· could save about {{ number_format($o['ms']) }} ms</span>@endif</li>
          @endforeach
        </ul>
      @endif
      @endif
    </section>
  @endforeach
@endif
@endsection

@push('scripts')
<script>
(() => {
  const scores = {{ \Illuminate\Support\Js::from(collect($lab)->map(fn ($r) => $scores[$r['url'].'|'.$r['device']] ?? [])->values()) }};
  const deploys = {{ \Illuminate\Support\Js::from($labDeploys) }};
  document.querySelectorAll('canvas.labhist').forEach((c) => pw.labHistory(c, scores[c.dataset.i], deploys));
})();
</script>
@endpush

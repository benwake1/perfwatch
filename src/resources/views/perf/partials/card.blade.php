{{-- One metric card: p75, change vs previous period, rating split. Needs $m, $summary, $previous, $f, $site, $F. --}}
@php
  [$g, $ni, $p, $n] = $F::split($summary, $m);
  $v = $summary[$m] ?? null;
  $chg = $F::delta($summary, $previous, $m);
@endphp
<a class="card metric" href="{{ $f->url('site.metric', [$site, 'metric' => $m]) }}">
  <div class="k">{{ $F::LABELS[$m] }} <span>· {{ $F::NAMES[$m] }}</span></div>
  <div class="v {{ $F::rating($m, $v) }}">{{ $n ? $F::value($m, $v) : '–' }}</div>
  @if ($chg !== null && abs($chg) >= 1 && $n)
    <div class="delta {{ $chg < 0 ? 'good' : 'poor' }}">{{ $chg > 0 ? '▲' : '▼' }} {{ round(abs($chg)) }}% vs previous period</div>
  @else
    <div class="delta" style="color:var(--muted)">{{ ! $n ? 'No data yet' : ($chg === null ? 'Not enough earlier data to compare' : 'No change vs previous period') }}</div>
  @endif
  <div class="bar" aria-hidden="true"><span class="g" style="width:{{ $g }}%"></span><span class="n" style="width:{{ $ni }}%"></span><span class="p" style="width:{{ $p }}%"></span></div>
  <div class="legend">{{ round($g) }}% good · {{ round($ni) }}% need improvement · {{ round($p) }}% poor</div>
</a>

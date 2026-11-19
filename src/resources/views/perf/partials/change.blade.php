{{-- p75 before → after for one metric. Needs $m, $before, $after (rows with {m}, {m}_n). --}}
@php
  $F = \App\Support\Fmt::class;
  $nb = $before[$m.'_n'] ?? 0; $na = $after[$m.'_n'] ?? 0;
  $d = $F::delta($after, $before, $m);
@endphp
@if (! $nb || ! $na)
  <span class="hint">–</span>
@else
  <span class="pill {{ $F::rating($m, $before[$m]) }}">{{ $F::value($m, $before[$m]) }}</span> → <span class="pill {{ $F::rating($m, $after[$m]) }}">{{ $F::value($m, $after[$m]) }}</span>
  @if ($d === null)
    <span class="chg same" title="Under 30 views on one side, so the change isn't reliable">few views</span>
  @elseif (abs($d) < 5)
    <span class="chg same">≈ same</span>
  @else
    <span class="chg {{ $d > 0 ? 'worse' : 'better' }}">{{ $d > 0 ? '▲' : '▼' }} {{ abs(round($d)) }}% {{ $d > 0 ? 'worse' : 'better' }}</span>
  @endif
@endif

@extends('perf.shell')
@php
  $F = \App\Support\Fmt::class;
  $w = $total['window'];
  $span = ['from' => gmdate('Y-m-d\TH:i', $w['start'] - $w['start'] % 3600), 'to' => gmdate('Y-m-d\TH:i', (int) ceil(max($w['end'], $w['at'] + 3600) / 3600) * 3600)];
@endphp
@section('title', $deploy->release.' · Releases · '.$site->name.' · PerfWatch')
@section('heading')
  <span class="kind {{ $deploy->isNote() ? 'note' : 'release' }}" style="vertical-align:middle">{{ $deploy->isNote() ? '✎ note' : 'release' }}</span> {{ $deploy->release }}
@endsection
@section('intro')
  {{ $deploy->deployed_at->utc()->format('j M Y H:i') }} UTC.@if ($deploy->note) {{ $deploy->note }}.@endif
  Comparing {{ $w['before_h'] + 0 }} hours before with {{ $w['after_h'] + 0 }} hours after, all visitors.
  <a href="{{ route('site.releases', $site) }}">All releases &amp; notes</a> ·
  <a href="{{ route('site', $site).'?'.http_build_query($span) }}">See these hours on the overview</a>
@endsection

@section('page')
<div class="cards" style="margin-top:6px">
  @foreach (['lcp', 'inp', 'cls', 'fcp', 'ttfb'] as $m)
    <div class="card" style="padding:14px">
      <div class="hint"><b>{{ $F::LABELS[$m] }}</b> · {{ $F::NAMES[$m] }}</div>
      <div style="margin-top:8px">@include('perf.partials.change', ['before' => $total['before'], 'after' => $total['after']])</div>
      <div class="hint" style="margin-top:6px">{{ number_format($total['before'][$m.'_n'] ?? 0) }} → {{ number_format($total['after'][$m.'_n'] ?? 0) }} measurements</div>
    </div>
  @endforeach
</div>

<section class="panel">
  <h2>By page type</h2>
  <p class="sub">Where the change landed. Click a row to see that page type around this time.</p>
  @if (! $types)
    <p class="empty">No page views either side of this marker.</p>
  @else
  <div style="overflow-x:auto"><table>
    <thead><tr><th>Page type</th><th class="num">Views before → after</th>@foreach (['lcp', 'inp', 'cls'] as $m)<th>{{ $F::LABELS[$m] }} p75</th>@endforeach</tr></thead>
    <tbody>
    @foreach ($types as $type => $sides)
      @php $b = $sides['before'] ?? ['views' => 0]; $a = $sides['after'] ?? ['views' => 0]; @endphp
      <tr class="click" data-href="{{ route('site', $site).'?'.http_build_query($span + ['type' => $type]) }}">
        <td><strong>{{ $type }}</strong></td>
        <td class="num">{{ number_format($b['views']) }} → {{ number_format($a['views']) }}</td>
        @foreach (['lcp', 'inp', 'cls'] as $m)
          <td style="white-space:nowrap">@include('perf.partials.change', ['before' => $b, 'after' => $a])</td>
        @endforeach
      </tr>
    @endforeach
    </tbody>
  </table></div>
  <p class="hint">▲ worse and ▼ better are changes in p75 of 5% or more. "Few views" means one side has under 30, too few to trust.</p>
  @endif
</section>
@endsection

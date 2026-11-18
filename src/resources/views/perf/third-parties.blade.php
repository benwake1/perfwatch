@extends('perf.shell')
@php
  $F = \App\Support\Fmt::class;
  $third = collect($scripts)->where('third_party', 1);
  $totalMs = max(1, collect($scripts)->sum('script_ms'));
  $thirdShare = round(100 * $third->sum('script_ms') / $totalMs);
@endphp
@section('title', 'Scripts & third parties · '.$site->name.' · PerfWatch')
@section('heading', 'Scripts & third parties')
@section('intro', 'Which scripts run when visitors click, tap or type, measured with Long Animation Frames in Chromium browsers. Long scripts here are the usual cause of poor INP.')

@section('page')
@if (empty($scripts))
  <section class="panel"><p class="empty">No script attribution yet. It needs Chromium visitors who interact with the page.</p></section>
@else
<section class="panel">
  <div class="stat">
    <div><div class="hint">Script time from third parties</div><div class="big {{ $thirdShare >= 50 ? 'poor' : ($thirdShare >= 25 ? 'ni' : 'good') }}">{{ $thirdShare }}%</div></div>
    <div><div class="hint">Third-party hosts seen</div><div class="big">{{ $third->count() }}</div></div>
    <div><div class="hint">Slow interactions with a third-party script on top</div><div class="big">{{ number_format($third->sum('slow')) }}</div></div>
  </div>
  <div class="partbar" style="margin-top:16px">
    @foreach (collect($scripts)->take(6) as $i => $s)
      <div style="width:{{ 100 * $s['script_ms'] / $totalMs }}%;background:{{ $s['third_party'] ? ['#c8312b', '#d0632c', '#d08a2c', '#b8a12a', '#8b74d6', '#6f6f69'][$i] : 'var(--accent)' }}" title="{{ $s['host'] }}">{{ $s['host'] }}</div>
    @endforeach
  </div>
  <div class="hint">Share of script time during interactions, by host. Blue is your own code.</div>
</section>
<section class="panel">
  <h2>All script hosts</h2>
  @include('perf.partials.scripts', ['scripts' => $scripts])
</section>
@endif
@endsection

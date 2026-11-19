@extends('perf.layout')
@section('title', 'Sites · PerfWatch')
@php $F = \App\Support\Fmt::class; @endphp

@section('content')
<div style="display:flex;justify-content:space-between;align-items:flex-end;gap:12px">
  <div><h1>Sites</h1><p class="sub" style="margin:0">Mobile p75 over the last 7 days from real users.</p></div>
  @can('admin')<a href="{{ route('site.create') }}"><button type="button" class="primary">Add a site</button></a>@endcan
</div>

@if ($error)
  <div class="error">Can't reach ClickHouse: {{ $error }}</div>
@endif

<section class="panel">
@if ($sites->isEmpty())
  @can('admin')
    <p class="empty">No sites yet. <a href="{{ route('site.create') }}">Add your first site</a> to get a snippet for its pages.</p>
  @else
    <p class="empty">No sites yet. An admin needs to add one.</p>
  @endcan
@else
  <table>
    <thead><tr>
      <th>Site</th><th class="num">Page views</th>
      @foreach (['lcp', 'inp', 'cls'] as $m) <th class="num">{{ $F::LABELS[$m] }}</th> @endforeach
      <th>Core Web Vitals</th>
    </tr></thead>
    <tbody>
    @foreach ($sites as $site)
      @php
        $s = $summaries[$site->id] ?? [];
        $ratings = collect(['lcp', 'inp', 'cls'])->map(fn ($m) => $F::rating($m, $s[$m] ?? null));
        $verdict = $ratings->contains('none') ? 'none' : ($ratings->every(fn ($r) => $r === 'good') ? 'good' : 'poor');
      @endphp
      <tr>
        <td><a href="{{ route('site', $site) }}"><strong>{{ $site->name }}</strong></a><br><span class="mono" style="color:var(--muted)">{{ $site->origin }}</span></td>
        <td class="num">{!! \App\Support\Fmt::views($s ?? []) !!}</td>
        @foreach (['lcp', 'inp', 'cls'] as $m)
          <td class="num"><span class="pill {{ $F::rating($m, $s[$m] ?? null) }}">{{ $F::value($m, $s[$m] ?? null) }}</span></td>
        @endforeach
        <td><span class="pill {{ $verdict }}">{{ ['good' => 'Passing', 'poor' => 'Failing', 'none' => 'Not enough data'][$verdict] }}</span></td>
      </tr>
    @endforeach
    </tbody>
  </table>
@endif
</section>
@endsection

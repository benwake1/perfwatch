@extends('perf.shell')
@php $F = \App\Support\Fmt::class; @endphp
@section('title', 'Pages · '.$site->name.' · PerfWatch')
@section('heading', 'Pages')
@section('intro', 'Every URL that real visitors loaded, busiest first. Click a page to filter the whole dashboard to it.')

@section('page')
<section class="panel">
  <input type="search" id="pagesearch" placeholder="Filter by URL or page type…" style="width:100%;max-width:420px;margin-bottom:10px">
  @if (empty($pages))
    <p class="empty">No page views in this range.</p>
  @else
  <table id="pagetable">
    <thead><tr><th>Page</th><th>Page type</th><th class="num">Views</th>
      @foreach (['lcp', 'inp', 'cls', 'ttfb'] as $m)<th class="num">{{ $F::LABELS[$m] }}</th>@endforeach
      <th>LCP rating split</th></tr></thead>
    <tbody>
    @foreach ($pages as $p)
      <tr class="click" data-href="{{ $f->url('site', [$site], ['path' => $p['path']]) }}" data-search="{{ strtolower($p['path'].' '.$p['template']) }}">
        <td><code>{{ $p['path'] }}</code></td>
        <td>{{ $p['template'] }}</td>
        <td class="num">{!! \App\Support\Fmt::views($p) !!}</td>
        @foreach (['lcp', 'inp', 'cls', 'ttfb'] as $m)
          <td class="num"><span class="pill {{ $F::rating($m, $p[$m]) }}">{{ $F::value($m, $p[$m]) }}</span></td>
        @endforeach
        @php [$g, $ni, $pp] = $F::split($p, 'lcp'); @endphp
        <td style="white-space:nowrap">@include('perf.partials.ratingbar', ['p' => $pp]) <span class="hint">{{ $F::pct($p['lcp_poor'], $p['lcp_n']) }} poor</span></td>
      </tr>
    @endforeach
    </tbody>
  </table>
  @endif
</section>
@endsection

@push('scripts')
<script>
document.getElementById('pagesearch')?.addEventListener('input', (e) => {
  const q = e.target.value.toLowerCase();
  document.querySelectorAll('#pagetable tbody tr').forEach((tr) => { tr.hidden = q && !tr.dataset.search.includes(q); });
});
</script>
@endpush

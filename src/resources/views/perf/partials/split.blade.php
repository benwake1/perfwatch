{{-- One metric split by a dimension. Needs $metric, $column, $label, $rows, $f, $site, $F; optional $sparks (value => p75 per slot). Rows link to that filter when the column is filterable. --}}
@php $key = \App\Support\Filters::keyFor($column); @endphp
<section class="panel">
  <h2>By {{ strtolower($label) }}</h2>
  @if (empty($rows))
    <p class="empty">No data.</p>
  @else
  <table>
    <thead><tr><th>{{ $label }}</th><th class="num">Views</th><th class="num">p75</th>@if (! empty($sparks))<th>Trend</th>@endif<th>Rating split</th><th class="num">Poor</th></tr></thead>
    <tbody>
    @foreach ($rows as $r)
      @php [$g, $ni, $p] = $F::split($r, $metric); @endphp
      <tr @if ($key && $r['value'] !== '(not set)') class="click" data-href="{{ $f->url($section === 'overview' ? 'site' : 'site.metric', $section === 'overview' ? [$site] : [$site, 'metric' => $metric], [$key => $r['value']]) }}" @endif>
        <td>{{ $r['value'] }}</td>
        <td class="num">{!! \App\Support\Fmt::views($r) !!}</td>
        <td class="num"><span class="pill {{ $F::rating($metric, $r[$metric]) }}">{{ $F::value($metric, $r[$metric]) }}</span></td>
        @if (! empty($sparks))<td>{!! $F::sparkline($metric, $sparks[$r['value']] ?? []) !!}</td>@endif
        <td>@include('perf.partials.ratingbar')</td>
        <td class="num" style="color:var(--muted)">{{ round($p) }}%</td>
      </tr>
    @endforeach
    </tbody>
  </table>
  @endif
</section>

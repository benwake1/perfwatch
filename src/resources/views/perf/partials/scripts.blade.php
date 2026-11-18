{{-- Script hosts behind INP interactions. Needs $scripts, $F. --}}
<table>
  <thead><tr><th>Script host</th><th class="num">Interactions</th><th class="num">Slow</th><th class="num">Script time</th><th class="num">Avg per interaction</th><th class="num">INP p75</th><th class="num">Pages</th><th>Example</th></tr></thead>
  <tbody>
  @foreach ($scripts as $s)
    <tr>
      <td><strong>{{ $s['host'] }}</strong> <span class="tag">{{ $s['third_party'] ? '3rd party' : '1st party' }}</span></td>
      <td class="num">{{ number_format($s['interactions']) }}</td>
      <td class="num">{{ number_format($s['slow']) }}</td>
      <td class="num">{{ number_format($s['script_ms'] / 1000, 1) }} s</td>
      <td class="num">{{ $s['avg_ms'] }} ms</td>
      <td class="num"><span class="pill {{ $F::rating('inp', $s['inp_p75']) }}">{{ $F::value('inp', $s['inp_p75']) }}</span></td>
      <td class="num">{{ number_format($s['pages']) }}</td>
      <td><code>{{ \Illuminate\Support\Str::limit(preg_replace('#^https?://#', '', $s['example_url']), 50) }}</code>@if ($s['invoker'])<br><span class="hint">{{ \Illuminate\Support\Str::limit($s['invoker'], 50) }}</span>@endif</td>
    </tr>
  @endforeach
  </tbody>
</table>

@extends('perf.shell')
@php $F = \App\Support\Fmt::class; @endphp
@section('title', 'Releases & notes · '.$site->name.' · PerfWatch')
@section('heading', 'Releases & notes')
@section('intro')
  What changed, and how real visitors' experience moved. Each marker compares up to 24 hours before it with up to 24 hours after, stopping at the marker next to it so two changes don't blur together. Releases come from your deploy pipeline; notes are added by hand.
@endsection

@section('page')
@auth
<section class="panel">
  <h2>Add a note</h2>
  <p class="sub">Mark something that isn't a code release, like a CDN change, a marketing campaign or a third-party outage. Notes show on every time chart.</p>
  <form method="post" action="{{ route('note.store', $site) }}" class="form row">
    @csrf
    <label>Note <input name="release" required maxlength="100" placeholder="Switched CDN" value="{{ old('release') }}"></label>
    <label>Details <input name="note" maxlength="255" placeholder="Optional" value="{{ old('note') }}"></label>
    <label>When (UTC) <input name="at" type="datetime-local" value="{{ old('at', now()->utc()->format('Y-m-d\TH:i')) }}"></label>
    <div><button type="submit">Add note</button></div>
  </form>
  @if ($errors->any())<div class="error">@foreach ($errors->all() as $e) {{ $e }}<br> @endforeach</div>@endif
</section>
@endauth

<section class="panel">
  <h2>Last 90 days</h2>
  @if ($markers->isEmpty())
    <p class="empty">No releases or notes yet. @auth Add a note above, or send releases from your deploy pipeline (see <a href="{{ route('site.install', $site) }}">Install</a>). @endauth</p>
  @else
  <div style="overflow-x:auto"><table>
    <thead><tr><th>When (UTC)</th><th>Marker</th><th class="num">Views before → after</th>
      @foreach (['lcp', 'inp', 'cls'] as $m)<th>{{ $F::LABELS[$m] }} p75</th>@endforeach<th></th></tr></thead>
    <tbody>
    @foreach ($markers as $d)
      @php $c = $compare[$d->id] ?? null; @endphp
      <tr class="click" data-href="{{ $f->url('site.release', [$site, $d]) }}">
        <td style="white-space:nowrap">{{ $d->deployed_at->utc()->format('j M Y H:i') }}</td>
        <td><span class="kind {{ $d->isNote() ? 'note' : 'release' }}">{{ $d->isNote() ? '✎ note' : 'release' }}</span> <strong>{{ $d->release }}</strong>
          @if ($d->note)<br><span class="hint">{{ $d->note }}</span>@endif
          @if ($d->user)<br><span class="hint">by {{ $d->user->name }}</span>@endif</td>
        @if ($c)
          <td class="num" style="white-space:nowrap">{{ number_format($c['before']['views']) }} → {{ number_format($c['after']['views']) }}
            <br><span class="hint">{{ $c['window']['before_h'] + 0 }} h → {{ $c['window']['after_h'] + 0 }} h</span></td>
          @foreach (['lcp', 'inp', 'cls'] as $m)
            <td style="white-space:nowrap">@include('perf.partials.change', ['before' => $c['before'], 'after' => $c['after']])</td>
          @endforeach
        @else
          <td class="num hint" colspan="4">Older than the latest 25: open it to compare</td>
        @endif
        <td class="num" style="white-space:nowrap">
          <a href="{{ $f->url('site.release', [$site, $d]) }}">Compare</a>
          @auth
            @if (auth()->user()->isAdmin() || ($d->isNote() && $d->user_id === auth()->id()))
              <form method="post" action="{{ route('release.destroy', [$site, $d]) }}" style="display:inline" onsubmit="return confirm('Remove this {{ $d->isNote() ? 'note' : 'release marker' }}?')">@csrf @method('DELETE')<button type="submit" class="link">Remove</button></form>
            @endif
          @endauth
        </td>
      </tr>
    @endforeach
    </tbody>
  </table></div>
  <p class="hint">▲ worse and ▼ better are changes in p75 of 5% or more. "Few views" means one side has under 30, too few to trust.</p>
  @endif
</section>
@endsection

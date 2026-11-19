{{-- Filter bar. Every dropdown submits straight away; active filters show as removable chips. --}}
<form class="filterbar" method="get" action="{{ url()->current() }}" id="filterbar">
  <select name="range" aria-label="Date range" class="set">
    @if ($f->isWindow())
      <option value="{{ $f->range }}" selected data-window>{{ $f->rangeLabel() }}</option>
    @endif
    @foreach (\App\Support\Filters::RANGES as $r => [, $label])
      <option value="{{ $r }}" @selected(! $f->isWindow() && $f->range === $r)>{{ $label }}</option>
    @endforeach
  </select>

  @foreach (['device' => 'All devices', 'type' => 'All page types', 'browser' => 'All browsers', 'country' => 'All countries', 'conn' => 'All connections', 'nav' => 'All navigations', 'release' => 'All releases', 'cache' => 'Any cache state'] as $key => $all)
    @php $values = $options[$key] ?? []; $current = $f->active[$key] ?? null; @endphp
    @if (count($values) > 1 || $current !== null)
      <select name="{{ $key }}" aria-label="{{ $f->label($key) }}" class="{{ $current !== null ? 'set' : '' }}">
        <option value="">{{ $all }}</option>
        @foreach ($values as $v)
          <option value="{{ $v }}" @selected($current === $v)>{{ $v }}</option>
        @endforeach
        @if ($current !== null && ! in_array($current, $values, true))
          <option value="{{ $current }}" selected>{{ $current }}</option>
        @endif
      </select>
    @endif
  @endforeach

  @if (isset($f->active['path']))
    <input type="hidden" name="path" value="{{ $f->active['path'] }}">
  @endif
  @if ($f->isWindow())
    @foreach (['from', 'to'] as $k)<input type="hidden" name="{{ $k }}" value="{{ $f->query()[$k] }}">@endforeach
  @endif
  <noscript><button type="submit">Apply</button></noscript>
  <button type="button" class="sharelink" style="margin-left:auto;font-size:13px;padding:4px 10px" title="Copy a link to this exact view, filters included">Copy link</button>
</form>

@if ($f->active || $f->isWindow())
  <div class="chips">
    @if ($f->isWindow())
      <span class="chip">Time: <strong>{{ $f->rangeLabel() }}</strong><a href="{{ url()->current().(($qs = http_build_query($f->query(['range' => $f->range]))) ? '?'.$qs : '') }}" aria-label="Back to {{ strtolower(\App\Support\Filters::RANGES[$f->range][1]) }}" title="Back to {{ strtolower(\App\Support\Filters::RANGES[$f->range][1]) }}">×</a></span>
    @endif
    @foreach ($f->active as $key => $value)
      <span class="chip">{{ $f->label($key) }}: <strong>{{ $value }}</strong><a href="{{ url()->current().(($qs = http_build_query($f->query([$key => null]))) ? '?'.$qs : '') }}" aria-label="Remove filter">×</a></span>
    @endforeach
    @if (count($f->active) > 1)
      <a href="{{ url()->current().($f->range !== \App\Support\Filters::DEFAULT_RANGE ? '?range='.$f->range : '') }}" style="font-size:12px;align-self:center">Clear all</a>
    @endif
  </div>
@endif

@push('scripts')
<script>
document.getElementById('filterbar')?.addEventListener('change', (e) => {
  const form = e.currentTarget;
  // Choosing a preset range leaves a clicked-in time window.
  if (e.target.name === 'range') form.querySelectorAll('input[name=from],input[name=to]').forEach((i) => (i.disabled = true));
  // Drop empty values so links stay short.
  for (const el of form.elements) if (el.name && !el.value) el.disabled = true;
  form.submit();
});
document.querySelector('#filterbar .sharelink')?.addEventListener('click', (e) => {
  navigator.clipboard.writeText(location.href).then(() => {
    e.target.textContent = 'Link copied';
    setTimeout(() => (e.target.textContent = 'Copy link'), 1800);
  });
});
</script>
@endpush

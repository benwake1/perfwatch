<div class="head">
  <div class="logo">@if ($r['brand']['logo'])<img src="{{ $r['brand']['logo'] }}" alt="">@else<span class="agency">{{ trim($r['brand']['agency'] ?? '') ?: \App\Support\Brand::name() }}</span>@endif</div>
  <div class="what">{{ $r['site']['name'] }} · {{ $r['monthLabel'] }}<br><b style="color: var(--ink2)">{{ $title }}</b></div>
</div>

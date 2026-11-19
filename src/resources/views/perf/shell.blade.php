{{-- Site app shell: sidebar navigation, page heading, filter bar. Pages extend this and fill "heading", "intro" and "page". --}}
@extends('perf.layout')
@section('main_class', 'app')

@section('content')
@php
  $F = \App\Support\Fmt::class;
  $navMetric = fn ($m) => ['m' => $m, 'label' => $F::LABELS[$m], 'name' => $F::NAMES[$m]];
  $link = fn ($route, $extra = []) => $f->url($route, array_merge([$site], $extra));
  $shared = isset($shareLink) && ! auth()->check(); // read-only visitor on a share link
@endphp
<div class="shell">
  <aside class="side"><div class="side-inner">
    @if ($sites->count() > 1 && ! $shared)
      <select aria-label="Site" onchange="location.href=this.value">
        @foreach ($sites as $s)
          <option value="{{ route('site', $s) }}" @selected($s->id === $site->id)>{{ $s->name }}</option>
        @endforeach
      </select>
    @else
      <div style="font-weight:700;padding:4px 8px 10px">{{ $site->name }}</div>
    @endif

    <a href="{{ $link('site') }}" class="{{ $section === 'overview' ? 'on' : '' }}">Overview</a>

    <h4>Core Web Vitals</h4>
    @foreach (['lcp', 'inp', 'cls'] as $m)
      <a href="{{ $link('site.metric', ['metric' => $m]) }}" class="{{ $section === $m ? 'on' : '' }}" title="{{ $F::NAMES[$m] }}">{{ $F::NAMES[$m] }}</a>
    @endforeach

    <h4>Loading</h4>
    @foreach (['ttfb', 'fcp'] as $m)
      <a href="{{ $link('site.metric', ['metric' => $m]) }}" class="{{ $section === $m ? 'on' : '' }}">{{ $F::NAMES[$m] }}</a>
    @endforeach

    <h4>Explore</h4>
    <a href="{{ $link('site.pages') }}" class="{{ $section === 'pages' ? 'on' : '' }}">Pages</a>
    <a href="{{ $link('site.third') }}" class="{{ $section === 'third' ? 'on' : '' }}">Scripts &amp; third parties</a>
    <a href="{{ $link('site.releases') }}" class="{{ $section === 'releases' ? 'on' : '' }}">Releases &amp; notes</a>

    <h4>Lab &amp; Google data</h4>
    <a href="{{ $link('site.lab') }}" class="{{ $section === 'lab' ? 'on' : '' }}">Lab tests</a>
    <a href="{{ $link('site.crux') }}" class="{{ $section === 'crux' ? 'on' : '' }}">Google CrUX</a>

    @unless ($shared)
      <h4>Setup</h4>
      <a href="{{ route('site.install', $site) }}" class="{{ $section === 'install' ? 'on' : '' }}">Install &amp; status</a>
      @can('admin')
        <a href="{{ route('site.settings', $site) }}">Settings</a>
      @endcan
    @endunless
  </div></aside>

  <section class="maincol">
    <div class="pagehead">
      <div>
        <h1>@yield('heading')</h1>
        <p>@yield('intro')</p>
      </div>
      @yield('actions')
    </div>

    @unless (in_array($section, ['install', 'lab', 'crux', 'releases'], true))
      @include('perf.partials.filters')
    @endunless

    @yield('page')
  </section>
  {{-- Slot size of the time charts, so a click can zoom into one slot. --}}
  <script>window.pwBucketMinutes = {{ (int) $f->bucketMinutes() }};</script>
</div>
@endsection

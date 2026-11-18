@extends('perf.shell')
@php
  $base = rtrim(config('app.url'), '/');
  $snippet = $site->snippet($base);
  $src = $base.'/rum.js?key='.$site->public_key;
  $receiving = ($status['views_24h'] ?? 0) > 0;
@endphp
@section('title', 'Install · '.$site->name.' · PerfWatch')
@section('heading', 'Install & status')
@section('intro', 'One line on every page is all PerfWatch needs. It loads asynchronously, is about 7 KB, never blocks rendering, and collects no personal data.')

@section('page')
<div class="status {{ $receiving ? 'ok' : 'wait' }}" id="status">
  <span class="pulse"></span>
  <div id="status-text">
    @if ($receiving)
      <strong>Receiving data.</strong> {{ number_format($status['views_24h']) }} page views from {{ number_format($status['pages_24h']) }} pages in the last 24 hours. Last one {{ \Illuminate\Support\Carbon::parse($status['last_seen'], 'UTC')->diffForHumans() }}.
    @else
      <strong>Waiting for the first page view.</strong> Add the snippet below, then open any page on {{ $site->host() }}. This updates by itself.
    @endif
  </div>
</div>

<section class="panel">
  <h2>1. Add the snippet</h2>
  <p class="sub">Paste it into the <code>&lt;head&gt;</code> of every page, as high as you can.</p>
  <div class="copyrow"><pre class="snippet" id="snip"><code>{{ $snippet }}</code></pre><button type="button" onclick="pw.copy(this, 'snip')">Copy</button></div>

  <div class="tabbar" id="platforms">
    @foreach (['html' => 'Any website', 'gtm' => 'Google Tag Manager', 'wordpress' => 'WordPress', 'shopify' => 'Shopify', 'magento' => 'Magento', 'next' => 'Next.js / React'] as $k => $label)
      <button type="button" data-tab="{{ $k }}" class="{{ $k === 'html' ? 'on' : '' }}">{{ $label }}</button>
    @endforeach
  </div>

  <div data-panel="html">
    <p>Add the line to your shared layout or header template, just before <code>&lt;/head&gt;</code>. One template usually covers the whole site.</p>
  </div>
  <div data-panel="gtm" hidden>
    <ol>
      <li>In Google Tag Manager, open the site's container and choose <strong>Tags → New → Custom HTML</strong>.</li>
      <li>Paste the snippet above as the HTML.</li>
      <li>Set the trigger to <strong>Initialization – All Pages</strong> (or All Pages), so it loads as early as possible.</li>
      <li>Save, then <strong>Submit</strong> to publish the container.</li>
    </ol>
    <p class="hint">The site key is part of the script URL, so it works even though GTM re-creates the script tag.</p>
  </div>
  <div data-panel="wordpress" hidden>
    <p>Easiest: install a header-scripts plugin such as <strong>WPCode</strong>, add a new <strong>Site-wide header</strong> snippet, and paste the line above. Or add this to your theme's <code>functions.php</code>:</p>
    <div class="copyrow"><pre class="snippet" id="wp"><code>add_action('wp_head', function () {
    echo '{{ $snippet }}';
}, 1);</code></pre><button type="button" onclick="pw.copy(this, 'wp')">Copy</button></div>
  </div>
  <div data-panel="shopify" hidden>
    <ol>
      <li>Go to <strong>Online Store → Themes → … → Edit code</strong>.</li>
      <li>Open <code>layout/theme.liquid</code> and paste the snippet just before <code>&lt;/head&gt;</code>.</li>
      <li>For page types, add this line too. Shopify fills in product, collection, cart and so on:</li>
    </ol>
    <div class="copyrow"><pre class="snippet" id="shop"><code>&lt;meta name="page-type" content="@{{ template.name }}"&gt;</code></pre><button type="button" onclick="pw.copy(this, 'shop')">Copy</button></div>
  </div>
  <div data-panel="magento" hidden>
    <p>In the admin, go to <strong>Content → Design → Configuration</strong>, edit your store view, open <strong>HTML Head → Scripts and Style Sheets</strong>, paste the snippet and save. Then flush the cache. With Hyvä or a custom theme you can add it to your <code>default_head_blocks.xml</code> instead.</p>
    <p>Optional: install the <strong>PerfWatch_Meta</strong> module (<code>perfwatch/module-meta</code>). It tags every page with its type (product, category, checkout…) and whether it can be served from the full-page cache, so you can filter by <strong>Full-page cache</strong> and see what <code>cacheable="false"</code> blocks cost you.</p>
  </div>
  <div data-panel="next" hidden>
    <p>Add it once in your root layout (<code>app/layout.tsx</code>) with Next.js's <code>Script</code> component:</p>
    <div class="copyrow"><pre class="snippet" id="next"><code>import Script from 'next/script';

// inside &lt;html&gt;…&lt;body&gt;
&lt;Script src="{{ $src }}" strategy="afterInteractive" /&gt;</code></pre><button type="button" onclick="pw.copy(this, 'next')">Copy</button></div>
    <p class="hint">For other single-page apps, put the snippet in <code>index.html</code>. PerfWatch measures each full page load. Route changes inside the app aren't measured separately yet.</p>
  </div>
</section>

<section class="panel">
  <h2>2. Page types (optional)</h2>
  <p class="sub">PerfWatch groups URLs automatically (for example <code>/products/*</code>). For exact names, tell it the page type in whichever way is easiest:</p>
  <div class="copyrow"><pre class="snippet" id="pt"><code>&lt;meta name="page-type" content="Product page"&gt;</code></pre><button type="button" onclick="pw.copy(this, 'pt')">Copy</button></div>
  <p class="hint">Or set <code>&lt;html data-page-type="Product page"&gt;</code>, or <code>window.PERFWATCH_PAGE_TYPE = 'Product page'</code> before the snippet. @can('admin')You can also map URL patterns to page types in <a href="{{ route('site.settings', $site) }}">settings</a>; those rules win over everything else.@endcan</p>
</section>

<section class="panel">
  <h2>3. Mark releases (optional)</h2>
  <p class="sub">Releases appear as dashed lines on every chart and as a filter, so you can see what a deploy did.</p>
  <p>Add the version to the script URL, e.g. <code>{{ $src }}&amp;release=v1.42.0</code>.
  @can('admin') Or call this from your deploy pipeline:</p>
  <div class="copyrow"><pre class="snippet" id="deploy"><code>curl -X POST {{ $base }}/api/deploys -H "Authorization: Bearer {{ $site->deploy_token }}" -d release=$GIT_SHA</code></pre><button type="button" onclick="pw.copy(this, 'deploy')">Copy</button></div>
  @else</p>@endcan
</section>

<section class="panel">
  <h2>Good to know</h2>
  <ul style="margin:0;padding-left:18px">
    <li>Only page views from <strong>{{ $site->host() }}</strong> and its subdomains are counted. Staging copies on other domains are ignored.</li>
    <li>If your site has a Content Security Policy, allow <code>{{ parse_url($base, PHP_URL_HOST) }}</code> in <code>script-src</code> and <code>connect-src</code>.</li>
    <li>INP and script attribution come from Chromium browsers (Chrome, Edge, Samsung Internet). Safari and Firefox still report the metrics they support.</li>
    <li>Collecting from {{ round($site->sample_rate * 100) }}% of page views. @can('admin')Change this in <a href="{{ route('site.settings', $site) }}">settings</a>.@endcan</li>
  </ul>
</section>
@endsection

@push('scripts')
<script>
document.querySelectorAll('#platforms button').forEach((b) => b.addEventListener('click', () => {
  document.querySelectorAll('#platforms button').forEach((x) => x.classList.toggle('on', x === b));
  document.querySelectorAll('[data-panel]').forEach((p) => { p.hidden = p.dataset.panel !== b.dataset.tab; });
}));
(() => {
  const box = document.getElementById('status'), text = document.getElementById('status-text');
  const ago = (s) => { const d = Math.round((Date.now() - Date.parse(s.replace(' ', 'T') + 'Z')) / 1000); return d < 60 ? 'just now' : d < 3600 ? Math.round(d / 60) + ' min ago' : Math.round(d / 3600) + ' h ago'; };
  async function poll() {
    try {
      const s = await (await fetch({{ \Illuminate\Support\Js::from(route('site.install.status', $site)) }}, { headers: { Accept: 'application/json' } })).json();
      if (s.views_24h > 0) {
        box.className = 'status ok';
        text.innerHTML = '<strong>Receiving data.</strong> ' + Number(s.views_24h).toLocaleString() + ' page views from ' + s.pages_24h + ' pages in the last 24 hours. Last one ' + ago(s.last_seen) + '.';
      }
    } catch (e) { /* try again next tick */ }
  }
  setInterval(poll, 5000);
})();
</script>
@endpush

<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>{{ $title }}</title>
<style>
  :root { color-scheme: light; --ink: #111827; --muted: #4b5563; --line: #d1d5db; --soft: #f3f4f6; --good: #166534; --ni: #92400e; --poor: #991b1b; }
  * { box-sizing: border-box; }
  body { margin: 0; background: #fff; color: var(--ink); font: 16px/1.55 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
  main { max-width: 960px; margin: 0 auto; padding: 24px 16px 64px; }
  h1 { font-size: 1.8rem; line-height: 1.2; margin: 0 0 .5rem; }
  h2 { font-size: 1.3rem; margin: 2rem 0 .5rem; }
  h3 { font-size: 1.1rem; margin: 1.5rem 0 .5rem; }
  p, li { max-width: 72ch; }
  a { color: #1d4ed8; }
  .bar { position: sticky; top: 0; background: var(--soft); border-bottom: 1px solid var(--line); padding: 10px 16px; font-size: .9rem; }
  .bar div { max-width: 960px; margin: 0 auto; display: flex; flex-wrap: wrap; gap: 8px 16px; align-items: center; }
  .bar a, .bar button { font: inherit; }
  .bar button { border: 1px solid var(--line); background: #fff; border-radius: 6px; padding: 4px 10px; cursor: pointer; }
  .draft { border-left: 4px solid var(--ni); background: #fffbeb; padding: 10px 14px; margin: 0 0 1.5rem; max-width: none; }
  .muted { color: var(--muted); }
  .sum { display: flex; flex-wrap: wrap; gap: 8px 20px; margin: 1rem 0; padding: 0; list-style: none; }
  .sum li { white-space: nowrap; }
  table { width: 100%; border-collapse: collapse; margin-top: 1rem; font-size: .92rem; }
  caption { text-align: left; font-weight: 600; margin-bottom: .4rem; }
  th, td { border: 1px solid var(--line); padding: 6px 8px; text-align: left; vertical-align: top; }
  th { background: var(--soft); }
  td.c { white-space: nowrap; }
  .supports { color: var(--good); } .partial, .none { color: var(--ni); } .not { color: var(--poor); }
  .wrap { overflow-x: auto; }
  @media print { .bar { display: none; } main { padding: 0; } a { color: inherit; } }
</style>
</head>
<body>
@unless ($download)
<nav class="bar" aria-label="Download">
  <div>
    @if ($kind === 'statement')
      <a href="?format=md{{ request('scan') ? '&scan='.e(request('scan')) : '' }}">Download Markdown</a>
    @else
      <a href="?format=csv{{ request('scan') ? '&scan='.e(request('scan')) : '' }}">Download CSV</a>
    @endif
    <a href="?download=1{{ request('scan') ? '&scan='.e(request('scan')) : '' }}">Download HTML</a>
    <button type="button" onclick="window.print()">Print or save as PDF</button>
  </div>
</nav>
@endunless
<main>
  <p class="draft"><strong>Draft for you to check.</strong> Made by PerfWatch from the scan of {{ $d['scanned'] }} and the results checked by hand. Fill in the parts in [square brackets], check every statement is true, and have it reviewed before you publish it. Not legal advice.</p>

  @if ($kind === 'statement')
    {!! $body !!}
  @else
    <h1>{{ $title }}</h1>
    <p>Conformance of {{ $d['origin'] }} with <strong>{{ $d['standard'] }}</strong>, in the layout of the WCAG section of an Accessibility Conformance Report.</p>
    <ul class="sum">
      <li>Evaluated {{ $d['scanned'] }}</li>
      <li>{{ $d['pages'] }} {{ $d['pages'] === 1 ? 'page' : 'pages' }}, {{ $d['types'] }} {{ $d['types'] === 1 ? 'page type' : 'page types' }}, desktop and mobile</li>
      <li>axe-core {{ $d['axe'] }} and further browser checks</li>
      <li>{{ $d['byHand'] }} {{ $d['byHand'] === 1 ? 'criterion' : 'criteria' }} checked by hand</li>
    </ul>
    <ul class="sum" aria-label="Totals">
      @foreach (\App\Support\A11y\Conformance::LEVELS as $k => $label)
        <li><span class="{{ $k }}">{{ $label }}</span>: {{ $d['counts'][$k] }}</li>
      @endforeach
    </ul>
    <p class="muted">Supports: no failures found. Partially Supports: failures on some page types. Does Not Support: failures across the site, or found by hand. Not Applicable: there's nothing on the site it applies to. Not Evaluated: needs a person to check, and nobody has yet.</p>
    <div class="wrap">
    <table>
      <caption>{{ $d['standard'] }} success criteria</caption>
      <thead><tr><th scope="col">Criterion</th><th scope="col">Conformance level</th><th scope="col">Remarks and explanations</th></tr></thead>
      <tbody>
      @foreach ($d['rows'] as $r)
        <tr>
          <th scope="row"><a href="{{ $r['understanding'] }}">{{ $r['id'] }} {{ $r['name'] }}</a> <span class="muted">(Level {{ $r['level'] }})</span></th>
          <td class="c {{ $r['conformance'] }}">{{ $r['label'] }}</td>
          <td>{{ $r['remarks'] }}</td>
        </tr>
      @endforeach
      </tbody>
    </table>
    </div>
  @endif
</main>
</body>
</html>

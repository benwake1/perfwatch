<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>@yield('title', 'PerfWatch')</title>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.6/dist/chart.umd.min.js"></script>
<style>
  :root {
    --bg: #f7f7f5; --panel: #fff; --ink: #1d1d1b; --muted: #6b6b66; --line: #e4e3df;
    --good: #0b8a4a; --ni: #b86e00; --poor: #c8312b; --accent: #2c5fdb;
    --good-bg: #e6f4ec; --ni-bg: #fbf0dc; --poor-bg: #fbe7e6;
    /* One colour per metric in multi-series charts (validated for colour-blind separation). */
    --s-lcp: #2a78d6; --s-inp: #eb6834; --s-cls: #1baf7a; --s-fcp: #eda100; --s-ttfb: #e87ba4;
  }
  @media (prefers-color-scheme: dark) {
    :root { --bg: #161615; --panel: #1f1f1e; --ink: #ecebe7; --muted: #9b9a94; --line: #33332f;
      --good: #4cc584; --ni: #f0a43a; --poor: #f06b62; --accent: #7aa2ff;
      --good-bg: #183324; --ni-bg: #3a2c12; --poor-bg: #3d1e1c;
      --s-lcp: #3987e5; --s-inp: #d95926; --s-cls: #199e70; --s-fcp: #c98500; --s-ttfb: #d55181; }
  }
  * { box-sizing: border-box; }
  body { margin: 0; font: 14px/1.45 system-ui, -apple-system, "Segoe UI", sans-serif; background: var(--bg); color: var(--ink); }
  a { color: var(--accent); text-decoration: none; } a:hover { text-decoration: underline; }
  header.top { display: flex; align-items: center; gap: 16px; padding: 14px 28px; border-bottom: 1px solid var(--line); background: var(--panel); }
  header.top .brand { font-weight: 700; letter-spacing: -.01em; }
  main.narrow { max-width: 1240px; margin: 0 auto; padding: 24px 28px 64px; }
  main.app > .notice { margin: 16px 28px 0; }
  h1 { font-size: 22px; margin: 0 0 4px; } h2 { font-size: 16px; margin: 0 0 4px; }
  .sub { color: var(--muted); margin: 0 0 14px; }
  section.panel { background: var(--panel); border: 1px solid var(--line); border-radius: 10px; padding: 18px 20px; margin-top: 18px; }
  .controls { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
  .seg { display: inline-flex; border: 1px solid var(--line); border-radius: 8px; overflow: hidden; }
  .seg a { padding: 5px 11px; color: var(--ink); border-right: 1px solid var(--line); }
  .seg a:last-child { border-right: 0; } .seg a.on { background: var(--ink); color: var(--panel); text-decoration: none; }
  .cards { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 12px; }
  .card { border: 1px solid var(--line); border-radius: 10px; padding: 14px; }
  .card .k { font-size: 12px; color: var(--muted); font-weight: 600; letter-spacing: .04em; }
  .card .v { font-size: 26px; font-weight: 700; margin: 2px 0; }
  .card .bar { display: flex; height: 6px; border-radius: 3px; overflow: hidden; background: var(--line); margin: 8px 0 6px; }
  .bar .g { background: var(--good); } .bar .n { background: var(--ni); } .bar .p { background: var(--poor); }
  .card .crux { font-size: 12px; color: var(--muted); }
  .good { color: var(--good); } .ni { color: var(--ni); } .poor { color: var(--poor); }
  .pill { display: inline-block; padding: 1px 7px; border-radius: 99px; font-size: 12px; font-weight: 600; white-space: nowrap; }
  .pill.good { background: var(--good-bg); } .pill.ni { background: var(--ni-bg); } .pill.poor { background: var(--poor-bg); }
  .pill.none { color: var(--muted); }
  table { width: 100%; border-collapse: collapse; font-size: 13px; }
  th { text-align: left; color: var(--muted); font-weight: 600; font-size: 12px; padding: 6px 8px; border-bottom: 1px solid var(--line); white-space: nowrap; }
  td { padding: 7px 8px; border-bottom: 1px solid var(--line); vertical-align: top; }
  td.num, th.num { text-align: right; white-space: nowrap; }
  code, .mono { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12px; overflow-wrap: anywhere; }
  .tag { font-size: 11px; padding: 1px 6px; border-radius: 4px; background: var(--line); color: var(--muted); margin-left: 4px; }
  .phases { display: flex; height: 8px; width: 120px; border-radius: 3px; overflow: hidden; background: var(--line); }
  .phases span:nth-child(1) { background: #8a8a84; } .phases span:nth-child(2) { background: var(--accent); } .phases span:nth-child(3) { background: #b3a3e0; }
  .grid2 { display: grid; grid-template-columns: 1fr 1fr; gap: 18px; align-items: start; }
  .empty { color: var(--muted); padding: 14px 0; }
  .notice { background: var(--good-bg); border-radius: 8px; padding: 10px 14px; margin: 14px 0 18px; }
  .error { background: var(--poor-bg); border-radius: 8px; padding: 10px 14px; margin-top: 14px; }
  button { font: inherit; padding: 6px 12px; border-radius: 8px; border: 1px solid var(--line); background: var(--panel); color: var(--ink); cursor: pointer; }
  button:hover { border-color: var(--accent); }
  .metricbtns button.on { background: var(--ink); color: var(--panel); }
  pre.snippet { background: var(--bg); padding: 10px 12px; border-radius: 8px; overflow-x: auto; }
  .form { display: grid; gap: 14px; max-width: 640px; }
  .form label { display: grid; gap: 5px; font-weight: 600; font-size: 13px; }
  .form.row { display: flex; gap: 10px; flex-wrap: wrap; align-items: flex-end; max-width: none; }
  .form.row label { flex: 1 1 180px; }
  input, textarea, select { font: inherit; font-weight: 400; padding: 7px 10px; border-radius: 8px; border: 1px solid var(--line); background: var(--panel); color: var(--ink); }
  textarea { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12px; }
  input:focus, textarea:focus, select:focus { outline: 2px solid var(--accent); outline-offset: -1px; }
  .hint { font-weight: 400; font-size: 12px; color: var(--muted); }
  .inline { display: flex; align-items: center; gap: 6px; font-weight: 400; }
  .copyrow { display: flex; gap: 8px; align-items: flex-start; }
  .copyrow pre { flex: 1; margin: 0; }
  button.primary { background: var(--accent); border-color: var(--accent); color: #fff; font-weight: 600; }
  button.danger { color: var(--poor); border-color: var(--poor); }
  button.link { border: 0; background: none; color: var(--poor); padding: 0; }
  .nav { margin-left: auto; display: flex; gap: 18px; align-items: center; }
  .nav form { margin: 0; }
  button.plain { border: 0; background: none; padding: 0; color: var(--accent); }
  button.plain:hover { text-decoration: underline; }
  .authcard { max-width: 420px; margin: 48px auto; background: var(--panel); border: 1px solid var(--line); border-radius: 12px; padding: 28px; }
  .authcard .form { max-width: none; }
  .authcard button.primary { width: 100%; padding: 9px; }
  .check { display: flex !important; gap: 8px; align-items: center; font-weight: 400 !important; }
  .sso { display: grid; gap: 8px; margin-bottom: 16px; }
  .ssobtn { display: block; text-align: center; padding: 9px; border: 1px solid var(--line); border-radius: 8px; color: var(--ink); font-weight: 600; }
  .ssobtn:hover { border-color: var(--accent); text-decoration: none; }
  .divider { display: flex; align-items: center; gap: 10px; color: var(--muted); font-size: 12px; margin: 4px 0 16px; }
  .divider::before, .divider::after { content: ''; flex: 1; border-top: 1px solid var(--line); }
  form.inline { margin: 0; }
  /* App shell: sidebar + main column */
  .shell { display: grid; grid-template-columns: 228px minmax(0, 1fr); min-height: calc(100vh - 53px); }
  .side { border-right: 1px solid var(--line); background: var(--panel); padding: 16px 12px 40px; }
  .side-inner { position: sticky; top: 16px; }
  .side select { width: 100%; font-weight: 600; margin-bottom: 14px; }
  .side h4 { font-size: 11px; text-transform: uppercase; letter-spacing: .06em; color: var(--muted); margin: 16px 8px 4px; font-weight: 600; }
  .side a { display: flex; justify-content: space-between; align-items: center; padding: 6px 8px; border-radius: 7px; color: var(--ink); }
  .side a:hover { background: var(--bg); text-decoration: none; }
  .side a.on { background: var(--bg); font-weight: 600; box-shadow: inset 3px 0 0 var(--accent); }
  .side a .dot { width: 8px; height: 8px; border-radius: 50%; }
  .dot.good { background: var(--good); } .dot.ni { background: var(--ni); } .dot.poor { background: var(--poor); } .dot.none { background: var(--line); }
  .maincol { padding: 22px 28px 64px; min-width: 0; }
  .pagehead { display: flex; justify-content: space-between; align-items: flex-end; gap: 16px; flex-wrap: wrap; margin-bottom: 14px; }
  .pagehead p { margin: 2px 0 0; color: var(--muted); max-width: 720px; }
  .filterbar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; background: var(--panel); border: 1px solid var(--line); border-radius: 10px; padding: 10px 12px; position: sticky; top: 0; z-index: 5; }
  .filterbar select { padding: 5px 8px; font-size: 13px; max-width: 170px; }
  .filterbar select.set { border-color: var(--accent); background: color-mix(in srgb, var(--accent) 8%, var(--panel)); }
  .chips { display: flex; gap: 6px; flex-wrap: wrap; margin-top: 10px; }
  .chip { display: inline-flex; gap: 6px; align-items: center; padding: 3px 4px 3px 10px; border-radius: 99px; background: color-mix(in srgb, var(--accent) 12%, var(--panel)); font-size: 12px; }
  .chip a { color: var(--ink); padding: 0 6px; border-radius: 99px; } .chip a:hover { background: var(--line); text-decoration: none; }
  .assessment { display: flex; gap: 12px; align-items: center; padding: 12px 16px; border-radius: 10px; margin-top: 16px; font-weight: 600; }
  .assessment.good { background: var(--good-bg); } .assessment.poor { background: var(--poor-bg); } .assessment.none { background: var(--panel); border: 1px solid var(--line); }
  .assessment span { font-weight: 400; color: var(--muted); }
  a.card.metric { display: block; color: var(--ink); background: var(--panel); transition: border-color .15s; }
  a.card.metric:hover { border-color: var(--accent); text-decoration: none; }
  .card .k span { font-weight: 400; letter-spacing: 0; }
  .card .delta { font-size: 12px; font-weight: 600; }
  .card .legend { font-size: 11.5px; color: var(--muted); }
  .insights { list-style: none; margin: 0; padding: 0; }
  .insights li { display: flex; gap: 12px; padding: 10px 0; border-bottom: 1px solid var(--line); }
  .insights li:last-child { border-bottom: 0; }
  .insights .mark { width: 4px; border-radius: 2px; flex: none; }
  .mark.good { background: var(--good); } .mark.ni { background: var(--ni); } .mark.poor { background: var(--poor); }
  .insights strong { display: block; }
  .tabs { display: inline-flex; gap: 4px; }
  .tabs button { padding: 4px 10px; font-size: 13px; }
  .tabs button.on { background: var(--ink); color: var(--panel); border-color: var(--ink); }
  .chartbox { position: relative; height: 280px; margin-top: 12px; }
  .chartbox.short { height: 200px; }
  .minibar { display: flex; height: 6px; width: 90px; border-radius: 3px; overflow: hidden; background: var(--line); display: inline-flex; vertical-align: middle; }
  tr.click { cursor: pointer; } tr.click:hover td { background: var(--bg); }
  .splits { display: grid; grid-template-columns: repeat(auto-fill, minmax(400px, 1fr)); gap: 18px; }
  .splits section.panel { margin-top: 0; }
  .partbar { display: flex; height: 30px; border-radius: 8px; overflow: hidden; margin: 10px 0 6px; }
  .partbar div { display: flex; align-items: center; justify-content: center; color: #fff; font-size: 12px; font-weight: 600; white-space: nowrap; overflow: hidden; min-width: 2px; }
  .partlegend { display: flex; gap: 16px; flex-wrap: wrap; font-size: 12px; color: var(--muted); }
  .partlegend i { display: inline-block; width: 10px; height: 10px; border-radius: 2px; margin-right: 5px; vertical-align: -1px; }
  .c1 { background: #6f6f69; } .c2 { background: var(--accent); } .c3 { background: #8b74d6; } .c4 { background: #d08a2c; }
  .stat { display: flex; gap: 28px; flex-wrap: wrap; align-items: flex-end; }
  .stat .big { font-size: 34px; font-weight: 700; line-height: 1.1; }
  .tabbar { display: flex; gap: 2px; border-bottom: 1px solid var(--line); margin: 6px 0 14px; flex-wrap: wrap; }
  .tabbar button { border: 0; border-bottom: 2px solid transparent; border-radius: 0; background: none; padding: 8px 12px; color: var(--muted); }
  .tabbar button.on { color: var(--ink); border-bottom-color: var(--accent); font-weight: 600; }
  .status { display: flex; gap: 12px; align-items: center; padding: 14px 16px; border-radius: 10px; }
  .status.ok { background: var(--good-bg); } .status.wait { background: var(--ni-bg); }
  .pulse { width: 10px; height: 10px; border-radius: 50%; background: var(--good); box-shadow: 0 0 0 0 var(--good); animation: pulse 1.6s infinite; }
  .status.wait .pulse { background: var(--ni); box-shadow: 0 0 0 0 var(--ni); }
  @keyframes pulse { 70% { box-shadow: 0 0 0 8px transparent; } 100% { box-shadow: 0 0 0 0 transparent; } }
  @media (max-width: 1100px) { .cards { grid-template-columns: repeat(3, 1fr); } }
  @media (max-width: 900px) { .cards { grid-template-columns: repeat(2, 1fr); } .grid2 { grid-template-columns: 1fr; } .shell { grid-template-columns: 1fr; } .side { position: static; max-height: none; } }
</style>
</head>
<body>
<header class="top">
  <a class="brand" href="{{ route('sites') }}">PerfWatch</a>
  <span class="sub" style="margin:0">Real-user, lab and CrUX performance in one place</span>
  @auth
  <nav class="nav">
    <a href="{{ route('sites') }}">Sites</a>
    @can('admin')
      <a href="{{ route('users') }}">Users</a>
      <a href="{{ route('settings') }}">Settings</a>
      <a href="{{ route('site.create') }}">+ Add site</a>
    @endcan
    <a href="{{ route('account') }}">{{ auth()->user()->name }}</a>
    <form method="post" action="{{ route('logout') }}">@csrf<button type="submit" class="plain">Sign out</button></form>
  </nav>
  @endauth
</header>
<main class="@yield('main_class', 'narrow')">
  @if (session('status')) <div class="notice">{{ session('status') }}</div> @endif
  @yield('content')
</main>
<script>
// Shared chart helpers.
window.pw = (() => {
  const css = (v) => getComputedStyle(document.documentElement).getPropertyValue(v).trim();
  const fmt = (m, v) => v == null ? '–' : m === 'cls' ? Number(v).toFixed(2) : (m === 'inp' || v < 1000) ? Math.round(v) + ' ms' : (v / 1000).toFixed(2) + ' s';
  const deployPlugin = (labels, deploys) => ({
    id: 'deploys',
    afterDatasetsDraw(chart) {
      const { ctx, chartArea: a, scales: { x } } = chart;
      ctx.save(); ctx.font = '600 11px system-ui';
      for (const d of deploys) {
        const i = labels.findIndex((l) => l >= d.t); if (i < 0) continue;
        const px = x.getPixelForValue(i);
        ctx.strokeStyle = css('--ink'); ctx.lineWidth = 1.5; ctx.setLineDash([5, 4]);
        ctx.beginPath(); ctx.moveTo(px, a.top + 18); ctx.lineTo(px, a.bottom); ctx.stroke();
        const label = d.release.slice(0, 16), w = ctx.measureText(label).width + 10;
        ctx.setLineDash([]); ctx.fillStyle = css('--ink');
        ctx.beginPath(); ctx.roundRect ? ctx.roundRect(px - w / 2, a.top, w, 17, 4) : ctx.rect(px - w / 2, a.top, w, 17); ctx.fill();
        ctx.fillStyle = css('--panel'); ctx.textAlign = 'center'; ctx.fillText(label, px, a.top + 12); ctx.textAlign = 'start';
      }
      ctx.restore();
    },
  });

  /** Stacked % good / needs improvement / poor per day, with the p75 line on the right axis. */
  function trend(canvas, rows, metric, thresholds, deploys) {
    const labels = rows.map((r) => String(r.t).slice(0, 16));
    const share = (r, k) => (r[metric + '_n'] ? 100 * r[metric + '_' + k] / r[metric + '_n'] : null);
    const good = rows.map((r) => share(r, 'good')), poor = rows.map((r) => share(r, 'poor'));
    const ni = rows.map((r, i) => (good[i] == null ? null : Math.max(0, 100 - good[i] - poor[i])));
    const short = labels.map((l) => (l.length > 10 ? l.slice(11) : l.slice(5)));
    return new Chart(canvas, {
      data: { labels: short, datasets: [
        { type: 'line', label: 'p75', data: rows.map((r) => r[metric] ?? null), yAxisID: 'y2', borderColor: css('--ink'), backgroundColor: css('--ink'),
          pointRadius: 3, pointBorderWidth: 1.5, pointBorderColor: css('--panel'), tension: .3, spanGaps: true, order: 0 },
        // Capped width so a range with one busy slot doesn't turn into a single wall of colour.
        { type: 'bar', label: 'Good', data: good, backgroundColor: css('--good'), stack: 's', order: 1, maxBarThickness: 28 },
        { type: 'bar', label: 'Needs improvement', data: ni, backgroundColor: css('--ni'), stack: 's', order: 1, maxBarThickness: 28 },
        { type: 'bar', label: 'Poor', data: poor, backgroundColor: css('--poor'), stack: 's', order: 1, maxBarThickness: 28 },
      ] },
      options: { maintainAspectRatio: false, animation: false, interaction: { mode: 'index', intersect: false },
        plugins: { legend: { position: 'bottom', labels: { color: css('--muted'), boxWidth: 10 } },
          tooltip: { callbacks: { label: (c) => c.dataset.label + ': ' + (c.dataset.yAxisID === 'y2' ? fmt(metric, c.raw) : Math.round(c.raw) + '%') } } },
        scales: {
          x: { stacked: true, grid: { display: false }, ticks: { color: css('--muted'), maxRotation: 0, autoSkipPadding: 12 } },
          y: { stacked: true, max: 100, ticks: { color: css('--muted'), callback: (v) => v + '%' }, grid: { color: css('--line') } },
          y2: { position: 'right', beginAtZero: true, grid: { display: false }, ticks: { color: css('--muted'), callback: (v) => fmt(metric, v) } },
        } },
      plugins: [deployPlugin(labels, deploys || [])],
    });
  }

  /**
   * One line per metric: the share of page views rated good, per day (or hour).
   * Every metric shares the 0-100% scale, so they can sit on one chart. The
   * dashed 75% line is Google's bar: a metric passes when 75% of views are good.
   */
  function goodShare(canvas, rows, metrics, labelsByMetric, deploys) {
    const labels = rows.map((r) => String(r.t).slice(0, 16));
    const short = labels.map((l) => (l.length > 10 ? l.slice(11) : l.slice(5)));
    const core = ['lcp', 'inp', 'cls'];
    const datasets = metrics.map((m) => ({
      type: 'line', label: labelsByMetric[m], metric: m,
      data: rows.map((r) => (r[m + '_n'] ? 100 * r[m + '_good'] / r[m + '_n'] : null)),
      p75: rows.map((r) => r[m]), n: rows.map((r) => r[m + '_n'] || 0),
      borderColor: css('--s-' + m), backgroundColor: css('--s-' + m),
      // Core Web Vitals solid, supporting metrics dashed, so identity never rests on colour alone.
      borderWidth: 2, borderDash: core.includes(m) ? [] : [6, 4],
      // Dots on short ranges; on long ones only where a point has no neighbours, so it can't vanish.
      pointRadius: (c) => {
        if (rows.length <= 40) return 2.5;
        const d = c.dataset.data, i = c.dataIndex;
        return d[i] != null && d[i - 1] == null && d[i + 1] == null ? 2.5 : 0;
      },
      pointHoverRadius: 5, pointHoverBorderWidth: 2, pointHoverBorderColor: css('--panel'),
      tension: .3, spanGaps: true,
    }));

    // "75% good" guide and a name at the end of each line.
    const guides = {
      id: 'guides',
      beforeDatasetsDraw(chart) {
        const { ctx, chartArea: a, scales: { y } } = chart;
        const py = y.getPixelForValue(75);
        ctx.save(); ctx.strokeStyle = css('--muted'); ctx.lineWidth = 1; ctx.setLineDash([2, 3]);
        ctx.beginPath(); ctx.moveTo(a.left, py); ctx.lineTo(a.right, py); ctx.stroke();
        ctx.restore();
      },
      afterDraw(chart) {
        // Drawn last, on a panel-coloured chip, so the lines never cover it.
        const { ctx, chartArea: a, scales: { y } } = chart;
        const py = y.getPixelForValue(75), text = '75% = passes';
        ctx.save(); ctx.font = '11px system-ui'; ctx.textBaseline = 'middle';
        const w = ctx.measureText(text).width + 8, x = a.right - w - 2;
        ctx.fillStyle = css('--panel'); ctx.fillRect(x, py - 8, w, 16);
        ctx.fillStyle = css('--muted'); ctx.fillText(text, x + 4, py);
        ctx.restore();
      },
      afterDatasetsDraw(chart) {
        const { ctx, chartArea: a } = chart;
        const placed = [];
        ctx.save(); ctx.font = '600 11px system-ui'; ctx.textBaseline = 'middle';
        chart.data.datasets.forEach((ds, i) => {
          const meta = chart.getDatasetMeta(i);
          if (meta.hidden) return;
          let j = ds.data.length - 1; while (j >= 0 && ds.data[j] == null) j--;
          if (j < 0) return;
          let py = meta.data[j].y;
          // Nudge labels apart when lines end close together.
          for (const p of placed.sort((u, v) => u - v)) if (Math.abs(py - p) < 13) py = p + 13;
          placed.push(py);
          ctx.fillStyle = ds.borderColor; ctx.fillRect(a.right + 8, py - 4, 8, 8);
          ctx.fillStyle = css('--ink'); ctx.fillText(ds.label, a.right + 20, py);
        });
        ctx.restore();
      },
    };

    return new Chart(canvas, {
      data: { labels: short, datasets },
      options: { maintainAspectRatio: false, animation: false, layout: { padding: { right: 56 } },
        interaction: { mode: 'index', intersect: false },
        plugins: {
          legend: { position: 'bottom', labels: { color: css('--muted'), boxWidth: 18, boxHeight: 2, usePointStyle: false } },
          tooltip: {
            itemSort: (u, v) => (v.raw ?? -1) - (u.raw ?? -1),
            callbacks: {
              title: (items) => labels[items[0].dataIndex],
              label: (c) => c.raw == null ? `${c.dataset.label}: no data`
                : `${c.dataset.label}: ${Math.round(c.raw)}% good · p75 ${fmt(c.dataset.metric, c.dataset.p75[c.dataIndex])} · ${c.dataset.n[c.dataIndex].toLocaleString()} views`,
            },
          },
        },
        scales: {
          x: { grid: { display: false }, ticks: { color: css('--muted'), maxRotation: 0, autoSkipPadding: 12 } },
          y: { min: 0, max: 100, ticks: { color: css('--muted'), stepSize: 25, callback: (v) => v + '%' }, grid: { color: css('--line') } },
        } },
      plugins: [guides, deployPlugin(labels, deploys || [])],
    });
  }

  /** Distribution of page views, each bar coloured by its rating. */
  function histogram(canvas, rows, metric, thresholds) {
    const [good, poor] = thresholds[metric];
    const colour = (v) => (v < good ? css('--good') : v < poor ? css('--ni') : css('--poor'));
    const capped = rows.length && rows[rows.length - 1];
    return new Chart(canvas, {
      type: 'bar',
      data: { labels: rows.map((r, i) => fmt(metric, r.bucket) + (i === rows.length - 1 && capped ? '+' : '')),
        datasets: [{ data: rows.map((r) => r.n), backgroundColor: rows.map((r) => colour(r.bucket)), barPercentage: 1, categoryPercentage: .92 }] },
      options: { maintainAspectRatio: false, animation: false, plugins: { legend: { display: false },
          tooltip: { callbacks: { label: (c) => c.raw.toLocaleString() + ' page views' } } },
        scales: { x: { grid: { display: false }, ticks: { color: css('--muted'), maxRotation: 0, autoSkipPadding: 8 } },
          y: { grid: { color: css('--line') }, ticks: { color: css('--muted') } } } },
    });
  }

  function copy(btn, id) {
    const text = document.getElementById(id).innerText.trim();
    navigator.clipboard.writeText(text).then(() => { btn.textContent = 'Copied'; setTimeout(() => (btn.textContent = 'Copy'), 1800); });
  }

  return { trend, goodShare, histogram, copy, fmt };
})();
document.addEventListener('click', (e) => {
  const row = e.target.closest('tr[data-href]');
  if (row && !e.target.closest('a,button')) location.href = row.dataset.href;
});
</script>
@stack('scripts')
</body>
</html>

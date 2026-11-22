@php
    $fmtPct = fn ($p) => $p === null ? '–' : \App\Support\Uptime::pct((float) $p);
    $fmtDur = fn ($sec) => \App\Support\Fmt::duration((int) $sec);
    $when = fn ($iso) => \Illuminate\Support\Carbon::parse($iso)->utc()->format('j M Y, H:i').' UTC';
    $color = function ($b) {
        if (! $b['checks']) return 'none';
        if (! $b['failed']) return 'up';
        return $b['uptime'] >= 99 ? 'warn' : 'down';
    };
    $tip = function ($b, $daily) use ($s) {
        $t = \Illuminate\Support\Carbon::parse($b['t'])->utc();
        $head = $daily ? $t->format('j M Y') : $t->format('j M H:i').'–'.$t->copy()->addSeconds(\App\Support\StatusPage::DETAIL_BUCKET)->format('H:i').' UTC';
        if (! $b['checks']) return "$head: no checks";
        $line = "$head: ".\App\Support\Uptime::pct((float) $b['uptime']).' up';
        if ($b['failed']) $line .= ", {$b['failed']} of {$b['checks']} checks failed";
        if ($s['show_response_times'] && $b['avg_ms'] !== null) $line .= ", avg {$b['avg_ms']} ms";
        return $line;
    };
@endphp
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $s['title'] }} status</title>
@unless ($s['indexable'])<meta name="robots" content="noindex, nofollow">@endunless
<meta name="color-scheme" content="light dark">
<style>
:root { --bg:#f7f8fa; --card:#fff; --ink:#15181e; --muted:#667085; --line:#e4e7ec; --up:#16a34a; --warn:#d97706; --down:#dc2626; --none:#e4e7ec; }
@media (prefers-color-scheme: dark) { :root { --bg:#0f1115; --card:#171a21; --ink:#eceef2; --muted:#98a2b3; --line:#272c36; --up:#22c55e; --warn:#f59e0b; --down:#ef4444; --none:#272c36; } }
* { box-sizing: border-box; }
body { margin:0; background:var(--bg); color:var(--ink); font:15px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif; }
main { max-width:760px; margin:0 auto; padding:32px 16px 48px; }
h1 { font-size:22px; margin:0 0 16px; }
h2 { font-size:15px; margin:0 0 12px; }
.card { background:var(--card); border:1px solid var(--line); border-radius:10px; padding:16px 18px; margin-bottom:16px; }
.state { display:flex; align-items:center; gap:12px; }
.dot { width:14px; height:14px; border-radius:50%; flex:none; }
.state b { font-size:18px; }
.muted { color:var(--muted); font-size:13px; }
.up { background:var(--up); } .warn { background:var(--warn); } .down { background:var(--down); } .none, .unknown { background:var(--none); }
.strip { display:flex; gap:1px; height:34px; border-radius:4px; overflow:hidden; }
.strip i { flex:1; min-width:1px; display:block; }
.legend { display:flex; justify-content:space-between; margin-top:6px; }
.stats { display:grid; grid-template-columns:repeat(4,1fr); gap:12px; }
.stats b { display:block; font-size:20px; font-variant-numeric:tabular-nums; }
table { width:100%; border-collapse:collapse; font-size:14px; font-variant-numeric:tabular-nums; }
th { text-align:left; color:var(--muted); font-weight:500; font-size:12px; }
th,td { padding:6px 8px 6px 0; border-bottom:1px solid var(--line); }
tr:last-child td { border-bottom:0; }
td.r, th.r { text-align:right; padding-right:0; }
@media (max-width:520px) { .stats { grid-template-columns:repeat(2,1fr); } }
</style>
</head>
<body>
<main>
  <h1>{{ $s['title'] }}</h1>

  <section class="card state">
    <span class="dot {{ $s['state'] === 'up' ? 'up' : ($s['state'] === 'degraded' ? 'warn' : ($s['state'] === 'down' ? 'down' : 'unknown')) }}"></span>
    <div>
      <b>{{ $s['label'] }}</b>
      <div class="muted">@if ($s['checked_at'])Last checked {{ $when($s['checked_at']) }}@else Waiting for the first check @endif
        @if ($s['median_ms'] !== null) · median response {{ $s['median_ms'] }} ms (24 h)@endif</div>
    </div>
  </section>

  <section class="card">
    <div class="stats">
      @foreach (['24h' => '24 hours', '7d' => '7 days', '30d' => '30 days', '90d' => '90 days'] as $k => $label)
        <div><b>{{ $fmtPct($s['uptime'][$k]) }}</b><span class="muted">{{ $label }}</span></div>
      @endforeach
    </div>
  </section>

  <section class="card">
    <h2>Last 90 days</h2>
    <div class="strip" role="img" aria-label="Daily uptime for the last 90 days">
      @foreach ($s['days'] as $b)<i class="{{ $color($b) }}" title="{{ $tip($b, true) }}"></i>@endforeach
    </div>
    <div class="legend muted"><span>90 days ago</span><span>Today</span></div>
    <h2 style="margin-top:18px">Last 24 hours</h2>
    <div class="strip" role="img" aria-label="Uptime for the last 24 hours in 15 minute blocks">
      @foreach ($s['hours'] as $b)<i class="{{ $color($b) }}" title="{{ $tip($b, false) }}"></i>@endforeach
    </div>
    <div class="legend muted"><span>24 hours ago</span><span>Now</span></div>
  </section>

  <section class="card">
    <h2>Recent incidents</h2>
    @if (! $s['incidents'])
      <p class="muted" style="margin:0">No incidents in the last 90 days.</p>
    @else
      <table>
        <thead><tr><th>Started</th><th>Ended</th><th class="r">Duration</th></tr></thead>
        <tbody>
        @foreach ($s['incidents'] as $i)
          <tr><td>{{ $when($i['start']) }}</td><td>{{ $i['end'] ? $when($i['end']) : 'Ongoing' }}</td><td class="r">{{ $fmtDur($i['seconds']) }}</td></tr>
        @endforeach
        </tbody>
      </table>
    @endif
  </section>
  <p class="muted">Times are UTC. Updated {{ $when($s['generated_at']) }}.</p>
</main>
</body>
</html>

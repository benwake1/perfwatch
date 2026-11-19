import { useMemo, useState } from "react";
import { router } from "@inertiajs/react";
import { ReferenceLine, Tooltip as RechartsTooltip } from "recharts";
import { Download, Table2 } from "lucide-react";
import { EvilAreaChart } from "@/components/evilcharts/charts/recharts-area-chart";
import { ChartLegend, ChartLegendContent } from "@/components/evilcharts/ui/recharts-legend";

const { Area, XAxis, YAxis, Grid } = EvilAreaChart;
import type { ChartConfig } from "@/components/evilcharts/ui/recharts-chart";
import { Button } from "@/components/ui/button";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { ALL, CORE, LABELS, num, maybe, shortLabel, value } from "@/lib/fmt";
import { filterQuery } from "@/lib/filters";
import type { FilterProps, Marker, Metric, Row } from "@/lib/types";

const goodPct = (r: Row, m: string) => (num(r[`${m}_n`]) ? (100 * num(r[`${m}_good`])) / num(r[`${m}_n`]) : null);

type Point = Record<string, number | string | null>;

/**
 * Share of page views rated good per metric over time. All five share the 0-100% scale,
 * so they sit on one axis; the dashed 75% line is Google's bar. Core Web Vitals are filled
 * and solid, supporting metrics dashed lines, so identity never rests on colour alone.
 */
export function GoodShareChart({
  rows,
  previous,
  showPrevious,
  markers,
  filters,
  path,
}: {
  rows: Row[];
  previous: Row[];
  showPrevious: boolean;
  markers: Marker[];
  filters: FilterProps;
  path: string;
}) {
  const [table, setTable] = useState(false);

  const data = useMemo<Point[]>(
    () =>
      rows.map((r, i) => {
        const p: Point = { t: String(r.t).slice(0, 16) };
        for (const m of ALL) {
          p[m] = goodPct(r, m);
          p[`${m}_p75`] = maybe(r[m]);
          p[`${m}_n`] = num(r[`${m}_n`]);
          const pr = previous[i];
          p[`prev_${m}`] = showPrevious && pr ? goodPct(pr, m) : null;
          p[`prev_${m}_p75`] = pr ? maybe(pr[m]) : null;
          p.pt = pr ? String(pr.pt ?? "") : "";
        }
        return p;
      }),
    [rows, previous, showPrevious],
  );

  const config = useMemo(() => {
    const c: ChartConfig = {};
    for (const m of ALL) {
      c[m] = { label: LABELS[m], colors: { light: [`var(--s-${m})`] } };
      if (showPrevious) c[`prev_${m}`] = { label: `${LABELS[m]} before`, colors: { light: [`color-mix(in oklab, var(--s-${m}) 55%, transparent)`] } };
    }
    return c;
  }, [showPrevious]);

  const drillable = filters.bucketMinutes > 5;
  const drill = (index: unknown) => {
    if (!drillable || typeof index !== "number" && typeof index !== "string") return;
    const t = String(data[Number(index)]?.t ?? "");
    if (!t) return;
    const from = new Date(`${t.length > 10 ? t.replace(" ", "T") : `${t}T00:00`}:00Z`);
    const to = new Date(from.getTime() + filters.bucketMinutes * 60000);
    const iso = (d: Date) => d.toISOString().slice(0, 16);
    router.get(path, filterQuery(filters, { from: iso(from), to: iso(to) }), { preserveScroll: true });
  };

  const csv = () => {
    const head = ["time", ...ALL.flatMap((m) => [`${LABELS[m]} % good`, `${LABELS[m]} p75`, `${LABELS[m]} views`])];
    const lines = data.map((p) => [p.t, ...ALL.flatMap((m) => [p[m] == null ? "" : Number(p[m]).toFixed(1), p[`${m}_p75`] ?? "", p[`${m}_n`]])]);
    const blob = new Blob([[head, ...lines].map((l) => l.join(",")).join("\n")], { type: "text/csv" });
    const a = Object.assign(document.createElement("a"), { href: URL.createObjectURL(blob), download: "good-experiences.csv" });
    a.click();
    URL.revokeObjectURL(a.href);
  };

  if (!rows.length) return <p className="py-16 text-center text-sm text-muted-foreground">No page views in this period yet.</p>;

  return (
    <div className="flex flex-col gap-2">
      <div className="flex items-center gap-1">
        {drillable && <span className="mr-auto text-xs text-muted-foreground">Click a point to zoom into that time.</span>}
        <Button variant="ghost" size="sm" className="ml-auto h-7 text-xs" onClick={() => setTable(!table)} aria-pressed={table}>
          <Table2 /> {table ? "Chart" : "Table"}
        </Button>
        <Button variant="ghost" size="sm" className="h-7 text-xs" onClick={csv}>
          <Download /> CSV
        </Button>
      </div>

      {table ? (
        <div className="max-h-80 overflow-auto rounded-md border">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Time</TableHead>
                {ALL.map((m) => (
                  <TableHead key={m} className="text-right">
                    {LABELS[m]} % good
                  </TableHead>
                ))}
              </TableRow>
            </TableHeader>
            <TableBody>
              {data.map((p) => (
                <TableRow key={String(p.t)}>
                  <TableCell className="tabular-nums">{p.t}</TableCell>
                  {ALL.map((m) => (
                    <TableCell key={m} className="text-right tabular-nums">
                      {p[m] == null ? "–" : `${Math.round(Number(p[m]))}%`}{" "}
                      <span className="text-xs text-muted-foreground">{value(m, p[`${m}_p75`])}</span>
                    </TableCell>
                  ))}
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </div>
      ) : (
        <EvilAreaChart
          config={config}
          data={data}
          curveType="monotone"
          animationType="left-to-right"
          className="aspect-auto h-80 flex-none"
          chartProps={{
            margin: { top: 18, right: 12, left: 4, bottom: 0 },
            onClick: (s) => drill(s?.activeTooltipIndex),
            style: drillable ? { cursor: "zoom-in" } : undefined,
          }}
        >
          <Grid />
          <XAxis dataKey="t" tickFormatter={shortLabel} minTickGap={24} />
          <YAxis domain={[0, 100]} ticks={[0, 25, 50, 75, 100]} tickFormatter={(v: number) => `${v}%`} width={40} />
          <ReferenceLine
            y={75}
            stroke="var(--muted-foreground)"
            strokeDasharray="2 3"
            label={{ value: "75% = passes", position: "insideTopRight", fill: "var(--muted-foreground)", fontSize: 11 }}
          />
          {markers.map((d, i) => (
            <ReferenceLine
              key={i}
              x={d.t}
              stroke={d.kind === "note" ? "var(--muted-foreground)" : "var(--foreground)"}
              strokeOpacity={0.55}
              strokeDasharray={d.kind === "note" ? "4 3" : undefined}
              label={{ value: d.kind === "note" ? `✎ ${d.release}` : d.release, position: "insideTopLeft", fill: "var(--muted-foreground)", fontSize: 10 }}
            />
          ))}
          {showPrevious &&
            ALL.map((m) => (
              <Area key={`prev_${m}`} dataKey={`prev_${m}`} variant="solid" strokeVariant="dashed" strokeWidth={1.25} connectNulls areaProps={{ fill: "transparent", activeDot: false, legendType: "none" } as never} />
            ))}
          {ALL.map((m) => (
            <Area
              key={m}
              dataKey={m}
              variant="gradient"
              strokeVariant={CORE.includes(m) ? "solid" : "dashed"}
              strokeWidth={2}
              connectNulls
              isClickable={false}
              areaProps={CORE.includes(m) ? undefined : ({ fill: "transparent" } as never)}
            />
          ))}
          <RechartsTooltip cursor={{ strokeDasharray: "3 3", stroke: "var(--border)" }} content={<ShareTooltip />} />
          {/* Legend in series order (LCP, INP, CLS, FCP, TTFB), not alphabetical. */}
          <ChartLegend align="left" verticalAlign="bottom" itemSorter={null} content={<ChartLegendContent />} />
        </EvilAreaChart>
      )}
    </div>
  );
}

type TooltipPayload = { payload?: Point };

function ShareTooltip({ active, payload }: { active?: boolean; payload?: TooltipPayload[] }) {
  const p = payload?.[0]?.payload;
  if (!active || !p) return null;
  const order = [...ALL].sort((a, b) => (Number(p[b] ?? -1) as number) - (Number(p[a] ?? -1) as number));
  return (
    <div className="min-w-56 rounded-lg border bg-popover/95 px-3 py-2 text-xs text-popover-foreground shadow-lg backdrop-blur">
      <div className="mb-1.5 font-medium">{p.t}</div>
      <div className="grid gap-1">
        {order.map((m: Metric) => (
          <div key={m} className="flex items-center gap-2">
            <span className="h-0.5 w-3 rounded-full" style={{ background: `var(--s-${m})` }} />
            <span className="w-9 font-medium">{LABELS[m]}</span>
            <span className="tabular-nums">{p[m] == null ? "no data" : `${Math.round(Number(p[m]))}% good`}</span>
            <span className="ml-auto pl-3 text-muted-foreground tabular-nums">
              p75 {value(m, p[`${m}_p75`])} · {Number(p[`${m}_n`]).toLocaleString("en-GB")}
            </span>
          </div>
        ))}
        {p.pt && p[`prev_lcp`] != null && <div className="mt-1 border-t pt-1 text-muted-foreground">Faint dashed lines: same slot in the period before ({String(p.pt)})</div>}
      </div>
    </div>
  );
}

import { useState } from "react";
import { router, usePage } from "@inertiajs/react";
import { ArrowDownRight, ArrowUpRight, CircleCheck, CircleHelp, CircleX, Minus } from "lucide-react";
import { AppShell } from "@/layouts/AppShell";
import { AppLink, visit } from "@/components/app-link";
import { GoodShareChart } from "@/components/good-share-chart";
import { LowSample, RatingBar, RatingPill, SHAPE, TEXT } from "@/components/rating";
import { Button } from "@/components/ui/button";
import { Card, CardAction, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { Checkbox } from "@/components/ui/checkbox";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { Tabs, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { ALL, CORE, LABELS, NAMES, PLAIN, delta, int, isLow, num, rating, split, value, views } from "@/lib/fmt";
import { metricPath, withFilters } from "@/lib/filters";
import type { Metric, Notice, Rating, Row, SharedProps, ShellProps } from "@/lib/types";
import { cn } from "@/lib/utils";

type Target = { type: string; metric: Metric; value: number; p75: number | null; n: number; met: boolean | null; over: number | null };
type Insight = { level: "good" | "ni" | "poor"; title: string; detail: string; metric: Metric | null; filter: Record<string, string>; page: string | null };

type Props = ShellProps & {
  summary: Row;
  previous: Row;
  targets: Target[];
  trend: Row[];
  previousTrend: Row[];
  heatmap: Row[];
  pageTypes: Row[];
  insights: Insight[];
  notices: Notice[];
};

const PREV_KEY = "pw.showprev";

export default function Overview(props: Props) {
  const { summary, previous, targets, trend, previousTrend, heatmap, pageTypes, insights, notices, routes, filters, thresholds } = props;
  const { auth } = usePage<SharedProps>().props;
  const path = routes.overview;
  const metricHref = (m: string, changes: Record<string, string | null> = {}) => withFilters(metricPath(routes, m), filters, changes);
  const r = (m: string, v: unknown) => rating(thresholds, m, v);

  const ratings = CORE.map((m) => (num(summary[`${m}_n`]) ? r(m, summary[m]) : "none"));
  const assessment = ratings.includes("none") ? "none" : ratings.every((x) => x === "good") ? "good" : "poor";
  const failing = CORE.filter((_, i) => ratings[i] !== "good").map((m) => LABELS[m]);
  // The verdict rests on its thinnest metric: INP needs an interaction, so it often has fewest views.
  const fewest = Math.min(...CORE.map((m) => num(summary[`${m}_n`])));
  const lowVerdict = assessment !== "none" && isLow(fewest);
  const v = views(summary);

  const [showPrev, setShowPrev] = useState(() => {
    try {
      return localStorage.getItem(PREV_KEY) === "1";
    } catch {
      return false;
    }
  });
  const togglePrev = (on: boolean) => {
    setShowPrev(on);
    try {
      localStorage.setItem(PREV_KEY, on ? "1" : "0");
    } catch {
      /* not remembered */
    }
  };

  return (
    <AppShell
      shell={props}
      title="Overview"
      intro={
        <>
          <span title={v.title}>{v.text}</span> page views across {int(num(summary.pages))} pages from real visitors, {filters.label.toLowerCase()}. Values are the 75th
          percentile, the same measure Google uses.
        </>
      }
    >
      {/* Core Web Vitals assessment */}
      <Card className="gap-4 py-4">
        <CardContent className="flex flex-wrap items-center gap-x-6 gap-y-3 px-4">
          <div className="flex items-center gap-3">
            {assessment === "good" ? (
              <CircleCheck className={cn("size-8", "text-good")} aria-hidden />
            ) : assessment === "poor" ? (
              <CircleX className={cn("size-8", "text-poor")} aria-hidden />
            ) : (
              <CircleHelp className="size-8 text-muted-foreground" aria-hidden />
            )}
            <div>
              <div className="flex flex-wrap items-center gap-2 font-semibold">
                Core Web Vitals assessment: {assessment === "good" ? "Passed" : assessment === "poor" ? "Failed" : "not enough data yet"}
                {lowVerdict && <LowSample n={fewest} />}
              </div>
              <div className="text-sm text-muted-foreground">
                {assessment === "good" && "LCP, INP and CLS are all good at the 75th percentile."}
                {assessment === "poor" && `${listJoin(failing)} ${failing.length === 1 ? "needs" : "need"} work.`}
                {lowVerdict && " Too few page views to rely on yet, so this could easily change."}
                {assessment === "none" && (
                  <>
                    Install the snippet and visit a few pages. <a className="underline" href={routes.install}>Install</a>
                  </>
                )}
              </div>
            </div>
          </div>
          {assessment !== "none" && (
            <div className="flex flex-1 flex-wrap gap-2 lg:justify-end">
              {CORE.map((m, i) => {
                const s = split(summary, m);
                const ok = ratings[i] === "good";
                return (
                  <AppLink
                    key={m}
                    href={metricHref(m)}
                    className="flex items-center gap-2.5 rounded-lg border bg-muted/30 px-3 py-2 transition-colors hover:bg-muted/60"
                  >
                    {ok ? (
                      <CircleCheck className={cn("size-4", "text-good")} aria-hidden />
                    ) : (
                      <CircleX className={cn("size-4", ratings[i] === "ni" ? "text-ni" : "text-poor")} aria-hidden />
                    )}
                    <span className="text-sm font-semibold">{LABELS[m]}</span>
                    <RatingPill rating={ratings[i]}>
                      {value(m, summary[m])}
                    </RatingPill>
                    <span className="text-xs text-muted-foreground">
                      {Math.round(s.good)}% good{ok ? "" : ", needs 75%"}
                    </span>
                    <span className="sr-only">{ok ? "passes" : "fails"}</span>
                  </AppLink>
                );
              })}
            </div>
          )}
        </CardContent>
      </Card>

      {/* Metric cards */}
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5">
        {ALL.map((m) => (
          <MetricCard key={m} m={m} summary={summary} previous={previous} rating={r(m, summary[m])} href={metricHref(m)} />
        ))}
      </div>

      {targets.length > 0 && (
        <Card>
          <CardHeader>
            <CardTitle>Targets</CardTitle>
            <CardDescription>
              Your own goals for the 75th percentile, {filters.label.toLowerCase()}.
              {auth?.admin && (
                <>
                  {" "}
                  Change them in <a className="underline" href={`${routes.settings}#targets`}>settings</a>.
                </>
              )}
            </CardDescription>
          </CardHeader>
          <CardContent className="grid gap-2 sm:grid-cols-2 xl:grid-cols-3">
            {targets.map((t, i) => {
              const state: Rating = t.met === null ? "none" : t.met ? "good" : (t.over ?? 0) >= 0.25 ? "poor" : "ni";
              return (
                <AppLink
                  key={i}
                  href={metricHref(t.metric, t.type === "*" ? {} : { type: t.type })}
                  className="flex items-start gap-3 rounded-lg border px-3 py-2.5 transition-colors hover:bg-muted/50"
                >
                  <StateIcon state={state} />
                  <div className="text-sm">
                    <div>
                      <span className="font-medium">{t.type === "*" ? "Whole site" : t.type}</span> · {LABELS[t.metric]}
                    </div>
                    <div className="mt-0.5 flex flex-wrap items-center gap-1.5 text-xs text-muted-foreground">
                      {t.p75 === null ? (
                        "No data in this period"
                      ) : (
                        <>
                          p75 <RatingPill rating={r(t.metric, t.p75)}>{value(t.metric, t.p75)}</RatingPill>
                          {t.met ? "within" : `${Math.round((t.over ?? 0) * 100)}% over`}
                        </>
                      )}
                      <span>· target {value(t.metric, t.value)}</span>
                    </div>
                  </div>
                  <span className="sr-only">{t.met === null ? "no data" : t.met ? "met" : "missed"}</span>
                </AppLink>
              );
            })}
          </CardContent>
        </Card>
      )}

      <div className="grid gap-4 xl:grid-cols-[minmax(0,1.7fr)_minmax(0,1fr)]">
        <Card>
          <CardHeader>
            <CardTitle>Good experiences over time</CardTitle>
            <CardDescription>
              Share of page views rated good, per metric. A metric passes Core Web Vitals when at least 75% of views are good. Vertical lines are releases; dashed ones
              marked ✎ are notes.
            </CardDescription>
            {previousTrend.length > 0 && (
              <CardAction>
                <label className="flex cursor-pointer items-center gap-2 text-xs text-muted-foreground">
                  <Checkbox checked={showPrev} onCheckedChange={(c) => togglePrev(c === true)} /> Compare with previous period
                </label>
              </CardAction>
            )}
          </CardHeader>
          <CardContent>
            <GoodShareChart rows={trend} previous={previousTrend} showPrevious={showPrev} markers={props.deploys} filters={filters} path={path} />
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>What needs attention</CardTitle>
          </CardHeader>
          <CardContent>
            {notices.length > 0 && (
              <ul className={cn("grid gap-3", insights.length > 0 && "mb-3 border-b pb-3")} aria-label="Pages to look at">
                {notices.map((n) => (
                  <NoticeItem key={n.id} n={n} />
                ))}
              </ul>
            )}
            {insights.length === 0 ? (
              notices.length === 0 && <p className="text-sm text-muted-foreground">Nothing stands out. Nice.</p>
            ) : (
              <ul className="grid gap-3">
                {insights.map((i, k) => {
                  const href = i.page === "third" ? withFilters(routes.third, filters) : i.metric ? metricHref(i.metric, i.filter) : null;
                  return (
                    <li key={k} className="flex gap-3">
                      <StateIcon state={i.level} />
                      <div className="text-sm">
                        <div className="font-medium">
                          {href ? (
                            <AppLink href={href} className="hover:underline">
                              {i.title}
                            </AppLink>
                          ) : (
                            i.title
                          )}
                        </div>
                        <div className="text-muted-foreground">{i.detail}</div>
                      </div>
                    </li>
                  );
                })}
              </ul>
            )}
          </CardContent>
        </Card>
      </div>

      {heatmap.length > 1 && <Heatmap rows={heatmap} metricHref={metricHref} r={r} />}

      <Card>
        <CardHeader>
          <CardTitle>Page types</CardTitle>
          <CardDescription>
            Click a row to see everything for that page type.
            {auth?.admin && (
              <>
                {" "}
                Page types come from the page's <code className="rounded bg-muted px-1 text-xs">page-type</code> meta tag, your{" "}
                <a className="underline" href={routes.settings}>
                  template rules
                </a>
                , or automatic URL grouping.
              </>
            )}
          </CardDescription>
        </CardHeader>
        <CardContent>
          {pageTypes.length === 0 ? (
            <p className="text-sm text-muted-foreground">No data yet.</p>
          ) : (
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Page type</TableHead>
                  <TableHead className="text-right">Views</TableHead>
                  {CORE.map((m) => (
                    <TableHead key={m} colSpan={2} className="text-center">
                      {LABELS[m]}
                    </TableHead>
                  ))}
                </TableRow>
              </TableHeader>
              <TableBody>
                {pageTypes.map((t) => {
                  const tv = views(t);
                  const href = withFilters(path, filters, { type: String(t.value) });
                  return (
                    <TableRow key={String(t.value)} className="cursor-pointer" onClick={() => visit(href)}>
                      <TableCell className="font-medium">
                        <AppLink href={href} onClick={(e) => e.stopPropagation()}>
                          {String(t.value)}
                        </AppLink>
                      </TableCell>
                      <TableCell className="text-right tabular-nums" title={tv.title}>
                        {tv.text}
                      </TableCell>
                      {CORE.map((m) => {
                        const s = split(t, m);
                        return [
                          <TableCell key={m} className="text-right">
                            <RatingPill rating={r(m, t[m])}>{value(m, t[m])}</RatingPill>
                          </TableCell>,
                          <TableCell key={`${m}-bar`} className="w-28">
                            <RatingBar {...s} />
                          </TableCell>,
                        ];
                      })}
                    </TableRow>
                  );
                })}
              </TableBody>
            </Table>
          )}
        </CardContent>
      </Card>
    </AppShell>
  );
}

function MetricCard({ m, summary, previous, rating: rt, href }: { m: Metric; summary: Row; previous: Row; rating: Rating; href: string }) {
  const s = split(summary, m);
  const chg = delta(summary, previous, m);
  const low = isLow(s.n);
  return (
    <AppLink href={href} className="group">
      <Card className="h-full gap-3 py-4 transition-colors group-hover:border-foreground/20 group-hover:bg-muted/30">
        <CardHeader className="px-4">
          <CardDescription className="truncate">
            <span className="font-semibold text-foreground">{LABELS[m]}</span> · <span title={NAMES[m]}>{PLAIN[m]}</span>
          </CardDescription>
          <CardTitle className="flex items-baseline gap-2 text-3xl font-semibold tabular-nums">
            {s.n ? value(m, summary[m]) : "–"}
            {s.n > 0 && (
              <span className={cn("text-sm", TEXT[rt])} aria-label={rt}>
                {SHAPE[rt]}
              </span>
            )}
          </CardTitle>
        </CardHeader>
        <CardContent className="flex flex-col gap-2 px-4">
          <div className="flex flex-wrap items-center gap-1 text-xs">
            {low && <LowSample n={s.n} className="mr-1" />}
            {chg !== null && Math.abs(chg) >= 1 && s.n ? (
              <span className={cn("inline-flex items-center gap-0.5 font-medium", chg < 0 ? "text-good" : "text-poor")}>
                {chg > 0 ? <ArrowUpRight className="size-3.5" /> : <ArrowDownRight className="size-3.5" />}
                {Math.round(Math.abs(chg))}% <span className="font-normal text-muted-foreground">vs previous period</span>
              </span>
            ) : (
              <span className="inline-flex items-center gap-1 text-muted-foreground">
                <Minus className="size-3" />
                {!s.n ? "No data yet" : chg === null ? "Not enough earlier data to compare" : "No change vs previous period"}
              </span>
            )}
          </div>
          <RatingBar {...s} />
          <div className="text-[11px] text-muted-foreground tabular-nums">
            {Math.round(s.good)}% good · {Math.round(s.ni)}% need improvement · {Math.round(s.poor)}% poor
          </div>
        </CardContent>
      </Card>
    </AppLink>
  );
}

function Heatmap({ rows, metricHref, r }: { rows: Row[]; metricHref: (m: string, c?: Record<string, string>) => string; r: (m: string, v: unknown) => Rating }) {
  const [m, setM] = useState<Metric>("lcp");
  const sum = (key: "type" | "device") => {
    const totals = new Map<string, number>();
    for (const row of rows) totals.set(String(row[key]), (totals.get(String(row[key])) ?? 0) + num(row.views));
    return [...totals.entries()].sort((a, b) => b[1] - a[1]).map(([k]) => k);
  };
  const types = sum("type");
  const devices = sum("device");
  const cell = new Map(rows.map((row) => [`${row.type}|${row.device}`, row]));
  const tint: Record<Rating, string> = { good: "bg-good/10 hover:bg-good/20", ni: "bg-ni/10 hover:bg-ni/20", poor: "bg-poor/10 hover:bg-poor/20", none: "" };

  return (
    <Card>
      <CardHeader>
        <CardTitle>Where it's slow: page type × device</CardTitle>
        <CardDescription>p75 for each combination, coloured by rating. Click a cell to see that metric for just those visits. Cells with fewer than 5 page views are left blank.</CardDescription>
        <CardAction>
          <Tabs value={m} onValueChange={(v) => setM(v as Metric)}>
            <TabsList>
              {CORE.map((x) => (
                <TabsTrigger key={x} value={x}>
                  {LABELS[x]}
                </TabsTrigger>
              ))}
            </TabsList>
          </Tabs>
        </CardAction>
      </CardHeader>
      <CardContent className="overflow-x-auto">
        <table className="w-full border-separate border-spacing-1 text-sm">
          <thead>
            <tr>
              <th className="px-2 text-left font-medium text-muted-foreground">Page type</th>
              {devices.map((d) => (
                <th key={d} className="px-2 text-center font-medium text-muted-foreground">
                  {d}
                </th>
              ))}
            </tr>
          </thead>
          <tbody>
            {types.map((t) => (
              <tr key={t}>
                <td className="px-2 font-medium whitespace-nowrap">{t}</td>
                {devices.map((d) => {
                  const c = cell.get(`${t}|${d}`);
                  const n = c ? num(c[`${m}_n`]) : 0;
                  if (!c || n < 5) {
                    return (
                      <td key={d} className="rounded-md bg-muted/30 px-2 py-2 text-center text-muted-foreground">
                        {n ? "–" : ""}
                      </td>
                    );
                  }
                  const rt = r(m, c[m]);
                  const href = metricHref(m, { type: t, device: d });
                  return (
                    <td key={d} className={cn("cursor-pointer rounded-md px-2 py-2 text-center transition-colors", tint[rt])} onClick={() => visit(href)}>
                      <AppLink href={href} className="flex flex-col items-center" onClick={(e) => e.stopPropagation()}>
                        <span className={cn("inline-flex items-center gap-1 font-medium tabular-nums", TEXT[rt])}>
                          <span aria-hidden className="text-[0.6rem]">
                            {SHAPE[rt]}
                          </span>
                          {value(m, c[m])}
                        </span>
                        <span className="text-[11px] text-muted-foreground">{int(n)} views</span>
                      </AppLink>
                    </td>
                  );
                })}
              </tr>
            ))}
          </tbody>
        </table>
      </CardContent>
    </Card>
  );
}

/** A page that got slower or heavier, found by the hourly check; stays until it recovers or someone says "got it". */
function NoticeItem({ n }: { n: Notice }) {
  return (
    <li className="flex gap-3">
      <StateIcon state={n.level} />
      <div className="min-w-0 flex-1 text-sm">
        <div className="font-medium break-words">
          {n.href ? (
            <AppLink href={n.href} className="hover:underline">
              {n.title}
            </AppLink>
          ) : (
            n.title
          )}
        </div>
        <div className="text-muted-foreground">
          {n.detail} <span className="whitespace-nowrap">· Since {n.since}</span>
        </div>
      </div>
      <Button
        variant="ghost"
        size="sm"
        className="-my-1 shrink-0 text-muted-foreground"
        title="Hide this for everyone until it gets clearly worse"
        onClick={() => router.post(n.dismissUrl, {}, { preserveScroll: true })}
      >
        Got it
      </Button>
    </li>
  );
}

function StateIcon({ state }: { state: Rating }) {
  const cls = "mt-0.5 size-4 shrink-0";
  if (state === "good") return <CircleCheck className={cn(cls, "text-good")} aria-hidden />;
  if (state === "none") return <CircleHelp className={cn(cls, "text-muted-foreground")} aria-hidden />;
  return <CircleX className={cn(cls, state === "ni" ? "text-ni" : "text-poor")} aria-hidden />;
}

function listJoin(items: string[]): string {
  return items.length < 2 ? items.join("") : `${items.slice(0, -1).join(", ")} and ${items[items.length - 1]}`;
}

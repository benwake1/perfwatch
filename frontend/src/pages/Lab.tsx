import { CartesianGrid, Line, LineChart, Tooltip, XAxis, YAxis } from "recharts";
import { ExternalLink, Film } from "lucide-react";
import { buttonVariants } from "@/components/ui/button";
import { usePage } from "@inertiajs/react";
import { AppShell } from "@/layouts/AppShell";
import { ChartFrame, TipBox, TipRow, markerLines } from "@/components/chart-kit";
import { Empty, Hint, PostButton, Section, Tag } from "@/components/kit";
import { LowSample, RatingPill, SHAPE, TEXT } from "@/components/rating";
import { AppLink } from "@/components/app-link";
import { ChartContainer, ChartLegend, ChartLegendContent } from "@/components/ui/chart";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { LABELS, int, isLow, maybe, num, rating, value, type Thresholds } from "@/lib/fmt";
import type { Marker, Rating, Row, SharedProps, ShellProps } from "@/lib/types";
import { cn } from "@/lib/utils";

type Issue = { title: string; ms?: number; count?: number };
type LabRow = Row & { field: Row | null; psi: (Row & { opportunities: Issue[]; a11y_issues: Issue[] }) | null; opportunities: Issue[]; a11y_issues: Issue[] };
type Score = { t: string; lab: number | null; psi: number | null; a11y: number | null };

type Props = ShellProps & {
  lab: LabRow[];
  scores: Record<string, Score[]>;
  labDeploys: Marker[];
  interval: string;
  psiEnabled: boolean;
  runUrl: string | null;
};

const scoreRating = (s: unknown): Rating => {
  const n = maybe(s);
  return n === null ? "none" : n >= 90 ? "good" : n >= 50 ? "ni" : "poor";
};

const bytes = (b: unknown) => {
  const n = num(b);
  if (!n) return "–";
  return n >= 1048576 ? `${(n / 1048576).toFixed(1)} MB` : `${int(n / 1024)} KB`;
};

const RANK: Record<Rating, number> = { good: 0, ni: 1, poor: 2, none: -1 };

export default function Lab(props: Props) {
  const { lab, runUrl, psiEnabled, interval, routes } = props;
  const { auth } = usePage<SharedProps>().props;
  return (
    <AppShell
      shell={props}
      title="Lab tests"
      intro={
        <>
          Scheduled Lighthouse tests of speed and accessibility (median of 3 runs) every {interval}, next to what real visitors experienced on the same page over the{" "}
          {props.filters.label.toLowerCase()}.{psiEnabled && " Google PageSpeed Insights also tests the same pages once a day, as a second opinion from Google's servers."}
          {auth?.admin && (
            <>
              {" "}
              Choose the pages{psiEnabled ? "" : " or turn on PageSpeed Insights"} in{" "}
              <AppLink className="text-primary hover:underline" href={routes.settings}>
                settings
              </AppLink>
              .
            </>
          )}
        </>
      }
      actions={
        runUrl && (
          <PostButton url={runUrl} variant="default">
            Run tests now
          </PostButton>
        )
      }
    >
      {lab.length === 0 ? (
        <Section>
          <Empty>No lab results yet.{runUrl && " Click “Run tests now”; results appear here after a few minutes."}</Empty>
        </Section>
      ) : (
        lab.map((r) => <LabCard key={`${r.url}|${r.device}`} r={r} history={props.scores[`${r.url}|${r.device}`] ?? []} deploys={props.labDeploys} thresholds={props.thresholds} />)
      )}
    </AppShell>
  );
}

function Score({ label, v }: { label: string; v: unknown }) {
  const r = scoreRating(v);
  return (
    <div className="text-right">
      <div className="text-xs text-muted-foreground">{label}</div>
      <div className={cn("text-3xl font-semibold tabular-nums", TEXT[r])}>
        {maybe(v) === null ? "–" : Math.round(num(v))}
        <span className="ml-1 text-sm" aria-hidden>
          {SHAPE[r]}
        </span>
      </div>
    </div>
  );
}

function LabCard({ r, history, deploys, thresholds }: { r: LabRow; history: Score[]; deploys: Marker[]; thresholds: Thresholds }) {
  const p = r.psi;
  const labOk = num(r.runs_total) > 0 && !r.error;
  const psiOk = !!p && !p.error;
  const a11y = labOk && r.a11y_score != null ? r.a11y_score : psiOk ? p!.a11y_score : null;
  const src = labOk ? r : psiOk ? p : null;
  const f = r.field;

  // Where the lab and real visitors land in different ratings, say which way and why it usually happens.
  const gaps: { m: string; worse: boolean; lab: unknown; field: unknown }[] = [];
  if (src && f && num(f.views) >= 20) {
    for (const m of ["lcp", "cls", "ttfb"]) {
      const lr = rating(thresholds, m, src[m]);
      const fr = rating(thresholds, m, f[m]);
      if (lr !== "none" && fr !== "none" && lr !== fr) gaps.push({ m, worse: RANK[fr] > RANK[lr], lab: src[m], field: f[m] });
    }
  }
  const list = (set: typeof gaps) =>
    set.map((g) => `${LABELS[g.m as "lcp"]} (${value(g.m, g.field)} for visitors, ${value(g.m, g.lab)} in the lab)`).join(", ").replace(/, ([^,]*)$/, " and $1");
  const worse = gaps.filter((g) => g.worse);
  const better = gaps.filter((g) => !g.worse);

  const opps = labOk && r.opportunities.length ? r.opportunities : psiOk ? p!.opportunities : [];
  const issues = labOk && r.a11y_score != null ? r.a11y_issues : psiOk ? (p!.a11y_issues ?? []) : [];
  const psiUrl = `https://pagespeed.web.dev/report?${new URLSearchParams({ url: String(r.url), form_factor: r.device === "desktop" ? "desktop" : "mobile" })}`;
  const pill = (m: string, v: unknown, muted = false) => (
    <RatingPill rating={rating(thresholds, m, v)} muted={muted}>
      {value(m, v)}
    </RatingPill>
  );
  const fewVisits = isLow(f?.views);

  return (
    <Section
      title={
        <span className="flex flex-wrap items-center gap-2">
          <a href={String(r.url)} target="_blank" rel="noopener" className="break-all hover:underline">
            {r.path}
          </a>
          <Tag>{r.device}</Tag>
          {r.debugUrl && (
            <AppLink href={String(r.debugUrl)} className={buttonVariants({ variant: "outline", size: "sm" })}>
              <Film />
              Filmstrip, waterfall &amp; console
            </AppLink>
          )}
        </span>
      }
      description={
        <>
          {num(r.runs_total) ? `Last tested ${r.last_run} UTC · ${r.runs_total} tests so far` : "Not lab-tested yet"}
          {p && ` · PSI ${p.last_run} UTC`}
        </>
      }
      action={
        <div className="flex gap-6">
          {labOk && <Score label="Lighthouse" v={r.score} />}
          {psiOk && <Score label="Google PSI" v={p!.score} />}
          {a11y != null && <Score label="Accessibility" v={a11y} />}
        </div>
      }
    >
      <div className="grid gap-4">
        {p?.error && <ErrorLine>Google PageSpeed Insights: {String(p.error).slice(0, 300)}</ErrorLine>}
        {r.error && <ErrorLine>{String(r.error).slice(0, 300)}</ErrorLine>}
        {(labOk || psiOk) && (
          <>
            <div className="overflow-x-auto">
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead />
                    {["LCP", "CLS", "TTFB", "FCP", "TBT", "INP"].map((h) => (
                      <TableHead key={h} className="text-right">
                        {h}
                      </TableHead>
                    ))}
                    <TableHead className="text-right">Page weight</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {labOk && (
                    <TableRow>
                      <TableCell className="font-medium">Lab</TableCell>
                      {["lcp", "cls", "ttfb", "fcp"].map((m) => (
                        <TableCell key={m} className="text-right">
                          {pill(m, r[m])}
                        </TableCell>
                      ))}
                      <TableCell className="text-right tabular-nums">{value("tbt", r.tbt)}</TableCell>
                      <TableCell className="text-right text-xs text-muted-foreground">not measurable</TableCell>
                      <TableCell className="text-right whitespace-nowrap tabular-nums">
                        {bytes(r.page_bytes)} · {r.requests} requests
                      </TableCell>
                    </TableRow>
                  )}
                  {psiOk && (
                    <TableRow>
                      <TableCell className="whitespace-nowrap">
                        <span className="font-medium">Google PSI</span>{" "}
                        <a className="inline-flex items-center gap-0.5 text-xs text-muted-foreground hover:underline" href={psiUrl} target="_blank" rel="noopener">
                          open <ExternalLink className="size-3" />
                        </a>
                      </TableCell>
                      {["lcp", "cls", "ttfb", "fcp"].map((m) => (
                        <TableCell key={m} className="text-right">
                          {pill(m, p![m])}
                        </TableCell>
                      ))}
                      <TableCell className="text-right tabular-nums">{value("tbt", p!.tbt)}</TableCell>
                      <TableCell className="text-right text-xs text-muted-foreground">not measurable</TableCell>
                      <TableCell className="text-right whitespace-nowrap tabular-nums">
                        {bytes(p!.page_bytes)} · {p!.requests} requests
                      </TableCell>
                    </TableRow>
                  )}
                  <TableRow>
                    <TableCell className="whitespace-nowrap">
                      <span className="font-medium">Real visitors</span> <span className="text-xs text-muted-foreground">p75</span>
                    </TableCell>
                    {["lcp", "cls", "ttfb"].map((m) => (
                      <TableCell key={m} className="text-right">
                        {pill(m, f?.[m], fewVisits)}
                      </TableCell>
                    ))}
                    <TableCell className="text-right text-muted-foreground">–</TableCell>
                    <TableCell className="text-right text-muted-foreground">–</TableCell>
                    <TableCell className="text-right">{pill("inp", f?.inp, fewVisits)}</TableCell>
                    <TableCell className="text-right text-xs whitespace-nowrap text-muted-foreground">
                      {f ? `${int(num(f.views))} page views` : "no visits yet"}
                      {fewVisits && <LowSample n={num(f!.views)} className="ml-1.5" />}
                    </TableCell>
                  </TableRow>
                </TableBody>
              </Table>
            </div>

            {gaps.length > 0 && (
              <div className="grid gap-1.5 rounded-lg border bg-muted/40 px-4 py-3 text-sm">
                {worse.length > 0 && (
                  <p>
                    <strong>Real visitors fare worse than the lab</strong> on {list(worse)}. They're likely on slower devices or networks than the test, or get content the test
                    doesn't: personalisation, consent banners, cache misses.
                  </p>
                )}
                {better.length > 0 && (
                  <p>
                    <strong>The lab is harsher than real visitors</strong> on {list(better)}. The lab simulates a slow phone and most visitors are faster, so go by real visitors
                    here.
                  </p>
                )}
              </div>
            )}

            {history.length > 1 && <ScoreHistory rows={history} deploys={deploys} title={`${r.path}-${r.device}`} />}

            <div className="grid gap-4 lg:grid-cols-2">
              {opps.length > 0 && (
                <div>
                  <h3 className="mb-1.5 text-sm font-medium">
                    Top opportunities {!(labOk && r.opportunities.length) && <span className="font-normal text-muted-foreground">from Google PSI</span>}
                  </h3>
                  <ul className="list-disc space-y-1 pl-5 text-sm">
                    {opps.slice(0, 5).map((o, i) => (
                      <li key={i}>
                        {o.title}
                        {!!o.ms && <span className="text-muted-foreground"> · could save about {int(o.ms)} ms</span>}
                      </li>
                    ))}
                  </ul>
                </div>
              )}
              {issues.length > 0 && (
                <div>
                  <h3 className="mb-1.5 text-sm font-medium">
                    Accessibility issues {!(labOk && r.a11y_score != null) && <span className="font-normal text-muted-foreground">from Google PSI</span>}
                  </h3>
                  <ul className="list-disc space-y-1 pl-5 text-sm">
                    {issues.slice(0, 6).map((o, i) => (
                      <li key={i}>
                        {o.title}
                        {!!o.count && (
                          <span className="text-muted-foreground">
                            {" "}
                            · {o.count} {o.count === 1 ? "element" : "elements"}
                          </span>
                        )}
                      </li>
                    ))}
                  </ul>
                  <Hint className="mt-1.5">Automated checks catch about a third of accessibility problems. A perfect score doesn't mean the page is accessible.</Hint>
                </div>
              )}
            </div>
          </>
        )}
      </div>
    </Section>
  );
}

function ErrorLine({ children }: { children: React.ReactNode }) {
  return <div className="rounded-md border border-destructive/40 bg-destructive/5 px-3 py-2 text-sm break-words text-destructive">{children}</div>;
}

/** Lighthouse solid, Google PSI dashed, accessibility dotted; one 0-100 scale. */
function ScoreHistory({ rows, deploys, title }: { rows: Score[]; deploys: Marker[]; title: string }) {
  const hasPsi = rows.some((r) => r.psi != null);
  const hasA11y = rows.some((r) => r.a11y != null);
  const config = {
    lab: { label: "Lighthouse score", color: "var(--s-lcp)" },
    ...(hasPsi ? { psi: { label: "Google PSI score", color: "var(--s-inp)" } } : {}),
    ...(hasA11y ? { a11y: { label: "Accessibility score", color: "var(--s-cls)" } } : {}),
  };
  const times = rows.map((r) => r.t);
  return (
    <div className="grid gap-1">
      <h3 className="text-sm font-medium">Score history</h3>
      <ChartFrame
        rows={rows}
        filename={`lab-scores-${title.replace(/[^\w-]+/g, "_")}`}
        columns={[
          { label: "Run (UTC)", get: (r) => r.t },
          { label: "Lighthouse", get: (r) => r.lab, num: true },
          ...(hasPsi ? [{ label: "Google PSI", get: (r: Score) => r.psi, num: true }] : []),
          ...(hasA11y ? [{ label: "Accessibility", get: (r: Score) => r.a11y, num: true }] : []),
        ]}
      >
        <ChartContainer config={config} className="aspect-auto h-52 w-full">
          <LineChart data={rows} margin={{ top: 16, right: 12, left: 0, bottom: 0 }}>
            <CartesianGrid vertical={false} />
            <XAxis dataKey="t" tickFormatter={(t: string) => t.slice(5, 10)} tickLine={false} axisLine={false} minTickGap={24} />
            <YAxis width={32} domain={[0, 100]} ticks={[0, 25, 50, 75, 100]} tickLine={false} axisLine={false} />
            {markerLines(deploys, times)}
            <Line dataKey="lab" stroke="var(--color-lab)" strokeWidth={2} dot={{ r: 2.5, strokeWidth: 0, fill: "var(--color-lab)" }} connectNulls isAnimationActive={false} />
            {hasPsi && <Line dataKey="psi" stroke="var(--color-psi)" strokeWidth={2} strokeDasharray="6 4" dot={{ r: 2.5, strokeWidth: 0, fill: "var(--color-psi)" }} connectNulls isAnimationActive={false} />}
            {hasA11y && <Line dataKey="a11y" stroke="var(--color-a11y)" strokeWidth={2} strokeDasharray="2 3" dot={false} connectNulls isAnimationActive={false} />}
            <Tooltip
              cursor={{ stroke: "var(--border)", strokeDasharray: "3 3" }}
              content={({ active, payload }) => {
                const d = payload?.[0]?.payload as Score | undefined;
                if (!active || !d) return null;
                return (
                  <TipBox title={`${d.t} UTC`}>
                    <TipRow swatch="var(--s-lcp)" label="Lighthouse" value={d.lab ?? "–"} />
                    {hasPsi && <TipRow swatch="var(--s-inp)" dashed label="Google PSI" value={d.psi ?? "–"} />}
                    {hasA11y && <TipRow swatch="var(--s-cls)" dashed label="Accessibility" value={d.a11y ?? "–"} />}
                  </TipBox>
                );
              }}
            />
            <ChartLegend content={<ChartLegendContent />} />
          </LineChart>
        </ChartContainer>
      </ChartFrame>
    </div>
  );
}

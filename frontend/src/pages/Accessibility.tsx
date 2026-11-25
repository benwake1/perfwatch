import { Fragment, useMemo, useState } from "react";
import { useForm, usePage } from "@inertiajs/react";
import { AlertTriangle, ChevronDown, ChevronRight, ExternalLink, Loader2 } from "lucide-react";
import { AppShell } from "@/layouts/AppShell";
import { AppLink } from "@/components/app-link";
import { CheckField, Code, ConfirmAction, Empty, Field, Hint, InfoTip, NativeSelect, PostButton, Section, Tag } from "@/components/kit";
import { StatusPill, usePollWhile } from "@/components/lab-kit";
import { trimUrl } from "@/components/tables";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { cn } from "@/lib/utils";
import type { ShellProps } from "@/lib/types";

type Status = "fail" | "review" | "pass" | "na" | "untested";
type Impact = "critical" | "serious" | "moderate" | "minor";

type CriterionRow = { id: string; name: string; level: string; status: Status; impact: Impact | null; elements: number; types: number; penalty: number };

type Grade = {
  label: string;
  score: number;
  grade: "A" | "B" | "C" | "D" | "F";
  criteria: CriterionRow[];
  counts: Record<Status, number>;
  coverage: { tested: number; total: number };
  version: string;
};

type Obligation = { standard: string; wcag: string; level: string; from: string | null; status: string; note?: string };

type Law = {
  id: string;
  name: string;
  short: string;
  jurisdiction: string;
  summary: string;
  instrument: string | null;
  sources: string[];
  verified_at: string | null;
  deadlines: { date: string; label: string }[];
  current: Obligation | null;
  target: string | null;
  upcoming: (Obligation & { target: string; extra: number; extraFailing: string[]; grade: string })[];
};

type Issue = {
  fingerprint: string;
  rule: string;
  kind: "fail" | "review";
  help: string;
  help_url: string;
  criteria: string[];
  impact: Impact;
  elements: number;
  pages: number;
  types: string[];
  devices: string[];
  selector: string;
  html: string;
  summary: string;
  example_url: string;
  change: "new" | "still" | "back" | null;
};

type Element = { url: string; path: string; page_type: string; device: string; selector: string; html: string; summary: string };

type Report = {
  id: string;
  status: string;
  at: string;
  ago: string;
  by: string | null;
  pages: number;
  types: number;
  errors: number;
  scans: number;
  expected: number;
  axe: string;
  grades: Record<string, Grade>;
  laws: Law[];
  issues: Issue[];
  fixed: { fingerprint: string; rule: string; help: string; criteria: string[]; impact: Impact; pages: number; selector: string }[];
  pageRows: { url: string; path: string; page_type: string; device: string; violations: number; incomplete: number; error: string; at: string }[];
  compared: boolean;
  csvUrl: string;
  elementsUrl: string;
};

type Props = ShellProps & {
  report: Report | null;
  running: { id: string; done: number; expected: number; ago: string } | null;
  scans: { id: string; status: string; at: string; pages: number | null; href: string }[];
  history: { id: string; at: string; score: number; grade: string; failing: number }[];
  target: string;
  targets: { key: string; label: string }[];
  siteLaws: string[];
  allLaws: { id: string; short: string; name: string; jurisdiction: string }[];
  setup: { urls: number; urlSample: string[]; sample: number; sampleChoices: number[]; weekly: boolean; maxPages: number; maxUrls: number; origin: string };
  urls: { scan: string | null; import: string | null; clear: string | null; settings: string | null; preview: string | null };
};

const STATUS_WORD: Record<Status, string> = {
  fail: "Fails",
  review: "Needs a check",
  pass: "No problems found",
  na: "Not on these pages",
  untested: "Check by hand",
};
const STATUS_CLASS: Record<Status, string> = {
  fail: "border-poor/40 bg-poor/10 text-poor",
  review: "border-ni/40 bg-ni/10 text-ni",
  pass: "border-good/40 bg-good/10 text-good",
  na: "text-muted-foreground",
  untested: "text-muted-foreground border-dashed",
};
const STATUS_SHAPE: Record<Status, string> = { fail: "▲", review: "■", pass: "●", na: "·", untested: "○" };
const IMPACT_ORDER: Impact[] = ["critical", "serious", "moderate", "minor"];
const IMPACT_WORD: Record<Impact, string> = { critical: "Critical", serious: "Serious", moderate: "Moderate", minor: "Minor" };
const CHANGE_WORD = { new: "New", still: "Still there", back: "Back again" } as const;

const gradeClass = (g: string) => (g === "A" || g === "B" ? "text-good" : g === "C" ? "text-ni" : "text-poor");

function StatusBadge({ status }: { status: Status }) {
  return (
    <span className={cn("inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-xs font-medium whitespace-nowrap", STATUS_CLASS[status])}>
      <span aria-hidden>{STATUS_SHAPE[status]}</span>
      {STATUS_WORD[status]}
    </span>
  );
}

function GradeLetter({ grade, className }: { grade: string; className?: string }) {
  return <span className={cn("font-semibold tabular-nums", gradeClass(grade), className)}>{grade}</span>;
}

export default function AccessibilityPage(props: Props) {
  const { report, running, urls } = props;
  usePollWhile(!!running, 10000);
  const errors = usePage().props.errors as Record<string, string> | undefined;

  return (
    <AppShell
      shell={props}
      title="Accessibility"
      intro={
        <>
          Automated checks of your pages against the Web Content Accessibility Guidelines (WCAG), graded for the version and level you’re working to and for the laws you choose.
          Automated tools find roughly a third of accessibility problems, so a good grade means fewer known problems, not that a site conforms.{" "}
          <strong className="font-medium">This is guidance, not legal advice.</strong>
        </>
      }
      actions={urls.scan ? <PostButton url={urls.scan} variant="default" disabled={!!running}>{running ? "Scan running…" : "Scan now"}</PostButton> : undefined}
    >
      {errors?.scan && (
        <p role="alert" className="rounded-lg border border-poor/40 bg-poor/5 px-4 py-2.5 text-sm">
          {errors.scan}
        </p>
      )}
      {running && <Progress r={running} />}
      {report ? (
        <ReportView {...props} report={report} />
      ) : (
        !running && (
          <Section title="No scans yet">
            <Empty>
              Scans check your lab test pages, the busiest pages from real traffic, and any pages you import below, at desktop and mobile sizes.
              {urls.scan ? " Press Scan now to start one." : " Ask someone with an account to start one."}
            </Empty>
          </Section>
        )
      )}
      {(urls.import || urls.settings) && <Setup {...props} />}
    </AppShell>
  );
}

function Progress({ r }: { r: NonNullable<Props["running"]> }) {
  const pct = r.expected ? Math.round((100 * r.done) / r.expected) : 0;
  return (
    <Section title="Scan in progress" description={`Started ${r.ago}. Pages are scanned one at a time, after any waiting lab tests. This page updates by itself.`}>
      <div className="grid gap-2">
        <div className="flex items-center gap-2 text-sm">
          <Loader2 className="size-4 animate-spin" aria-hidden />
          {r.done} of {r.expected} page scans done ({pct}%)
        </div>
        <div className="h-2 overflow-hidden rounded-full bg-muted" role="progressbar" aria-label="Scan progress" aria-valuemin={0} aria-valuemax={r.expected} aria-valuenow={r.done}>
          <div className="h-full bg-primary transition-[width]" style={{ width: `${pct}%` }} />
        </div>
      </div>
    </Section>
  );
}

function ReportView(props: Props & { report: Report }) {
  const { report, targets, target } = props;
  const [view, setView] = useState(target);
  const g = report.grades[view] ?? report.grades[target];

  return (
    <>
      <Section
        title={
          <span className="flex flex-wrap items-center gap-2">
            Grade
            {report.status !== "done" && <StatusPill status={report.status} />}
          </span>
        }
        description={
          <>
            Scan of {report.pages} {report.pages === 1 ? "page" : "pages"} ({report.types} page {report.types === 1 ? "type" : "types"}) at desktop and mobile, {report.ago}
            {report.by ? ` by ${report.by}` : ""}.{report.errors > 0 && ` ${report.errors} of ${report.scans} page scans couldn’t load the page; see Pages scanned.`}
          </>
        }
        action={
          <div className="grid gap-1.5">
            <label htmlFor="a11y-view" className="text-xs text-muted-foreground">
              Show grade for
            </label>
            <NativeSelect id="a11y-view" className="w-60 max-w-full" value={view} onChange={(e) => setView(e.target.value)}>
              {targets.map((t) => (
                <option key={t.key} value={t.key}>
                  {t.label}
                  {t.key === target ? " (your target)" : ""}
                </option>
              ))}
            </NativeSelect>
          </div>
        }
      >
        <div className="grid gap-6 xl:grid-cols-[auto_1fr] xl:items-center">
          <div className="flex items-center gap-5">
            <div className="grid size-24 place-items-center rounded-2xl border-2 text-6xl" aria-hidden>
              <GradeLetter grade={g.grade} />
            </div>
            <div className="grid gap-1">
              <div className="text-sm text-muted-foreground">{g.label}{view === target ? ", your target" : ""}</div>
              <div className="text-2xl font-semibold">
                <span className="sr-only">Grade </span>
                <GradeLetter grade={g.grade} className="sr-only" />
                <span className="tabular-nums">{g.score}</span>
                <span className="text-base font-normal text-muted-foreground"> / 100</span>
              </div>
              <div className="text-sm text-muted-foreground">
                {g.counts.fail} failing · {g.counts.review} to check · {g.coverage.tested} of {g.coverage.total} criteria tested automatically
              </div>
            </div>
          </div>
          <GradeMatrix grades={report.grades} view={view} target={target} onPick={setView} />
        </div>
        <Hint className="mt-4">
          A: 90 or more with no critical or serious failures. B: 80 or more with no critical failures. C: 65 or more. D: 50 or more. F: below 50, or a critical failure on a
          key journey. Each failing criterion costs points by how serious it is and how many page types it’s on. Criteria automated checks can’t test (
          {g.coverage.total - g.coverage.tested} here) don’t count either way: check those by hand. Grading version {g.version}, axe-core {report.axe || "unknown"}.
        </Hint>
      </Section>

      <Laws laws={report.laws} grades={report.grades} onPick={setView} />
      <Issues report={report} criteria={g} />
      <Criteria g={g} />
      {report.compared && <Fixed rows={report.fixed} />}
      <PagesScanned rows={report.pageRows} />
      <History {...props} />
    </>
  );
}

/** All nine grades at a glance: WCAG versions down, levels across. A real table, so screen readers get the headers. */
function GradeMatrix({ grades, view, target, onPick }: { grades: Record<string, Grade>; view: string; target: string; onPick: (k: string) => void }) {
  const versions = ["2.0", "2.1", "2.2"];
  const levels = ["A", "AA", "AAA"];
  return (
    <div className="overflow-x-auto">
      <table className="w-full max-w-md text-sm">
        <caption className="sr-only">Grades for each WCAG version and level. Choose one to see its details.</caption>
        <thead>
          <tr>
            <th scope="col" className="px-2 py-1 text-left font-medium text-muted-foreground">
              WCAG
            </th>
            {levels.map((l) => (
              <th key={l} scope="col" className="px-2 py-1 text-center font-medium whitespace-nowrap text-muted-foreground">
                Level {l}
              </th>
            ))}
          </tr>
        </thead>
        <tbody>
          {versions.map((v) => (
            <tr key={v}>
              <th scope="row" className="px-2 py-1 text-left font-medium">
                {v}
              </th>
              {levels.map((l) => {
                const k = `${v}-${l}`;
                const gr = grades[k];
                if (!gr) return <td key={k} />;
                return (
                  <td key={k} className="p-0.5 text-center">
                    <button
                      type="button"
                      onClick={() => onPick(k)}
                      aria-pressed={view === k}
                      aria-label={`WCAG ${v} ${l}: grade ${gr.grade}, ${gr.score} out of 100${k === target ? ", your target" : ""}`}
                      className={cn(
                        "w-full rounded-md border px-2 py-1.5 outline-none hover:bg-muted focus-visible:ring-[3px] focus-visible:ring-ring/50",
                        view === k && "border-primary bg-primary/5",
                        k === target && "font-semibold",
                      )}
                    >
                      <GradeLetter grade={gr.grade} /> <span className="text-xs text-muted-foreground tabular-nums">{Math.round(gr.score)}</span>
                      {k === target && <span className="ml-1 text-[0.65rem] text-primary">target</span>}
                    </button>
                  </td>
                );
              })}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

function Laws({ laws, grades, onPick }: { laws: Law[]; grades: Record<string, Grade>; onPick: (k: string) => void }) {
  return (
    <Section
      title="Laws and standards"
      description="How the site does against what each law checks today, and what changes are coming. Which laws apply depends on who you are and who you serve: ask a lawyer if you’re unsure."
    >
      <div className="grid gap-4 md:grid-cols-2">
        {laws.map((l) => {
          const gr = l.target ? grades[l.target] : null;
          return (
            <article key={l.id} className="grid content-start gap-2 rounded-lg border p-4">
              <div className="flex items-start justify-between gap-3">
                <div className="min-w-0">
                  <h3 className="font-medium">{l.name}</h3>
                  <div className="text-xs text-muted-foreground">
                    {l.jurisdiction}
                    {l.instrument ? ` · ${l.instrument}` : ""}
                  </div>
                </div>
                {gr && (
                  <button type="button" onClick={() => l.target && onPick(l.target)} className="shrink-0 text-right hover:underline" aria-label={`Show the ${gr.label} grade`}>
                    <GradeLetter grade={gr.grade} className="text-3xl" />
                    <div className="text-xs text-muted-foreground tabular-nums">{gr.score}</div>
                  </button>
                )}
              </div>
              <p className="text-sm text-muted-foreground">{l.summary}</p>
              {l.current ? (
                <p className="text-sm">
                  Checked against <strong className="font-medium">{standardName(l.current)}</strong>
                  {l.current.status === "benchmark" && ", the usual benchmark"}
                  {gr && `: ${gr.counts.fail} failing criteria.`}
                </p>
              ) : (
                <p className="text-sm">Nothing in force yet.</p>
              )}
              {l.upcoming.map((u) => (
                <div key={u.standard} className="rounded-md border border-ni/40 bg-ni/5 p-2.5 text-sm">
                  <div className="font-medium">
                    Coming: {standardName(u)}{u.from ? ` from ${u.from}` : ", date to be confirmed"}
                  </div>
                  <div className="text-muted-foreground">
                    Adds {u.extra} criteria; {u.extraFailing.length ? `${u.extraFailing.length} of them fail now (${u.extraFailing.join(", ")})` : "none of them fail now"}. Grade at that level:{" "}
                    <GradeLetter grade={u.grade} />.
                  </div>
                  {u.note && <div className="mt-1 text-xs text-muted-foreground">{u.note}</div>}
                </div>
              ))}
              {l.deadlines.length > 0 && (
                <ul className="grid gap-0.5 text-sm">
                  {l.deadlines.map((d) => (
                    <li key={d.date}>
                      <span className="font-medium tabular-nums">{d.date}</span>: {d.label}
                    </li>
                  ))}
                </ul>
              )}
              <div className="flex flex-wrap items-center gap-2 text-xs">
                {!l.verified_at && (
                  <span className="inline-flex items-center gap-1 text-ni">
                    <AlertTriangle className="size-3" aria-hidden /> Not yet checked against the source
                  </span>
                )}
                {l.sources.map((s) => (
                  <a key={s} href={s} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1 text-primary hover:underline">
                    Source <span className="sr-only">for {l.short} (opens in a new tab)</span>
                    <ExternalLink className="size-3" aria-hidden />
                  </a>
                ))}
              </div>
            </article>
          );
        })}
      </div>
    </Section>
  );
}

/** "WCAG 2.2 (GDS monitoring)" at AA reads "WCAG 2.2 AA (GDS monitoring)"; "EN 301 549 v3.2.1" reads "EN 301 549 v3.2.1 (WCAG 2.1 AA)". */
function standardName(o: Obligation) {
  const v = `WCAG ${o.wcag}`;
  return o.standard.startsWith(v) ? `${v} ${o.level}${o.standard.slice(v.length)}` : `${o.standard} (${v} ${o.level})`;
}

const PAGE = 50;

function Issues({ report, criteria }: { report: Report; criteria: Grade }) {
  // Start on failures, or on everything when nothing fails, so an all-clear scan still shows what to check.
  const [kind, setKind] = useState<"fail" | "review" | "all">(() => (report.issues.some((i) => i.kind === "fail") ? "fail" : "all"));
  const [impact, setImpact] = useState("");
  const [criterion, setCriterion] = useState("");
  const [type, setType] = useState("");
  const [q, setQ] = useState("");
  const [shown, setShown] = useState(PAGE);
  const inView = useMemo(() => new Set(criteria.criteria.map((c) => c.id)), [criteria]);
  const types = useMemo(() => [...new Set(report.issues.flatMap((i) => i.types))].sort(), [report.issues]);
  const failingCriteria = criteria.criteria.filter((c) => c.status === "fail" || c.status === "review");

  const rows = report.issues.filter(
    (i) =>
      // Only issues that count at the level being viewed: an AAA-only problem isn't something to fix for AA.
      (i.criteria.length === 0 ? kind !== "fail" : i.criteria.some((c) => inView.has(c))) &&
      (kind === "all" || i.kind === kind) &&
      (!impact || i.impact === impact) &&
      (!criterion || i.criteria.includes(criterion)) &&
      (!type || i.types.includes(type)) &&
      (!q || `${i.help} ${i.selector} ${i.rule} ${i.html}`.toLowerCase().includes(q.toLowerCase())),
  );
  const fails = report.issues.filter((i) => i.kind === "fail" && i.criteria.some((c) => inView.has(c)));

  return (
    <Section
      id="elements"
      title="Elements to fix"
      description={
        <>
          The same problem on many pages is one row, most serious first. Open a row for every element and page. “Needs a check” means the scanner couldn’t decide (often colour
          contrast over an image): look at it yourself. Showing issues that count for {criteria.label}.
        </>
      }
      action={
        <Button asChild variant="outline" size="sm">
          <a href={report.csvUrl}>Download all elements (CSV)</a>
        </Button>
      }
    >
      <div className="mb-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
        <Field label="Show" htmlFor="i-kind">
          <NativeSelect id="i-kind" value={kind} onChange={(e) => (setKind(e.target.value as typeof kind), setShown(PAGE))}>
            <option value="fail">Failures ({fails.length})</option>
            <option value="review">Needs a check</option>
            <option value="all">Both</option>
          </NativeSelect>
        </Field>
        <Field label="Impact" htmlFor="i-impact">
          <NativeSelect id="i-impact" value={impact} onChange={(e) => (setImpact(e.target.value), setShown(PAGE))}>
            <option value="">Any</option>
            {IMPACT_ORDER.map((i) => (
              <option key={i} value={i}>
                {IMPACT_WORD[i]}
              </option>
            ))}
          </NativeSelect>
        </Field>
        <Field label="WCAG criterion" htmlFor="i-crit">
          <NativeSelect id="i-crit" value={criterion} onChange={(e) => (setCriterion(e.target.value), setShown(PAGE))}>
            <option value="">Any</option>
            {failingCriteria.map((c) => (
              <option key={c.id} value={c.id}>
                {c.id} {c.name}
              </option>
            ))}
          </NativeSelect>
        </Field>
        <Field label="Page type" htmlFor="i-type">
          <NativeSelect id="i-type" value={type} onChange={(e) => (setType(e.target.value), setShown(PAGE))}>
            <option value="">Any</option>
            {types.map((t) => (
              <option key={t} value={t}>
                {t}
              </option>
            ))}
          </NativeSelect>
        </Field>
        <Field label="Search" htmlFor="i-q">
          <Input id="i-q" type="search" value={q} placeholder="Selector, rule or text" onChange={(e) => (setQ(e.target.value), setShown(PAGE))} />
        </Field>
      </div>

      {rows.length === 0 ? (
        <Empty>
          {report.issues.length === 0
            ? "The scanner found nothing to fix on these pages. Check the criteria it can’t test by hand."
            : kind === "fail" && fails.length === 0 && !impact && !criterion && !type && !q
              ? `No failures that count for ${criteria.label}. Choose “Both” to see what needs a check.`
              : "Nothing matches these filters."}
        </Empty>
      ) : (
        <>
          <p className="mb-2 text-sm text-muted-foreground" aria-live="polite">
            {rows.length} {rows.length === 1 ? "issue" : "issues"}, {rows.reduce((n, r) => n + r.elements, 0)} elements
          </p>
          <div className="overflow-x-auto">
            <Table>
              <caption className="sr-only">Accessibility issues, grouped by element</caption>
              <TableHeader>
                <TableRow>
                  <TableHead className="w-8">
                    <span className="sr-only">Open</span>
                  </TableHead>
                  <TableHead>Issue</TableHead>
                  <TableHead>Impact</TableHead>
                  <TableHead>WCAG</TableHead>
                  <TableHead className="text-right">Pages</TableHead>
                  <TableHead className="text-right">Elements</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {rows.slice(0, shown).map((i) => (
                  <IssueRow key={i.fingerprint} issue={i} elementsUrl={report.elementsUrl} />
                ))}
              </TableBody>
            </Table>
          </div>
          {rows.length > shown && (
            <Button variant="outline" size="sm" className="mt-3" onClick={() => setShown(shown + PAGE)}>
              Show {Math.min(PAGE, rows.length - shown)} more
            </Button>
          )}
        </>
      )}
    </Section>
  );
}

function IssueRow({ issue: i, elementsUrl }: { issue: Issue; elementsUrl: string }) {
  const [open, setOpen] = useState(false);
  const [elements, setElements] = useState<Element[] | null>(null);
  const [failed, setFailed] = useState(false);
  const id = `issue-${i.fingerprint.slice(0, 12)}`;
  const toggle = async () => {
    setOpen(!open);
    if (!open && elements === null) {
      try {
        const res = await fetch(`${elementsUrl}&fingerprint=${i.fingerprint}`, { headers: { Accept: "application/json" }, credentials: "same-origin" });
        if (!res.ok) throw new Error(String(res.status));
        setElements((await res.json()).elements);
      } catch {
        setFailed(true);
      }
    }
  };

  return (
    <Fragment>
      <TableRow className="align-top">
        <TableCell>
          <Button variant="ghost" size="icon" className="size-7" aria-expanded={open} aria-controls={id} onClick={toggle} aria-label={`${open ? "Close" : "Open"} ${i.help}`}>
            {open ? <ChevronDown className="size-4" aria-hidden /> : <ChevronRight className="size-4" aria-hidden />}
          </Button>
        </TableCell>
        <TableCell className="min-w-64 whitespace-normal">
          <div className="font-medium">{i.help}</div>
          <div className="mt-0.5 flex flex-wrap items-center gap-1.5">
            {i.kind === "review" && <Tag className="border-ni/40 text-ni">Needs a check</Tag>}
            {i.change && <Tag className={i.change === "still" ? "" : "border-poor/40 text-poor"}>{CHANGE_WORD[i.change]}</Tag>}
            <Code className="text-xs break-all">{trimUrl(i.selector, 80)}</Code>
          </div>
        </TableCell>
        <TableCell className="whitespace-nowrap">{IMPACT_WORD[i.impact] ?? i.impact}</TableCell>
        <TableCell className="text-sm whitespace-nowrap">{i.criteria.join(", ") || "Best practice"}</TableCell>
        <TableCell className="text-right tabular-nums">{i.pages}</TableCell>
        <TableCell className="text-right tabular-nums">{i.elements}</TableCell>
      </TableRow>
      {open && (
        <TableRow id={id}>
          <TableCell />
          <TableCell colSpan={5} className="whitespace-normal">
            <div className="grid gap-3 py-1">
              {i.summary && <pre className="text-sm whitespace-pre-wrap font-sans text-muted-foreground">{i.summary}</pre>}
              <div className="flex flex-wrap gap-3 text-sm">
                <a href={i.help_url} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1 text-primary hover:underline">
                  How to fix this <span className="sr-only">(opens in a new tab)</span>
                  <ExternalLink className="size-3" aria-hidden />
                </a>
                <span className="text-muted-foreground">
                  Rule <Code>{i.rule}</Code> · {i.types.join(", ")} · {i.devices.join(" and ")}
                </span>
              </div>
              {failed ? (
                <p className="text-sm text-poor">Couldn’t load the elements. Try again, or download the CSV.</p>
              ) : !elements ? (
                <p className="flex items-center gap-2 text-sm text-muted-foreground">
                  <Loader2 className="size-4 animate-spin" aria-hidden /> Loading elements…
                </p>
              ) : (
                <ul className="grid gap-2">
                  {elements.map((e, n) => (
                    <li key={n} className="grid gap-1 rounded-md border p-2 text-sm">
                      <div className="flex flex-wrap items-center gap-2">
                        <a href={e.url} target="_blank" rel="noreferrer" className="text-primary hover:underline break-all">
                          {trimUrl(e.path || e.url, 80)}
                        </a>
                        <Tag>{e.device}</Tag>
                        <Tag>{e.page_type}</Tag>
                      </div>
                      <Code className="text-xs">{e.selector}</Code>
                      {e.html && <pre className="overflow-x-auto rounded bg-muted p-2 text-xs whitespace-pre-wrap break-all">{e.html}</pre>}
                    </li>
                  ))}
                  {elements.length >= 500 && <Hint>Showing the first 500. The CSV has them all.</Hint>}
                </ul>
              )}
            </div>
          </TableCell>
        </TableRow>
      )}
    </Fragment>
  );
}

function Criteria({ g }: { g: Grade }) {
  const [filter, setFilter] = useState<"problems" | "all">("problems");
  const rows = filter === "all" ? g.criteria : g.criteria.filter((c) => c.status === "fail" || c.status === "review");
  return (
    <Section
      title={`${g.label} criteria`}
      description="Each success criterion and what the scan found. “Check by hand” criteria (like captions, or whether link text makes sense) need a person; “No problems found” means the automated rules passed, not that a person has checked."
      action={
        <NativeSelect aria-label="Which criteria to show" className="w-44" value={filter} onChange={(e) => setFilter(e.target.value as typeof filter)}>
          <option value="problems">With problems ({g.counts.fail + g.counts.review})</option>
          <option value="all">All {g.criteria.length}</option>
        </NativeSelect>
      }
    >
      {rows.length === 0 ? (
        <Empty>No criteria fail or need a check at this level.</Empty>
      ) : (
        <div className="overflow-x-auto">
          <Table>
            <caption className="sr-only">{g.label} success criteria and results</caption>
            <TableHeader>
              <TableRow>
                <TableHead>Criterion</TableHead>
                <TableHead>Level</TableHead>
                <TableHead>Result</TableHead>
                <TableHead>Worst impact</TableHead>
                <TableHead className="text-right">Elements</TableHead>
                <TableHead className="text-right">Page types</TableHead>
                <TableHead className="text-right">Points lost</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {rows.map((c) => (
                <TableRow key={c.id}>
                  <TableCell className="whitespace-normal">
                    <span className="tabular-nums">{c.id}</span> {c.name}
                  </TableCell>
                  <TableCell>{c.level}</TableCell>
                  <TableCell>
                    <StatusBadge status={c.status} />
                  </TableCell>
                  <TableCell>{c.impact ? IMPACT_WORD[c.impact] : ""}</TableCell>
                  <TableCell className="text-right tabular-nums">{c.elements || ""}</TableCell>
                  <TableCell className="text-right tabular-nums">{c.types || ""}</TableCell>
                  <TableCell className="text-right tabular-nums">{c.penalty ? c.penalty.toFixed(1) : ""}</TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </div>
      )}
    </Section>
  );
}

function Fixed({ rows }: { rows: Report["fixed"] }) {
  return (
    <Section title="Fixed since the last scan" description="Failures the previous scan found that this one didn’t.">
      {rows.length === 0 ? (
        <Empty>Nothing from the last scan has gone yet.</Empty>
      ) : (
        <ul className="grid gap-1.5 text-sm">
          {rows.map((r) => (
            <li key={r.fingerprint} className="flex flex-wrap items-center gap-2">
              <span className="text-good" aria-hidden>
                ●
              </span>
              <span>{r.help}</span>
              <Code className="text-xs">{trimUrl(r.selector, 60)}</Code>
              <span className="text-muted-foreground">
                {r.criteria.join(", ")} · was on {r.pages} {r.pages === 1 ? "page" : "pages"}
              </span>
            </li>
          ))}
        </ul>
      )}
    </Section>
  );
}

function PagesScanned({ rows }: { rows: Report["pageRows"] }) {
  const [open, setOpen] = useState(false);
  const errors = rows.filter((r) => r.error).length;
  return (
    <Section
      title="Pages scanned"
      description={`${rows.length} page scans${errors ? `, ${errors} of which couldn’t load the page` : ""}.`}
      action={
        <Button variant="outline" size="sm" aria-expanded={open} onClick={() => setOpen(!open)}>
          {open ? "Hide pages" : "Show pages"}
        </Button>
      }
    >
      {open && (
        <div className="overflow-x-auto">
          <Table>
            <caption className="sr-only">Each page and viewport scanned</caption>
            <TableHeader>
              <TableRow>
                <TableHead>Page</TableHead>
                <TableHead>Type</TableHead>
                <TableHead>Viewport</TableHead>
                <TableHead className="text-right">Failing rules</TableHead>
                <TableHead className="text-right">To check</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {rows.map((r) => (
                <TableRow key={`${r.url}-${r.device}`}>
                  <TableCell className="whitespace-normal">
                    <a href={r.url} target="_blank" rel="noreferrer" className="break-all text-primary hover:underline">
                      {trimUrl(r.path || r.url, 70)}
                    </a>
                    {r.error && <div className="text-xs text-poor">{r.error}</div>}
                  </TableCell>
                  <TableCell>{r.page_type}</TableCell>
                  <TableCell>{r.device}</TableCell>
                  <TableCell className="text-right tabular-nums">{r.error ? "" : r.violations}</TableCell>
                  <TableCell className="text-right tabular-nums">{r.error ? "" : r.incomplete}</TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </div>
      )}
    </Section>
  );
}

function History({ history, scans, report, targets, target }: Props & { report: Report }) {
  if (scans.length < 2) return null;
  const label = targets.find((t) => t.key === target)?.label ?? target;
  const byId = new Map(history.map((h) => [h.id, h]));
  return (
    <Section title="Earlier scans" description={`Grades at ${label}, your target. Open one to see its report.`}>
      <div className="overflow-x-auto">
        <Table>
          <caption className="sr-only">Earlier accessibility scans</caption>
          <TableHeader>
            <TableRow>
              <TableHead>Scan</TableHead>
              <TableHead>Result</TableHead>
              <TableHead className="text-right">Pages</TableHead>
              <TableHead className="text-right">Grade</TableHead>
              <TableHead className="text-right">Failing criteria</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {scans.map((s) => {
              const h = byId.get(s.id);
              return (
                <TableRow key={s.id} aria-current={s.id === report.id ? "true" : undefined} className={s.id === report.id ? "bg-muted/50" : undefined}>
                  <TableCell>
                    <AppLink href={s.href} className="text-primary hover:underline">
                      {s.at}
                    </AppLink>
                    {s.id === report.id && <span className="ml-2 text-xs text-muted-foreground">(shown)</span>}
                  </TableCell>
                  <TableCell>
                    <StatusPill status={s.status} />
                  </TableCell>
                  <TableCell className="text-right tabular-nums">{s.pages ?? ""}</TableCell>
                  <TableCell className="text-right">{h ? <><GradeLetter grade={h.grade} /> <span className="text-xs text-muted-foreground tabular-nums">{h.score}</span></> : ""}</TableCell>
                  <TableCell className="text-right tabular-nums">{h?.failing ?? ""}</TableCell>
                </TableRow>
              );
            })}
          </TableBody>
        </Table>
      </div>
    </Section>
  );
}

function Setup(props: Props) {
  const { setup, urls } = props;
  return (
    <>
      {urls.import && <ImportForm setup={setup} url={urls.import} clearUrl={urls.clear} previewUrl={urls.preview} />}
      {urls.settings && <Settings {...props} url={urls.settings} />}
    </>
  );
}

function ImportForm({ setup, url, clearUrl, previewUrl }: { setup: Props["setup"]; url: string; clearUrl: string | null; previewUrl: string | null }) {
  const [how, setHow] = useState<"sitemap" | "file" | "text">("sitemap");
  const form = useForm<{ sitemap_url: string; file: File | null; text: string; mode: "replace" | "add" }>({
    sitemap_url: `${setup.origin.replace(/\/$/, "")}/sitemap.xml`,
    file: null,
    text: "",
    mode: "replace",
  });
  const [preview, setPreview] = useState<{ pages: number; types: number; bySource: Record<string, number> } | null>(null);
  const loadPreview = async () => {
    if (!previewUrl) return;
    const res = await fetch(previewUrl, { headers: { Accept: "application/json" }, credentials: "same-origin" });
    if (res.ok) setPreview(await res.json());
  };

  return (
    <Section
      id="pages-to-scan"
      title="Pages to scan"
      description={
        <>
          Scans always include your lab test pages and the busiest pages from real traffic. Add more from a sitemap, a CSV (a column named url, or the first web address on each
          row) or a plain list. Only pages on {setup.origin.replace(/^https?:\/\//, "")} or a staging host are kept, up to {setup.maxUrls.toLocaleString()}.
        </>
      }
    >
      <div className="grid gap-4">
        <p className="text-sm">
          {setup.urls === 0 ? "No imported pages." : setup.urls === 1 ? "1 imported page." : `${setup.urls.toLocaleString()} imported pages.`}{" "}
          {previewUrl && (
            <Button variant="link" size="sm" className="h-auto p-0" onClick={loadPreview}>
              How many pages will the next scan cover?
            </Button>
          )}
        </p>
        {preview && (
          <p className="text-sm text-muted-foreground" role="status">
            Next scan: {preview.pages} pages across {preview.types} page types ({Object.entries(preview.bySource).map(([k, v]) => `${v} from ${k === "lab" ? "lab tests" : k === "traffic" ? "traffic" : "imports"}`).join(", ")}),
            each at desktop and mobile. Large lists are sampled per page type: see Settings.
          </p>
        )}
        {setup.urlSample.length > 0 && (
          <details className="text-sm">
            <summary className="cursor-pointer text-muted-foreground">First {setup.urlSample.length} imported pages</summary>
            <ul className="mt-2 grid gap-0.5 font-mono text-xs">
              {setup.urlSample.map((u) => (
                <li key={u} className="break-all">
                  {u}
                </li>
              ))}
            </ul>
          </details>
        )}
        <form
          className="grid gap-4"
          onSubmit={(e) => {
            e.preventDefault();
            form.transform((d) => ({ mode: d.mode, ...(how === "sitemap" ? { sitemap_url: d.sitemap_url } : how === "file" ? { file: d.file } : { text: d.text }) }));
            form.post(url, { preserveScroll: true, forceFormData: how === "file", onSuccess: () => form.reset("file", "text") });
          }}
        >
          <fieldset className="grid gap-2">
            <legend className="mb-1 text-sm font-medium">Import from</legend>
            <div className="flex flex-wrap gap-4 text-sm">
              {(
                [
                  ["sitemap", "Sitemap address"],
                  ["file", "File (XML, CSV or text)"],
                  ["text", "Paste a list"],
                ] as const
              ).map(([k, label]) => (
                <label key={k} className="flex items-center gap-2">
                  <input type="radio" name="how" value={k} checked={how === k} onChange={() => setHow(k)} className="accent-primary" />
                  {label}
                </label>
              ))}
            </div>
          </fieldset>
          {how === "sitemap" && (
            <Field label="Sitemap address" htmlFor="imp-sitemap" error={form.errors.sitemap_url} hint="A sitemap index is followed, up to 25 sitemaps.">
              <Input id="imp-sitemap" type="url" value={form.data.sitemap_url} onChange={(e) => form.setData("sitemap_url", e.target.value)} />
            </Field>
          )}
          {how === "file" && (
            <Field label="File" htmlFor="imp-file" error={form.errors.file} hint="sitemap.xml (or .xml.gz), a .csv export from a crawler, or a .txt with one address per line. Up to 20 MB.">
              <Input id="imp-file" type="file" accept=".xml,.gz,.csv,.txt,text/xml,text/csv,text/plain" onChange={(e) => form.setData("file", e.target.files?.[0] ?? null)} />
            </Field>
          )}
          {how === "text" && (
            <Field label="Web addresses" htmlFor="imp-text" error={form.errors.text} hint="One per line. Pasted CSV works too.">
              <Textarea id="imp-text" rows={6} value={form.data.text} placeholder={`${setup.origin}/\n${setup.origin}/about`} onChange={(e) => form.setData("text", e.target.value)} />
            </Field>
          )}
          <fieldset className="flex flex-wrap gap-4 text-sm">
            <legend className="sr-only">Replace or add</legend>
            <label className="flex items-center gap-2">
              <input type="radio" name="mode" checked={form.data.mode === "replace"} onChange={() => form.setData("mode", "replace")} className="accent-primary" />
              Replace the imported pages
            </label>
            <label className="flex items-center gap-2">
              <input type="radio" name="mode" checked={form.data.mode === "add"} onChange={() => form.setData("mode", "add")} className="accent-primary" />
              Add to them
            </label>
          </fieldset>
          <div className="flex flex-wrap items-center gap-3">
            <Button type="submit" disabled={form.processing}>
              {form.processing ? "Importing…" : "Import pages"}
            </Button>
            {clearUrl && setup.urls > 0 && (
              <ConfirmAction url={clearUrl} method="delete" title="Remove imported pages?" description="Scans will go back to lab test pages and pages from real traffic." confirm="Remove">
                Remove imported pages
              </ConfirmAction>
            )}
          </div>
        </form>
      </div>
    </Section>
  );
}

function Settings({ target, targets, siteLaws, allLaws, setup, url }: Props & { url: string }) {
  const form = useForm({ target, laws: siteLaws, sample: setup.sample, weekly: setup.weekly });
  const toggleLaw = (id: string, on: boolean) => form.setData("laws", on ? [...form.data.laws, id] : form.data.laws.filter((l) => l !== id));
  return (
    <Section title="Accessibility settings" description="What the headline grade is measured against, which laws to show, and how many pages each scan covers.">
      <form
        className="grid gap-5"
        onSubmit={(e) => {
          e.preventDefault();
          form.put(url, { preserveScroll: true });
        }}
      >
        <div className="grid gap-4 sm:grid-cols-2">
          <Field label="Your target" htmlFor="set-target" error={form.errors.target} hint="The WCAG version and level your developers are working to. The other grades are still shown.">
            <NativeSelect id="set-target" value={form.data.target} onChange={(e) => form.setData("target", e.target.value)}>
              {targets.map((t) => (
                <option key={t.key} value={t.key}>
                  {t.label}
                </option>
              ))}
            </NativeSelect>
          </Field>
          <Field
            label="Pages per page type"
            htmlFor="set-sample"
            error={form.errors.sample}
            hint={`Pages of one type usually share a template and the same problems, so a few of each covers most of it. Lab test pages are always included. At most ${setup.maxPages} pages a scan.`}
          >
            <NativeSelect id="set-sample" value={form.data.sample} onChange={(e) => form.setData("sample", Number(e.target.value))}>
              {setup.sampleChoices.map((n) => (
                <option key={n} value={n}>
                  {n === 0 ? `All (up to ${setup.maxPages})` : n}
                </option>
              ))}
            </NativeSelect>
          </Field>
        </div>
        <fieldset className="grid gap-2">
          <legend className="mb-1 flex items-center gap-1 text-sm font-medium">
            Laws to check against
            <InfoTip label="About laws">Leave all unticked to grade against WCAG 2.2 AA only. The rules come from each law’s published standard; dates marked “to be confirmed” may change.</InfoTip>
          </legend>
          <div className="grid gap-2 sm:grid-cols-2">
            {allLaws.map((l) => (
              <CheckField key={l.id} id={`law-${l.id}`} checked={form.data.laws.includes(l.id)} onChange={(v) => toggleLaw(l.id, v)}>
                {l.name} <span className="text-muted-foreground">({l.jurisdiction})</span>
              </CheckField>
            ))}
          </div>
          {form.errors.laws && (
            <p role="alert" className="text-xs text-destructive">
              {form.errors.laws}
            </p>
          )}
        </fieldset>
        <CheckField id="set-weekly" checked={form.data.weekly} onChange={(v) => form.setData("weekly", v)} hint="Scans run after lab tests, so they don’t hold them up.">
          Scan every week
        </CheckField>
        <div>
          <Button type="submit" disabled={form.processing}>
            Save accessibility settings
          </Button>
        </div>
      </form>
    </Section>
  );
}

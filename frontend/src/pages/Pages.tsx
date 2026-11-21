import { useState } from "react";
import { Search } from "lucide-react";
import { AppShell } from "@/layouts/AppShell";
import { Code, Empty, Section } from "@/components/kit";
import { RatingBar, RatingPill } from "@/components/rating";
import { LinkRow, RowLink, Views } from "@/components/tables";
import { Input } from "@/components/ui/input";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { LABELS, isLow, num, rating, split, value } from "@/lib/fmt";
import { withFilters } from "@/lib/filters";
import type { Row, ShellProps } from "@/lib/types";

const COLS = ["lcp", "inp", "cls", "ttfb"] as const;

export default function Pages(props: ShellProps & { pages: Row[] }) {
  const { pages, thresholds, filters, routes } = props;
  const [q, setQ] = useState("");
  const shown = q ? pages.filter((p) => `${p.path} ${p.template}`.toLowerCase().includes(q.toLowerCase())) : pages;

  return (
    <AppShell shell={props} title="Pages" intro="Every URL that real visitors loaded, busiest first. Click a page to filter the whole dashboard to it.">
      <Section>
        <div className="relative mb-3 max-w-md">
          <Search className="pointer-events-none absolute top-2.5 left-2.5 size-4 text-muted-foreground" aria-hidden />
          <Input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder="Filter by URL or page type…" className="pl-8" aria-label="Filter pages" />
        </div>
        {pages.length === 0 ? (
          <Empty>No page views in this range.</Empty>
        ) : (
          <div className="overflow-x-auto">
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Page</TableHead>
                  <TableHead>Page type</TableHead>
                  <TableHead className="text-right">Views</TableHead>
                  {COLS.map((m) => (
                    <TableHead key={m} className="text-right">
                      {LABELS[m]}
                    </TableHead>
                  ))}
                  <TableHead className="min-w-36">LCP rating split</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {shown.map((p) => {
                  const href = withFilters(routes.overview, filters, { path: String(p.path) });
                  const s = split(p, "lcp");
                  return (
                    <LinkRow key={String(p.path)} href={href}>
                      <TableCell className="max-w-80 truncate" title={String(p.path)}>
                        <RowLink href={href}>
                          <Code>{String(p.path)}</Code>
                        </RowLink>
                      </TableCell>
                      <TableCell className="whitespace-nowrap">{p.template}</TableCell>
                      <TableCell className="text-right tabular-nums">
                        <Views row={p} />
                      </TableCell>
                      {COLS.map((m) => (
                        <TableCell key={m} className="text-right">
                          <RatingPill rating={rating(thresholds, m, p[m])} muted={isLow(p[`${m}_n`] ?? p.views)}>
                            {value(m, p[m])}
                          </RatingPill>
                        </TableCell>
                      ))}
                      <TableCell>
                        <div className="flex items-center gap-2">
                          <RatingBar good={s.good} ni={s.ni} poor={s.poor} className="min-w-20" />
                          <span className="text-xs whitespace-nowrap text-muted-foreground tabular-nums">
                            {num(p.lcp_n) ? `${Math.round((100 * num(p.lcp_poor)) / num(p.lcp_n))}%` : "–"} poor
                          </span>
                        </div>
                      </TableCell>
                    </LinkRow>
                  );
                })}
                {shown.length === 0 && (
                  <TableRow>
                    <TableCell colSpan={8} className="py-6 text-center text-muted-foreground">
                      No pages match “{q}”.
                    </TableCell>
                  </TableRow>
                )}
              </TableBody>
            </Table>
          </div>
        )}
      </Section>
    </AppShell>
  );
}

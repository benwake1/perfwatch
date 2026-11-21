import { Plus, TriangleAlert } from "lucide-react";
import { PlainShell } from "@/layouts/PlainShell";
import { AppLink } from "@/components/app-link";
import { ErrorBox } from "@/components/flash";
import { Empty, Section } from "@/components/kit";
import { RatingPill } from "@/components/rating";
import { LinkRow, Views } from "@/components/tables";
import { Button } from "@/components/ui/button";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { CORE, LABELS, rating, value, type Thresholds } from "@/lib/fmt";
import type { Row } from "@/lib/types";

type Props = {
  sites: { id: number; name: string; origin: string; href: string; summary: Row | null; notices: number }[];
  error: string | null;
  createUrl: string | null;
  thresholds: Thresholds;
};

const VERDICT = { good: "Passing", poor: "Failing", none: "Not enough data" } as const;

export default function Sites({ sites, error, createUrl, thresholds }: Props) {
  return (
    <PlainShell
      section="sites"
      title="Sites"
      intro="Mobile p75 over the last 7 days from real users."
      actions={
        createUrl && (
          <Button asChild>
            <AppLink href={createUrl}>
              <Plus /> Add a site
            </AppLink>
          </Button>
        )
      }
    >
      {error && <ErrorBox errors={[`Can't reach ClickHouse: ${error}`]} />}
      <Section>
        {sites.length === 0 ? (
          <Empty>
            No sites yet.{" "}
            {createUrl ? (
              <>
                <AppLink className="text-primary hover:underline" href={createUrl}>
                  Add your first site
                </AppLink>{" "}
                to get a snippet for its pages.
              </>
            ) : (
              "An admin needs to add one."
            )}
          </Empty>
        ) : (
          <div className="overflow-x-auto">
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Site</TableHead>
                  <TableHead className="text-right">Page views</TableHead>
                  {CORE.map((m) => (
                    <TableHead key={m} className="text-right">
                      {LABELS[m]}
                    </TableHead>
                  ))}
                  <TableHead>Core Web Vitals</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {sites.map((site) => {
                  const s = site.summary ?? {};
                  const ratings = CORE.map((m) => rating(thresholds, m, s[m]));
                  const verdict = ratings.includes("none") ? "none" : ratings.every((r) => r === "good") ? "good" : "poor";
                  return (
                    <LinkRow key={site.id} href={site.href}>
                      <TableCell>
                        <AppLink href={site.href} className="font-medium hover:underline">
                          {site.name}
                        </AppLink>
                        <div className="font-mono text-xs text-muted-foreground">{site.origin}</div>
                        {site.notices > 0 && (
                          <span className="mt-1 inline-flex items-center gap-1 rounded-full bg-ni/10 px-2 py-0.5 text-xs font-medium text-ni ring-1 ring-ni/30">
                            <TriangleAlert className="size-3" aria-hidden />
                            {site.notices} to look at
                          </span>
                        )}
                      </TableCell>
                      <TableCell className="text-right tabular-nums">
                        <Views row={s} />
                      </TableCell>
                      {CORE.map((m) => (
                        <TableCell key={m} className="text-right">
                          <RatingPill rating={rating(thresholds, m, s[m])}>
                            {value(m, s[m])}
                          </RatingPill>
                        </TableCell>
                      ))}
                      <TableCell>
                        <RatingPill rating={verdict}>
                          {VERDICT[verdict]}
                        </RatingPill>
                      </TableCell>
                    </LinkRow>
                  );
                })}
              </TableBody>
            </Table>
          </div>
        )}
      </Section>
    </PlainShell>
  );
}

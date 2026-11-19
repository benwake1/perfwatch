import { AppShell } from "@/layouts/AppShell";
import { Change, CHANGE_HINT } from "@/components/change";
import { Empty, Hint, Section } from "@/components/kit";
import { LinkRow, RowLink } from "@/components/tables";
import { AppLink } from "@/components/app-link";
import { Card } from "@/components/ui/card";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { ALL, LABELS, NAMES, int, num } from "@/lib/fmt";
import type { Row, ShellProps } from "@/lib/types";
import { KindTag } from "./Releases";

type Props = ShellProps & {
  deploy: { release: string; note: string | null; kind: string; at: string };
  total: { before: Row; after: Row; window: { before_h: number; after_h: number } };
  types: { type: string; before: Row; after: Row; href: string }[];
  spanUrl: string;
};

export default function Release(props: Props) {
  const { deploy, total, types, thresholds, routes, spanUrl } = props;
  const w = total.window;
  const link = "text-primary underline-offset-4 hover:underline";
  return (
    <AppShell
      shell={props}
      title={deploy.release}
      intro={
        <>
          <KindTag kind={deploy.kind} /> {deploy.at} UTC.{deploy.note ? ` ${deploy.note}.` : ""} Comparing {+w.before_h} hours before with {+w.after_h} hours after, all
          visitors.{" "}
          <AppLink className={link} href={routes.releases}>
            All releases &amp; notes
          </AppLink>{" "}
          ·{" "}
          <AppLink className={link} href={spanUrl}>
            See these hours on the overview
          </AppLink>
        </>
      }
    >
      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
        {ALL.map((m) => (
          <Card key={m} className="gap-2 px-4 py-4">
            <div className="text-xs text-muted-foreground">
              <span className="font-semibold text-foreground">{LABELS[m]}</span> · {NAMES[m]}
            </div>
            <Change m={m} before={total.before} after={total.after} thresholds={thresholds} />
            <div className="text-xs text-muted-foreground tabular-nums">
              {int(num(total.before[`${m}_n`]))} → {int(num(total.after[`${m}_n`]))} measurements
            </div>
          </Card>
        ))}
      </div>

      <Section title="By page type" description="Where the change landed. Click a row to see that page type around this time.">
        {types.length === 0 ? (
          <Empty>No page views either side of this marker.</Empty>
        ) : (
          <>
            <div className="overflow-x-auto">
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>Page type</TableHead>
                    <TableHead className="text-right">Views before → after</TableHead>
                    {(["lcp", "inp", "cls"] as const).map((m) => (
                      <TableHead key={m}>{LABELS[m]} p75</TableHead>
                    ))}
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {types.map((t) => (
                    <LinkRow key={t.type} href={t.href}>
                      <TableCell className="font-medium">
                        <RowLink href={t.href}>{t.type}</RowLink>
                      </TableCell>
                      <TableCell className="text-right tabular-nums">
                        {int(num(t.before.views))} → {int(num(t.after.views))}
                      </TableCell>
                      {(["lcp", "inp", "cls"] as const).map((m) => (
                        <TableCell key={m}>
                          <Change m={m} before={t.before} after={t.after} thresholds={thresholds} />
                        </TableCell>
                      ))}
                    </LinkRow>
                  ))}
                </TableBody>
              </Table>
            </div>
            <Hint className="mt-3">{CHANGE_HINT}</Hint>
          </>
        )}
      </Section>
    </AppShell>
  );
}

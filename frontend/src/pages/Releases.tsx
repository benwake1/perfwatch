import { useForm } from "@inertiajs/react";
import { AppShell } from "@/layouts/AppShell";
import { Change, CHANGE_HINT } from "@/components/change";
import { ConfirmAction, Empty, Field, Hint, Section } from "@/components/kit";
import { LinkRow, RowLink } from "@/components/tables";
import { AppLink } from "@/components/app-link";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { LABELS, int, num } from "@/lib/fmt";
import type { Row, ShellProps } from "@/lib/types";
import { buttonVariants } from "@/components/ui/button";
import { cn } from "@/lib/utils";

type Compare = { before: Row; after: Row; window: { before_h: number; after_h: number } };
type MarkerRow = { id: number; at: string; kind: string; release: string; note: string | null; user: string | null; compare: Compare | null; href: string; destroyUrl: string | null };

export function KindTag({ kind }: { kind: string }) {
  const note = kind === "note";
  return (
    <span
      className={cn(
        "inline-flex items-center rounded-full px-2 py-0.5 text-[0.7rem] font-medium whitespace-nowrap",
        note ? "border border-dashed border-muted-foreground/60 text-muted-foreground" : "bg-foreground text-background",
      )}
    >
      {note ? "✎ note" : "release"}
    </span>
  );
}

export default function Releases(props: ShellProps & { markers: MarkerRow[]; noteUrl: string | null; now: string }) {
  const { markers, noteUrl, thresholds, routes } = props;
  return (
    <AppShell
      shell={props}
      title="Releases & notes"
      intro="What changed, and how real visitors' experience moved. Each marker compares up to 24 hours before it with up to 24 hours after, stopping at the marker next to it so two changes don't blur together. Releases come from your deploy pipeline; notes are added by hand."
    >
      {noteUrl && <NoteForm url={noteUrl} now={props.now} />}

      <Section title="Last 90 days">
        {markers.length === 0 ? (
          <Empty>
            No releases or notes yet.
            {noteUrl && (
              <>
                {" "}
                Add a note above, or send releases from your deploy pipeline (see{" "}
                <AppLink className="text-primary hover:underline" href={routes.install}>
                  Install
                </AppLink>
                ).
              </>
            )}
          </Empty>
        ) : (
          <>
            <div className="overflow-x-auto">
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>When (UTC)</TableHead>
                    <TableHead>Marker</TableHead>
                    <TableHead className="text-right">Views before → after</TableHead>
                    {(["lcp", "inp", "cls"] as const).map((m) => (
                      <TableHead key={m}>{LABELS[m]} p75</TableHead>
                    ))}
                    <TableHead />
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {markers.map((d) => (
                    <LinkRow key={d.id} href={d.href}>
                      <TableCell className="whitespace-nowrap tabular-nums">{d.at}</TableCell>
                      <TableCell className="min-w-48">
                        <div className="flex flex-wrap items-center gap-2">
                          <KindTag kind={d.kind} />
                          <RowLink href={d.href}>
                            <span className="font-medium">{d.release}</span>
                          </RowLink>
                        </div>
                        {d.note && <div className="mt-0.5 text-xs text-muted-foreground">{d.note}</div>}
                        {d.user && <div className="text-xs text-muted-foreground">by {d.user}</div>}
                      </TableCell>
                      {d.compare ? (
                        <>
                          <TableCell className="text-right whitespace-nowrap tabular-nums">
                            {int(num(d.compare.before.views))} → {int(num(d.compare.after.views))}
                            <div className="text-xs text-muted-foreground">
                              {+d.compare.window.before_h} h → {+d.compare.window.after_h} h
                            </div>
                          </TableCell>
                          {(["lcp", "inp", "cls"] as const).map((m) => (
                            <TableCell key={m}>
                              <Change m={m} before={d.compare!.before} after={d.compare!.after} thresholds={thresholds} />
                            </TableCell>
                          ))}
                        </>
                      ) : (
                        <TableCell colSpan={4} className="text-right text-xs text-muted-foreground">
                          Older than the latest 25: open it to compare
                        </TableCell>
                      )}
                      <TableCell>
                        <div className="flex justify-end gap-1">
                          <AppLink href={d.href} className={buttonVariants({ variant: "outline", size: "sm" })}>
                            Compare
                          </AppLink>
                          {d.destroyUrl && (
                            <ConfirmAction url={d.destroyUrl} title={`Remove this ${d.kind === "note" ? "note" : "release marker"}?`} description={`“${d.release}” disappears from every chart.`}>
                              Remove
                            </ConfirmAction>
                          )}
                        </div>
                      </TableCell>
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

function NoteForm({ url, now }: { url: string; now: string }) {
  const form = useForm({ release: "", note: "", at: now });
  return (
    <Section title="Add a note" description="Mark something that isn't a code release, like a CDN change, a marketing campaign or a third-party outage. Notes show on every time chart.">
      <form
        className="grid items-end gap-3 sm:grid-cols-2 lg:grid-cols-[1fr_1.5fr_auto_auto]"
        onSubmit={(e) => {
          e.preventDefault();
          form.post(url, { preserveScroll: true, onSuccess: () => form.reset("release", "note") });
        }}
      >
        <Field label="Note" htmlFor="n-release" error={form.errors.release}>
          <Input id="n-release" required maxLength={100} placeholder="Switched CDN" value={form.data.release} onChange={(e) => form.setData("release", e.target.value)} />
        </Field>
        <Field label="Details" htmlFor="n-note" error={form.errors.note}>
          <Input id="n-note" maxLength={255} placeholder="Optional" value={form.data.note} onChange={(e) => form.setData("note", e.target.value)} />
        </Field>
        <Field label="When (UTC)" htmlFor="n-at" error={form.errors.at}>
          <Input id="n-at" type="datetime-local" value={form.data.at} onChange={(e) => form.setData("at", e.target.value)} />
        </Field>
        <Button type="submit" disabled={form.processing}>
          Add note
        </Button>
      </form>
    </Section>
  );
}

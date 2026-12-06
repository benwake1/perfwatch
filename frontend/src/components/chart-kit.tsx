import { useState, type ReactNode } from "react";
import { router } from "@inertiajs/react";
import { ReferenceLine } from "recharts";
import { Download, Table2 } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { filterQuery } from "@/lib/filters";
import type { FilterProps, Marker } from "@/lib/types";

export type Column<T> = { label: string; get: (row: T) => string | number | null | undefined; num?: boolean };

/** Chart with a Table view and a CSV download, so every number is reachable without the picture. */
export function ChartFrame<T>({
  rows,
  columns,
  filename,
  hint,
  children,
}: {
  rows: T[];
  columns: Column<T>[];
  filename: string;
  hint?: ReactNode;
  children: ReactNode;
}) {
  const [table, setTable] = useState(false);
  const csv = () => {
    const esc = (v: unknown) => {
      const s = v == null ? "" : String(v);
      return /[",\n]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s;
    };
    const lines = [
      columns.map((c) => esc(c.label)).join(","),
      ...rows.map((r) => columns.map((c) => esc(c.get(r))).join(",")),
    ];
    const a = Object.assign(document.createElement("a"), {
      href: URL.createObjectURL(new Blob([lines.join("\n")], { type: "text/csv" })),
      download: `${filename}.csv`,
    });
    a.click();
    URL.revokeObjectURL(a.href);
  };

  return (
    <div className="flex min-w-0 flex-col gap-2">
      <div className="flex items-center gap-1">
        {hint && <span className="mr-auto text-xs text-muted-foreground">{hint}</span>}
        <Button
          variant="ghost"
          size="sm"
          className="ml-auto h-7 text-xs"
          onClick={() => setTable(!table)}
          aria-pressed={table}
        >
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
                {columns.map((c) => (
                  <TableHead key={c.label} className={c.num ? "text-right" : undefined}>
                    {c.label}
                  </TableHead>
                ))}
              </TableRow>
            </TableHeader>
            <TableBody>
              {rows.map((r, i) => (
                <TableRow key={i}>
                  {columns.map((c) => (
                    <TableCell key={c.label} className={c.num ? "text-right tabular-nums" : "tabular-nums"}>
                      {c.get(r) ?? "–"}
                    </TableCell>
                  ))}
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </div>
      ) : (
        children
      )}
    </div>
  );
}

/** Release (solid) and note (dashed, ✎) markers. Call as a function inside a chart so Recharts sees the lines. */
export function markerLines(markers: Marker[], times: string[]) {
  // A marker sits on the slot it falls in; on a category axis it must match a label exactly.
  return markers.map((d, i) => {
    let x = d.t;
    if (!times.includes(x)) x = [...times].reverse().find((t) => t <= d.t) ?? "";
    if (!x) return null;
    return (
      <ReferenceLine
        key={`mk${i}`}
        x={x}
        stroke={d.kind === "note" ? "var(--muted-foreground)" : "var(--foreground)"}
        strokeOpacity={0.55}
        strokeDasharray={d.kind === "note" ? "4 3" : undefined}
        label={{
          value: d.kind === "note" ? `✎ ${d.release}` : d.release,
          position: "insideTopLeft",
          fill: "var(--muted-foreground)",
          fontSize: 10,
        }}
      />
    );
  });
}

/** Click a time slot to zoom the whole page into it (only when slots are wider than 5 minutes). */
export function useDrill(filters: FilterProps, path: string) {
  const drillable = filters.bucketMinutes > 5;
  const drill = (t: string | undefined) => {
    if (!drillable || !t) return;
    const from = new Date(`${t.length > 10 ? t.replace(" ", "T") : `${t}T00:00`}:00Z`);
    if (Number.isNaN(from.getTime())) return;
    const to = new Date(from.getTime() + filters.bucketMinutes * 60000);
    const iso = (d: Date) => d.toISOString().slice(0, 16);
    router.get(path, filterQuery(filters, { from: iso(from), to: iso(to) }), { preserveScroll: true });
  };
  return { drillable, drill };
}

/**
 * SVG patterns so "needs improvement" (diagonal) and "poor" (cross-hatch) read without colour.
 * Put inside a chart; fill bars with url(#<prefix>-ni) etc.
 */
export function RatingPatterns({ prefix }: { prefix: string }) {
  return (
    <defs>
      <pattern id={`${prefix}-ni`} width="6" height="6" patternUnits="userSpaceOnUse" patternTransform="rotate(45)">
        <rect width="6" height="6" fill="var(--ni)" />
        <line x1="0" y1="0" x2="0" y2="6" stroke="var(--card)" strokeOpacity="0.45" strokeWidth="2" />
      </pattern>
      <pattern id={`${prefix}-poor`} width="6" height="6" patternUnits="userSpaceOnUse" patternTransform="rotate(45)">
        <rect width="6" height="6" fill="var(--poor)" />
        <line x1="0" y1="0" x2="0" y2="6" stroke="var(--card)" strokeOpacity="0.45" strokeWidth="1.5" />
        <line x1="0" y1="3" x2="6" y2="3" stroke="var(--card)" strokeOpacity="0.45" strokeWidth="1.5" />
      </pattern>
    </defs>
  );
}

export const ratingFill = (prefix: string, r: string) =>
  r === "good"
    ? "var(--good)"
    : r === "ni"
      ? `url(#${prefix}-ni)`
      : r === "poor"
        ? `url(#${prefix}-poor)`
        : "var(--muted)";

/** Tooltip box used by the custom tooltips. */
export function TipBox({ title, children }: { title: ReactNode; children: ReactNode }) {
  return (
    <div className="min-w-44 rounded-lg border bg-popover/95 px-3 py-2 text-xs text-popover-foreground shadow-lg backdrop-blur">
      <div className="mb-1.5 font-medium">{title}</div>
      <div className="grid gap-1">{children}</div>
    </div>
  );
}

export function TipRow({
  swatch,
  label,
  value,
  dashed,
}: {
  swatch?: string;
  label: ReactNode;
  value: ReactNode;
  dashed?: boolean;
}) {
  return (
    <div className="flex items-center gap-2">
      {swatch && (
        <span
          className="h-2.5 w-2.5 shrink-0 rounded-[3px]"
          style={dashed ? { border: `1.5px dashed ${swatch}` } : { background: swatch }}
        />
      )}
      <span className="text-muted-foreground">{label}</span>
      <span className="ml-auto pl-3 font-medium tabular-nums">{value}</span>
    </div>
  );
}

/** Same four colours the old dashboard used for phases: grey, blue, purple, amber. */
export const PHASE_COLOURS = ["var(--muted-foreground)", "var(--s-lcp)", "#8b74d6", "var(--s-fcp)"];

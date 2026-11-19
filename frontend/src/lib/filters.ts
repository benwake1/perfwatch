import type { FilterProps, Routes } from "./types";

type Changes = Record<string, string | null | undefined>;

/** The query string for the current filters with some changed, mirroring Filters::query() on the server. */
export function filterQuery(f: FilterProps, changes: Changes = {}): Record<string, string> {
  const q: Record<string, string> = { range: f.range, ...f.active };
  if (f.window) Object.assign(q, f.window);
  // Picking a preset range leaves a clicked-in window.
  if ("range" in changes) {
    delete q.from;
    delete q.to;
  }
  for (const [k, v] of Object.entries(changes)) {
    if (v == null || v === "") delete q[k];
    else q[k] = v;
  }
  if ((q.range ?? f.defaultRange) === f.defaultRange) delete q.range;
  return q;
}

export function withFilters(path: string, f: FilterProps, changes: Changes = {}): string {
  const qs = new URLSearchParams(filterQuery(f, changes)).toString();
  return qs ? `${path}?${qs}` : path;
}

export const metricPath = (routes: Routes, m: string) => routes.metric.replace("__m__", m);

export type Metric = "lcp" | "inp" | "cls" | "fcp" | "ttfb";
export type Rating = "good" | "ni" | "poor" | "none";

/** A ClickHouse row: counts arrive as strings (UInt64), p75s as numbers or null. */
export type Row = Record<string, string | number | null | undefined>;

export type FilterProps = {
  range: string;
  defaultRange: string;
  label: string;
  ranges: { value: string; label: string }[];
  window: { from: string; to: string } | null;
  active: Record<string, string>;
  labels: Record<string, string>;
  options: Record<string, string[]>;
  bucketMinutes: number;
};

export type Marker = { t: string; release: string; kind: "release" | "note" | string };

export type Routes = {
  overview: string;
  metric: string;
  pages: string;
  third: string;
  releases: string;
  cache: string;
  conversions: string;
  errors: string;
  lab: string;
  crux: string;
  install: string;
  settings: string;
};

export type Nav = { sites: string; account: string; users: string; appSettings: string; newSite: string; logout: string };

/** Props every page inside the site shell gets. */
export type ShellProps = {
  site: { id: number; name: string };
  sites: { id: number; name: string; href: string }[];
  section: string;
  routes: Routes;
  filters: FilterProps;
  deploys: Marker[];
  thresholds: Record<string, [number, number]>;
};

/** Shared by HandleInertiaRequests on every page. */
export type SharedProps = {
  auth: { id: number; name: string; email: string; admin: boolean } | null;
  shareLink: { label: string; site: number } | null;
  flash: { status: string | null };
  nav: Nav | null;
  errors: Record<string, string>;
};

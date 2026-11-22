import { useEffect, useState, type ReactNode } from "react";
import { Head, router, usePage } from "@inertiajs/react";
import { AppLink } from "@/components/app-link";
import {
  Activity,
  BookMarked,
  Bug,
  ChevronsUpDown,
  FlaskConical,
  Gauge,
  Globe,
  HeartPulse,
  LayoutDashboard,
  LogOut,
  Moon,
  MousePointerClick,
  Move,
  Plug,
  Puzzle,
  Server,
  ScrollText,
  Settings,
  Sun,
  Timer,
  Users,
  FileText,
  Eye,
  DatabaseZap,
  ShoppingCart,
  Route,
  TestTubeDiagonal,
  ShieldCheck,
  FileChartColumn,
  CircleHelp,
  Ruler,
} from "lucide-react";
import {
  Sidebar,
  SidebarContent,
  SidebarFooter,
  SidebarGroup,
  SidebarGroupLabel,
  SidebarHeader,
  SidebarInset,
  SidebarMenu,
  SidebarMenuBadge,
  SidebarMenuButton,
  SidebarMenuItem,
  SidebarProvider,
  SidebarRail,
  SidebarTrigger,
} from "@/components/ui/sidebar";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";
import { Button } from "@/components/ui/button";
import { Separator } from "@/components/ui/separator";
import { FilterBar } from "@/components/filter-bar";
import { Flash, IngestWarning, SilenceWarning } from "@/components/flash";
import { HealthLink } from "@/components/health";
import { metricPath, withFilters } from "@/lib/filters";
import type { Nav, SharedProps, ShellProps } from "@/lib/types";

type NavItem = { key: string; label: string; href: string; icon: typeof Gauge; keepFilters?: boolean; badge?: number };

/** Pages that don't use the dashboard filters. */
const NO_FILTERS = ["install", "lab", "crux", "uptime", "releases", "settings", "checks", "experiments", "flows", "report", "help"];

export function AppShell({
  shell,
  title,
  intro,
  actions,
  children,
}: {
  shell: ShellProps;
  title: string;
  intro?: ReactNode;
  actions?: ReactNode;
  children: ReactNode;
}) {
  const { auth, shareLink, flash, nav, ingest } = usePage<SharedProps>().props;
  const { site, sites, section, routes, filters } = shell;
  const shared = !!shareLink && !auth;
  const keep = (path: string) => withFilters(path, filters);
  const path = typeof window === "undefined" ? routes.overview : window.location.pathname;

  const groups: { label?: string; items: NavItem[] }[] = [
    { items: [{ key: "overview", label: "Overview", href: keep(routes.overview), icon: LayoutDashboard, badge: shell.noticeCount }] },
    {
      label: "Core Web Vitals",
      items: [
        { key: "lcp", label: "Largest Contentful Paint", href: keep(metricPath(routes, "lcp")), icon: Eye },
        { key: "inp", label: "Interaction to Next Paint", href: keep(metricPath(routes, "inp")), icon: MousePointerClick },
        { key: "cls", label: "Cumulative Layout Shift", href: keep(metricPath(routes, "cls")), icon: Move },
      ],
    },
    {
      label: "Loading",
      items: [
        { key: "ttfb", label: "Time to First Byte", href: keep(metricPath(routes, "ttfb")), icon: Server },
        { key: "fcp", label: "First Contentful Paint", href: keep(metricPath(routes, "fcp")), icon: Timer },
      ],
    },
    {
      label: "Explore",
      items: [
        { key: "pages", label: "Pages", href: keep(routes.pages), icon: FileText },
        { key: "third", label: "Scripts & third parties", href: keep(routes.third), icon: Puzzle },
        { key: "cache", label: "Cache", href: keep(routes.cache), icon: DatabaseZap },
        { key: "custom", label: "Custom timings", href: keep(routes.custom), icon: Ruler },
        { key: "conversions", label: "Conversions", href: keep(routes.conversions), icon: ShoppingCart },
        { key: "errors", label: "Errors & console", href: keep(routes.errors), icon: Bug },
        { key: "releases", label: "Releases & review", href: keep(routes.releases), icon: BookMarked },
      ],
    },
    {
      label: "Lab & Google data",
      items: [
        { key: "lab", label: "Lab tests", href: keep(routes.lab), icon: FlaskConical },
        { key: "flows", label: "User flows", href: routes.flows, icon: Route },
        { key: "experiments", label: "Experiments", href: routes.experiments, icon: TestTubeDiagonal },
        { key: "checks", label: "Staging checks", href: routes.checks, icon: ShieldCheck },
        { key: "crux", label: "Google CrUX", href: keep(routes.crux), icon: Globe },
        { key: "uptime", label: "Uptime", href: routes.uptime, icon: HeartPulse },
      ],
    },
  ];
  if (!shared) groups[3].items.push({ key: "report", label: "Client report", href: routes.report, icon: FileChartColumn });
  const setup: NavItem[] = shared ? [] : [{ key: "install", label: "Install & status", href: routes.install, icon: Plug }];
  if (!shared && auth?.admin) setup.push({ key: "settings", label: "Site settings", href: routes.settings, icon: Settings });
  setup.push({ key: "help", label: "Help & glossary", href: routes.help, icon: CircleHelp });
  groups.push({ label: shared ? "Help" : "Setup & help", items: setup });

  return (
    <SidebarProvider>
      <Head title={`${title} · ${site.name}`} />
      <Sidebar collapsible="icon" variant="inset">
        <SidebarHeader>
          <SiteSwitcher site={site} sites={sites} shared={shared} />
        </SidebarHeader>
        <SidebarContent>
          {groups.map((g, i) => (
            <SidebarGroup key={i} className="py-1">
              {g.label && <SidebarGroupLabel>{g.label}</SidebarGroupLabel>}
              <SidebarMenu>
                {g.items.map((item) => (
                  <SidebarMenuItem key={item.key}>
                    <SidebarMenuButton asChild isActive={section === item.key} tooltip={item.label}>
                      <AppLink href={item.href}>
                        <item.icon />
                        <span>{item.label}</span>
                      </AppLink>
                    </SidebarMenuButton>
                    {!!item.badge && (
                      <SidebarMenuBadge className="bg-ni/15 text-ni" aria-label={`${item.badge} to look at`} title={`${item.badge} to look at`}>
                        {item.badge}
                      </SidebarMenuBadge>
                    )}
                  </SidebarMenuItem>
                ))}
              </SidebarMenu>
            </SidebarGroup>
          ))}
        </SidebarContent>
        <SidebarFooter>
          <HealthLink />
          {auth && nav ? (
            <UserMenu auth={auth} nav={nav} />
          ) : (
            shared && (
              <p className="px-2 py-1 text-xs text-muted-foreground group-data-[collapsible=icon]:hidden">
                Read-only view shared with you.
              </p>
            )
          )}
        </SidebarFooter>
        <SidebarRail />
      </Sidebar>

      <SidebarInset className="min-w-0">
        <header className="sticky top-0 z-10 flex h-14 shrink-0 items-center gap-2 rounded-t-xl border-b bg-background/80 px-4 backdrop-blur">
          <SidebarTrigger className="-ml-1" />
          <Separator orientation="vertical" className="mr-1 data-[orientation=vertical]:h-4" />
          <Activity className="hidden size-4 text-muted-foreground sm:block" aria-hidden />
          <span className="hidden truncate text-sm text-muted-foreground sm:inline">{site.name}</span>
          <span className="hidden text-sm text-muted-foreground sm:inline">/</span>
          <span className="text-sm font-medium">{title}</span>
          <div className="ml-auto flex items-center gap-1">
            {shared && (
              <span className="rounded-full border px-2.5 py-0.5 text-xs text-muted-foreground" title="Shared with you as a read-only link">
                Read-only
              </span>
            )}
            {section !== "help" && (
              <AppLink href={`${routes.help}#${section}`} className="inline-flex size-8 items-center justify-center rounded-md text-muted-foreground hover:bg-accent hover:text-foreground" title="Help for this page" aria-label="Help for this page">
                <CircleHelp className="size-4" />
              </AppLink>
            )}
            <ThemeToggle />
          </div>
        </header>

        <main className="flex flex-1 flex-col gap-5 p-4 md:p-6">
          <Flash status={flash?.status} />
          <IngestWarning ingest={ingest} />
          {ingest?.ok !== false && <SilenceWarning silence={shell.silence} installUrl={routes.install} />}
          <div className="flex flex-wrap items-start justify-between gap-3">
            <div className="max-w-3xl">
              <h1 className="text-2xl font-semibold tracking-tight">{title}</h1>
              {intro && <p className="mt-1 text-sm text-muted-foreground">{intro}</p>}
            </div>
            {actions}
          </div>
          {!NO_FILTERS.includes(section) && <FilterBar filters={filters} path={path} />}
          {children}
        </main>
      </SidebarInset>
    </SidebarProvider>
  );
}

function SiteSwitcher({ site, sites, shared }: { site: ShellProps["site"]; sites: ShellProps["sites"]; shared: boolean }) {
  const logo = (
    <span className="flex aspect-square size-8 items-center justify-center rounded-lg bg-primary text-primary-foreground">
      <Gauge className="size-4" />
    </span>
  );
  const text = (
    <span className="grid flex-1 text-left text-sm leading-tight">
      <span className="truncate font-semibold">{site.name}</span>
      <span className="truncate text-xs text-muted-foreground">PerfWatch</span>
    </span>
  );

  if (shared || sites.length < 2) {
    return (
      <SidebarMenu>
        <SidebarMenuItem>
          <SidebarMenuButton size="lg" asChild>
            <div>
              {logo}
              {text}
            </div>
          </SidebarMenuButton>
        </SidebarMenuItem>
      </SidebarMenu>
    );
  }
  return (
    <SidebarMenu>
      <SidebarMenuItem>
        <DropdownMenu>
          <DropdownMenuTrigger asChild>
            <SidebarMenuButton size="lg" className="data-[state=open]:bg-sidebar-accent">
              {logo}
              {text}
              <ChevronsUpDown className="ml-auto" />
            </SidebarMenuButton>
          </DropdownMenuTrigger>
          <DropdownMenuContent className="min-w-56" align="start">
            <DropdownMenuLabel className="text-xs text-muted-foreground">Sites</DropdownMenuLabel>
            {sites.map((s) => (
              <DropdownMenuItem key={s.id} onSelect={() => router.visit(s.href)}>
                {s.name}
                {s.id === site.id && <span className="ml-auto text-xs text-muted-foreground">current</span>}
              </DropdownMenuItem>
            ))}
          </DropdownMenuContent>
        </DropdownMenu>
      </SidebarMenuItem>
    </SidebarMenu>
  );
}

export function UserMenu({ auth, nav }: { auth: NonNullable<SharedProps["auth"]>; nav: Nav }) {
  const go = (href: string) => () => router.visit(href);
  return (
    <SidebarMenu>
      <SidebarMenuItem>
        <DropdownMenu>
          <DropdownMenuTrigger asChild>
            <SidebarMenuButton size="lg" className="data-[state=open]:bg-sidebar-accent">
              <span className="flex size-8 items-center justify-center rounded-lg bg-muted text-sm font-medium">
                {auth.name.slice(0, 1).toUpperCase()}
              </span>
              <span className="grid flex-1 text-left text-sm leading-tight">
                <span className="truncate font-medium">{auth.name}</span>
                <span className="truncate text-xs text-muted-foreground">{auth.email}</span>
              </span>
              <ChevronsUpDown className="ml-auto" />
            </SidebarMenuButton>
          </DropdownMenuTrigger>
          <DropdownMenuContent className="min-w-56" side="top" align="start">
            <DropdownMenuItem onSelect={go(nav.sites)}>
              <LayoutDashboard /> All sites
            </DropdownMenuItem>
            <DropdownMenuItem onSelect={go(nav.account)}>
              <Settings /> Account
            </DropdownMenuItem>
            {auth.admin && (
              <>
                <DropdownMenuItem onSelect={go(nav.users)}>
                  <Users /> Users
                </DropdownMenuItem>
                <DropdownMenuItem onSelect={go(nav.appSettings)}>
                  <Settings /> Settings
                </DropdownMenuItem>
                <DropdownMenuItem onSelect={go(nav.audit)}>
                  <ScrollText /> Audit log
                </DropdownMenuItem>
              </>
            )}
            <DropdownMenuSeparator />
            <DropdownMenuItem onSelect={() => router.post(nav.logout)}>
              <LogOut /> Sign out
            </DropdownMenuItem>
          </DropdownMenuContent>
        </DropdownMenu>
      </SidebarMenuItem>
    </SidebarMenu>
  );
}

export function ThemeToggle() {
  const [dark, setDark] = useState(() => typeof document !== "undefined" && document.documentElement.classList.contains("dark"));
  useEffect(() => {
    document.documentElement.classList.toggle("dark", dark);
    try {
      localStorage.setItem("perf-theme", dark ? "dark" : "light");
    } catch {
      /* private mode: theme just isn't remembered */
    }
  }, [dark]);
  return (
    <Button variant="ghost" size="icon" className="size-8" onClick={() => setDark(!dark)} aria-label={dark ? "Switch to light theme" : "Switch to dark theme"}>
      {dark ? <Sun /> : <Moon />}
    </Button>
  );
}

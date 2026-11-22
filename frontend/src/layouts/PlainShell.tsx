import type { ReactNode } from "react";
import { Head, usePage } from "@inertiajs/react";
import { Activity, LayoutDashboard, Plus, ScrollText, Settings, UserRound, Users } from "lucide-react";
import { AppLink } from "@/components/app-link";
import { Flash, IngestWarning } from "@/components/flash";
import { HealthLink } from "@/components/health";
import {
  Sidebar,
  SidebarContent,
  SidebarFooter,
  SidebarGroup,
  SidebarHeader,
  SidebarInset,
  SidebarMenu,
  SidebarMenuButton,
  SidebarMenuItem,
  SidebarProvider,
  SidebarRail,
  SidebarTrigger,
} from "@/components/ui/sidebar";
import { Separator } from "@/components/ui/separator";
import { ThemeToggle, UserMenu } from "@/layouts/AppShell";
import type { SharedProps } from "@/lib/types";

/** Shell for pages that belong to the whole app rather than one site: sites list, users, account, settings. */
export function PlainShell({
  title,
  intro,
  actions,
  section,
  back,
  children,
}: {
  title: string;
  intro?: ReactNode;
  actions?: ReactNode;
  section: "sites" | "new" | "users" | "account" | "settings" | "status" | "audit";
  back?: { href: string; label: string };
  children: ReactNode;
}) {
  const { auth, flash, nav, ingest } = usePage<SharedProps>().props;
  const items = nav
    ? [
        { key: "sites", label: "All sites", href: nav.sites, icon: LayoutDashboard },
        ...(auth?.admin
          ? [
              { key: "new", label: "Add a site", href: nav.newSite, icon: Plus },
              { key: "users", label: "Users", href: nav.users, icon: Users },
              { key: "settings", label: "Settings", href: nav.appSettings, icon: Settings },
              { key: "audit", label: "Audit log", href: nav.audit, icon: ScrollText },
            ]
          : []),
        { key: "account", label: "Your account", href: nav.account, icon: UserRound },
      ]
    : [];

  return (
    <SidebarProvider>
      <Head title={title} />
      <Sidebar collapsible="icon" variant="inset">
        <SidebarHeader>
          <SidebarMenu>
            <SidebarMenuItem>
              <SidebarMenuButton size="lg" asChild>
                <AppLink href={nav?.sites ?? "/"}>
                  <span className="flex size-8 items-center justify-center rounded-lg bg-primary text-primary-foreground">
                    <Activity className="size-4" />
                  </span>
                  <span className="font-semibold">PerfWatch</span>
                </AppLink>
              </SidebarMenuButton>
            </SidebarMenuItem>
          </SidebarMenu>
        </SidebarHeader>
        <SidebarContent>
          <SidebarGroup>
            <SidebarMenu>
              {items.map((item) => (
                <SidebarMenuItem key={item.key}>
                  <SidebarMenuButton asChild isActive={section === item.key} tooltip={item.label}>
                    <AppLink href={item.href}>
                      <item.icon />
                      <span>{item.label}</span>
                    </AppLink>
                  </SidebarMenuButton>
                </SidebarMenuItem>
              ))}
            </SidebarMenu>
          </SidebarGroup>
        </SidebarContent>
        <SidebarFooter>
          <HealthLink active={section === "status"} />
          {auth && nav && <UserMenu auth={auth} nav={nav} />}
        </SidebarFooter>
        <SidebarRail />
      </Sidebar>

      <SidebarInset className="min-w-0">
        <header className="sticky top-0 z-10 flex h-14 shrink-0 items-center gap-2 rounded-t-xl border-b bg-background/80 px-4 backdrop-blur">
          <SidebarTrigger className="-ml-1" />
          <Separator orientation="vertical" className="mr-1 data-[orientation=vertical]:h-4" />
          <span className="text-sm font-medium">{title}</span>
          <div className="ml-auto">
            <ThemeToggle />
          </div>
        </header>
        <main className="flex flex-1 flex-col gap-5 p-4 md:p-6">
          <Flash status={flash?.status} />
          <IngestWarning ingest={ingest} />
          <div className="flex flex-wrap items-start justify-between gap-3">
            <div className="max-w-3xl">
              {back && (
                <AppLink href={back.href} className="mb-1 inline-block text-sm text-muted-foreground hover:text-foreground">
                  ← {back.label}
                </AppLink>
              )}
              <h1 className="text-2xl font-semibold tracking-tight">{title}</h1>
              {intro && <p className="mt-1 text-sm text-muted-foreground">{intro}</p>}
            </div>
            {actions}
          </div>
          {children}
        </main>
      </SidebarInset>
    </SidebarProvider>
  );
}

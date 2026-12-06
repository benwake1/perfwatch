import { usePage } from "@inertiajs/react";
import { HeartPulse } from "lucide-react";
import { AppLink } from "@/components/app-link";
import { SHAPE, TEXT } from "@/components/rating";
import { SidebarMenu, SidebarMenuButton, SidebarMenuItem } from "@/components/ui/sidebar";
import type { HealthLevel, Rating, SharedProps } from "@/lib/types";
import { cn } from "@/lib/utils";

/** Status levels borrow the rating shapes and colours, so they never rest on colour alone. */
export const LEVEL_RATING: Record<HealthLevel, Rating> = { ok: "good", warn: "ni", down: "poor", off: "none" };
export const LEVEL_WORD: Record<HealthLevel, string> = {
  ok: "Working",
  warn: "Needs a look",
  down: "Down",
  off: "Not set up",
};

export function LevelMark({ level, className }: { level: HealthLevel; className?: string }) {
  const r = LEVEL_RATING[level];
  return (
    <span className={cn("inline-block w-3 text-center leading-none", TEXT[r], className)} aria-hidden>
      {SHAPE[r]}
    </span>
  );
}

/** "System status" in the sidebar for admins, marked amber or red when something needs a look. */
export function HealthLink({ active }: { active?: boolean }) {
  const { health } = usePage<SharedProps>().props;
  if (!health) return null;
  const label = `System status: ${LEVEL_WORD[health.level].toLowerCase()}`;
  return (
    <SidebarMenu>
      <SidebarMenuItem>
        <SidebarMenuButton asChild isActive={active} tooltip={label}>
          <AppLink href={health.url} aria-label={label}>
            <HeartPulse />
            <span>System status</span>
            {health.level !== "ok" && health.level !== "off" && <LevelMark level={health.level} className="ml-auto" />}
          </AppLink>
        </SidebarMenuButton>
      </SidebarMenuItem>
    </SidebarMenu>
  );
}

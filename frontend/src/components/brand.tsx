import { Activity } from "lucide-react";
import { cn } from "@/lib/utils";

/** The PerfWatch mark, the same everywhere: sign-in, the sites list and each site's sidebar. */
export function BrandMark({ className }: { className?: string }) {
  return (
    <span
      className={cn(
        "flex aspect-square size-8 shrink-0 items-center justify-center rounded-lg bg-gradient-to-br from-brand to-brand/70 text-brand-foreground shadow-sm ring-1 ring-black/5 ring-inset",
        className,
      )}
      aria-hidden
    >
      <Activity className="size-4" strokeWidth={2.25} />
    </span>
  );
}

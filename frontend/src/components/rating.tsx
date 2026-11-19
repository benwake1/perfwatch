import { cn } from "@/lib/utils";
import type { Rating } from "@/lib/types";

/** Shape as well as colour, so a rating never rests on colour alone. */
export const SHAPE: Record<Rating, string> = { good: "●", ni: "■", poor: "▲", none: "·" };
export const WORD: Record<Rating, string> = { good: "Good", ni: "Needs improvement", poor: "Poor", none: "No data" };

export const TEXT: Record<Rating, string> = { good: "text-good", ni: "text-ni", poor: "text-poor", none: "text-muted-foreground" };

const TONE: Record<Rating, string> = {
  good: "text-good bg-good/10 ring-good/25",
  ni: "text-ni bg-ni/10 ring-ni/25",
  poor: "text-poor bg-poor/10 ring-poor/25",
  none: "text-muted-foreground bg-muted ring-border",
};

export function RatingPill({ rating, children, className }: { rating: Rating; children: React.ReactNode; className?: string }) {
  return (
    <span
      className={cn(
        "inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-xs font-medium tabular-nums ring-1 ring-inset whitespace-nowrap",
        TONE[rating],
        className,
      )}
      title={WORD[rating]}
    >
      <span aria-hidden className="text-[0.6rem] leading-none">
        {SHAPE[rating]}
      </span>
      {children}
      <span className="sr-only">({WORD[rating]})</span>
    </span>
  );
}

/** Good / needs improvement / poor bar. NI and poor are hatched so they read in greyscale too. */
export function RatingBar({ good, ni, poor, className }: { good: number; ni: number; poor: number; className?: string }) {
  const label = `${Math.round(good)}% good, ${Math.round(ni)}% needs improvement, ${Math.round(poor)}% poor`;
  return (
    <div role="img" aria-label={label} title={label} className={cn("flex h-1.5 w-full gap-0.5 overflow-hidden rounded-full", className)}>
      {good > 0 && <span className="h-full rounded-full bg-good" style={{ width: `${good}%` }} />}
      {ni > 0 && <span className="h-full rounded-full bg-ni hatch" style={{ width: `${ni}%` }} />}
      {poor > 0 && <span className="h-full rounded-full bg-poor hatch-cross" style={{ width: `${poor}%` }} />}
      {good + ni + poor === 0 && <span className="h-full w-full rounded-full bg-muted" />}
    </div>
  );
}

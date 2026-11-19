import { CircleAlert, CircleCheck } from "lucide-react";
import { cn } from "@/lib/utils";

/** The "saved" message after a form, from the session. */
export function Flash({ status }: { status?: string | null }) {
  if (!status) return null;
  return (
    <div role="status" className="flex items-start gap-2 rounded-lg border border-primary/30 bg-primary/5 px-4 py-2.5 text-sm">
      <CircleCheck className="mt-0.5 size-4 shrink-0 text-primary" aria-hidden />
      <span className="min-w-0 break-words">{status}</span>
    </div>
  );
}

/** Validation or action errors that don't belong to one field. */
export function ErrorBox({ errors, className }: { errors: (string | undefined)[]; className?: string }) {
  const list = errors.filter(Boolean);
  if (!list.length) return null;
  return (
    <div role="alert" className={cn("flex items-start gap-2 rounded-lg border border-destructive/40 bg-destructive/5 px-4 py-2.5 text-sm text-destructive", className)}>
      <CircleAlert className="mt-0.5 size-4 shrink-0" aria-hidden />
      <div className="grid min-w-0 gap-1 break-words">
        {list.map((e, i) => (
          <span key={i}>{e}</span>
        ))}
      </div>
    </div>
  );
}

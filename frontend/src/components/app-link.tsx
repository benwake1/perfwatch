import { Link, router } from "@inertiajs/react";
import type { ComponentProps } from "react";

/** Paths that aren't React pages (the email preview, sign-in redirects, share links) need a full page load. */
const NOT_REACT = [/^\/account\/digest/, /^\/auth\//, /^\/share\//];

export function isReactPath(href: string): boolean {
  if (/^https?:\/\//.test(href) && !href.startsWith(location.origin)) return false;
  const path = href.split("?")[0].replace(/^https?:\/\/[^/]+/, "");
  return !NOT_REACT.some((re) => re.test(path));
}

export function AppLink({ href, ...props }: ComponentProps<"a"> & { href: string }) {
  if (isReactPath(href)) return <Link href={href} {...(props as object)} />;
  return <a href={href} {...props} />;
}

/** Follow a link from a click handler (table rows, chart points). */
export function visit(href: string) {
  if (isReactPath(href)) router.visit(href);
  else location.href = href;
}

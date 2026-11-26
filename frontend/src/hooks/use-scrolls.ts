import { useEffect, useRef, useState } from "react";

/**
 * Whether an element's content overflows it (sideways or down), kept up to date.
 * A box that scrolls needs to be reachable by keyboard so it can be scrolled
 * without a mouse (WCAG 2.1.1); one that doesn't shouldn't be an extra tab stop.
 */
export function useScrolls<T extends HTMLElement>(content?: unknown) {
  const ref = useRef<T>(null);
  const [scrolls, setScrolls] = useState(false);
  useEffect(() => {
    const el = ref.current;
    if (!el) return;
    const check = () => setScrolls(el.scrollWidth > el.clientWidth + 1 || el.scrollHeight > el.clientHeight + 1);
    check();
    if (typeof ResizeObserver === "undefined") return;
    const ro = new ResizeObserver(check);
    ro.observe(el);
    if (el.firstElementChild) ro.observe(el.firstElementChild);
    return () => ro.disconnect();
  }, [content]);
  return [ref, scrolls] as const;
}

import { useEffect, useState, type ReactNode } from "react";
import { usePage } from "@inertiajs/react";
import { AppShell } from "@/layouts/AppShell";
import { AppLink } from "@/components/app-link";
import { Code, CopyBlock, Hint, Section } from "@/components/kit";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { int, num } from "@/lib/fmt";
import type { SharedProps, ShellProps } from "@/lib/types";
import { cn } from "@/lib/utils";

type Status = { views_24h: number | string; last_seen?: string | null; pages_24h?: number | string; ago?: string | null };

type Props = ShellProps & {
  status: Status;
  statusUrl: string;
  snippet: string;
  src: string;
  base: string;
  host: string;
  appHost: string;
  samplePct: number;
  deployToken: string | null;
};

const ago = (s: string) => {
  const d = Math.round((Date.now() - Date.parse(`${s.replace(" ", "T")}Z`)) / 1000);
  return d < 60 ? "just now" : d < 3600 ? `${Math.round(d / 60)} min ago` : `${Math.round(d / 3600)} h ago`;
};

const P = ({ children }: { children: ReactNode }) => <p className="text-sm leading-relaxed">{children}</p>;
const Steps = ({ children }: { children: ReactNode }) => <ol className="list-decimal space-y-1 pl-5 text-sm leading-relaxed">{children}</ol>;

export default function Install(props: Props) {
  const { snippet, src, base, host, appHost, samplePct, deployToken, routes } = props;
  const { auth } = usePage<SharedProps>().props;
  const [status, setStatus] = useState<Status>(props.status);
  const receiving = num(status.views_24h) > 0;

  // Until the first page view arrives, check every 5 seconds so the page flips by itself.
  useEffect(() => {
    if (receiving) return;
    const id = setInterval(async () => {
      try {
        const r = await fetch(props.statusUrl, { headers: { Accept: "application/json" } });
        if (r.ok) setStatus(await r.json());
      } catch {
        /* try again next tick */
      }
    }, 5000);
    return () => clearInterval(id);
  }, [receiving, props.statusUrl]);

  const settingsLink = (text: string) =>
    auth?.admin ? (
      <AppLink className="text-primary hover:underline" href={routes.settings}>
        {text}
      </AppLink>
    ) : null;

  return (
    <AppShell
      shell={props}
      title="Install & status"
      intro="One line on every page is all PerfWatch needs. It loads asynchronously, is about 7 KB, never blocks rendering, and collects no personal data."
    >
      <div
        role="status"
        aria-live="polite"
        className={cn(
          "flex items-start gap-3 rounded-xl border px-4 py-3 text-sm",
          receiving ? "border-good/40 bg-good/10" : "border-ni/40 bg-ni/10",
        )}
      >
        <span className="relative mt-1.5 flex size-2.5 shrink-0">
          {!receiving && <span className="absolute inline-flex size-full animate-ping rounded-full bg-ni opacity-60" />}
          <span className={cn("relative inline-flex size-2.5 rounded-full", receiving ? "bg-good" : "bg-ni")} />
        </span>
        <div>
          {receiving ? (
            <>
              <strong>Receiving data.</strong> {int(num(status.views_24h))} page views from {int(num(status.pages_24h))} pages in the last 24 hours.
              {status.last_seen && ` Last one ${status.ago ?? ago(status.last_seen)}.`}
            </>
          ) : (
            <>
              <strong>Waiting for the first page view.</strong> Add the snippet below, then open any page on {host}. This updates by itself.
            </>
          )}
        </div>
      </div>

      <Section title="1. Add the snippet" description={<>Paste it into the <Code>&lt;head&gt;</Code> of every page, as high as you can.</>}>
        <div className="grid gap-4">
          <CopyBlock text={snippet} />
          <Tabs defaultValue="html" className="gap-3">
            <div className="overflow-x-auto">
              <TabsList>
                <TabsTrigger value="html">Any website</TabsTrigger>
                <TabsTrigger value="gtm">Google Tag Manager</TabsTrigger>
                <TabsTrigger value="wordpress">WordPress</TabsTrigger>
                <TabsTrigger value="shopify">Shopify</TabsTrigger>
                <TabsTrigger value="magento">Magento</TabsTrigger>
                <TabsTrigger value="next">Next.js / React</TabsTrigger>
              </TabsList>
            </div>
            <TabsContent value="html">
              <P>
                Add the line to your shared layout or header template, just before <Code>&lt;/head&gt;</Code>. One template usually covers the whole site.
              </P>
            </TabsContent>
            <TabsContent value="gtm" className="grid gap-2">
              <Steps>
                <li>
                  In Google Tag Manager, open the site's container and choose <strong>Tags → New → Custom HTML</strong>.
                </li>
                <li>Paste the snippet above as the HTML.</li>
                <li>
                  Set the trigger to <strong>Initialization – All Pages</strong> (or All Pages), so it loads as early as possible.
                </li>
                <li>
                  Save, then <strong>Submit</strong> to publish the container.
                </li>
              </Steps>
              <Hint>The site key is part of the script URL, so it works even though GTM re-creates the script tag.</Hint>
            </TabsContent>
            <TabsContent value="wordpress" className="grid gap-2">
              <P>
                Easiest: install a header-scripts plugin such as <strong>WPCode</strong>, add a new <strong>Site-wide header</strong> snippet, and paste the line above. Or add
                this to your theme's <Code>functions.php</Code>:
              </P>
              <CopyBlock text={`add_action('wp_head', function () {\n    echo '${snippet}';\n}, 1);`} />
            </TabsContent>
            <TabsContent value="shopify" className="grid gap-2">
              <Steps>
                <li>
                  Go to <strong>Online Store → Themes → … → Edit code</strong>.
                </li>
                <li>
                  Open <Code>layout/theme.liquid</Code> and paste the snippet just before <Code>&lt;/head&gt;</Code>.
                </li>
                <li>For page types, add this line too. Shopify fills in product, collection, cart and so on:</li>
              </Steps>
              <CopyBlock text={'<meta name="page-type" content="{{ template.name }}">'} />
            </TabsContent>
            <TabsContent value="magento" className="grid gap-2">
              <P>
                In the admin, go to <strong>Content → Design → Configuration</strong>, edit your store view, open <strong>HTML Head → Scripts and Style Sheets</strong>, paste
                the snippet and save. Then flush the cache. With Hyvä or a custom theme you can add it to your <Code>default_head_blocks.xml</Code> instead.
              </P>
              <P>
                Optional: install the <strong>PerfWatch_Meta</strong> module (<Code>perfwatch/module-meta</Code>). It tags every page with its type (product, category,
                checkout…) and whether it can be served from the full-page cache, so you can filter by <strong>Full-page cache</strong> and see what{" "}
                <Code>cacheable="false"</Code> blocks cost you.
              </P>
            </TabsContent>
            <TabsContent value="next" className="grid gap-2">
              <P>
                Add it once in your root layout (<Code>app/layout.tsx</Code>) with Next.js's <Code>Script</Code> component:
              </P>
              <CopyBlock text={`import Script from 'next/script';\n\n// inside <html>…<body>\n<Script src="${src}" strategy="afterInteractive" />`} />
              <Hint>
                For other single-page apps, put the snippet in <Code>index.html</Code>. PerfWatch measures each full page load. Route changes inside the app aren't measured
                separately yet.
              </Hint>
            </TabsContent>
          </Tabs>
        </div>
      </Section>

      <Section
        title="2. Page types (optional)"
        description={
          <>
            PerfWatch groups URLs automatically (for example <Code>/products/*</Code>). For exact names, tell it the page type in whichever way is easiest:
          </>
        }
      >
        <div className="grid gap-2">
          <CopyBlock text={'<meta name="page-type" content="Product page">'} />
          <Hint>
            Or set <Code>&lt;html data-page-type="Product page"&gt;</Code>, or <Code>window.PERFWATCH_PAGE_TYPE = 'Product page'</Code> before the snippet.
            {auth?.admin && <> You can also map URL patterns to page types in {settingsLink("settings")}; those rules win over everything else.</>}
          </Hint>
        </div>
      </Section>

      <Section title="3. Mark releases (optional)" description="Releases appear as lines on every chart and as a filter, so you can see what a deploy did.">
        <div className="grid gap-2">
          <P>
            Add the version to the script URL, e.g. <Code>{src}&amp;release=v1.42.0</Code>.{deployToken && " Or call this from your deploy pipeline:"}
          </P>
          {deployToken && <CopyBlock text={`curl -X POST ${base}/api/deploys -H "Authorization: Bearer ${deployToken}" -d release=$GIT_SHA`} />}
        </div>
      </Section>

      <Section
        title="4. Custom timings and dimensions (optional)"
        description={
          <>
            Send your own measurements with the page view, and label page views so any dashboard can be filtered by them. They show on the{" "}
            <AppLink className="text-primary hover:underline" href={routes.custom}>
              Custom timings
            </AppLink>{" "}
            page.
          </>
        }
      >
        <div className="grid gap-3">
          <CopyBlock
            text={`// A timing in milliseconds: any performance.measure() named "pw:..." is picked up
performance.measure('pw:search', 'search-start');
// ...or send the number yourself (0 to 120 s, at most 10 per page view)
PerfWatch.timing('checkout.address', 412);

// A label on the page view (at most 5, values up to 100 characters)
PerfWatch.dimension('plan', 'pro');`}
          />
          <CopyBlock text={'<meta name="perfwatch:dim:experiment" content="new-header">'} />
          <Hint>
            Call these after the snippet has loaded and before the page is hidden: the page view is sent when the visitor leaves it. If it has already gone, the next send
            carries the update. In a single-page app, dimensions carry over to later page views and timings belong to the page view they were recorded on. Names are
            lower-cased to <Code>a-z 0-9 _ . -</Code>. Keep personal data out of values.
          </Hint>
        </div>
      </Section>

      <Section title="Good to know">
        <ul className="list-disc space-y-1.5 pl-5 text-sm leading-relaxed">
          <li>
            Only page views from <strong>{host}</strong> and its subdomains are counted. Staging copies on other domains are ignored.
          </li>
          <li>
            If your site has a Content Security Policy, allow <Code>{appHost}</Code> in <Code>script-src</Code> and <Code>connect-src</Code>.
          </li>
          <li>INP and script attribution come from Chromium browsers (Chrome, Edge, Samsung Internet). Safari and Firefox still report the metrics they support.</li>
          <li>
            Collecting from {samplePct}% of page views.{auth?.admin && <> Change this in {settingsLink("settings")}.</>}
          </li>
        </ul>
      </Section>
    </AppShell>
  );
}

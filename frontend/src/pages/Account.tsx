import { router, useForm, usePage } from "@inertiajs/react";
import { ExternalLink } from "lucide-react";
import { PlainShell } from "@/layouts/PlainShell";
import { AppLink } from "@/components/app-link";
import { CheckField, Code, ConfirmAction, CopyBlock, Field, Hint, Section } from "@/components/kit";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import type { SharedProps } from "@/lib/types";

type Props = {
  user: { name: string; email: string; role: string; digest: boolean; alerts: boolean; alertSites: number[] | null };
  sites: { id: number; name: string }[];
  mailReady: boolean;
  mcp: Mcp;
  urls: { digest: string; alerts: string; preview: string; password: string };
};

type Mcp = {
  url: string;
  canRun: boolean;
  newToken: { name: string; token: string } | null;
  tokens: { id: number; name: string; canRun: boolean; created: string | null; lastUsed: string | null; revoke: string }[];
  store: string;
};

export default function Account({ user, sites, mailReady, mcp, urls }: Props) {
  const { auth, nav } = usePage<SharedProps>().props;
  const pw = useForm({ current_password: "", password: "", password_confirmation: "" });

  return (
    <PlainShell section="account" title="Your account" intro={`${user.name} · ${user.email} · ${user.role}`}>
      <Section
        title="Email"
        description={
          <>
            The weekly summary arrives every Monday: Core Web Vitals for each site over the last 7 days, targets, and what needs attention.{" "}
            <a href={urls.preview} target="_blank" rel="noopener" className="inline-flex items-center gap-0.5 text-primary hover:underline">
              Preview it <ExternalLink className="size-3" />
            </a>
          </>
        }
      >
        <div className="grid gap-3">
          {!mailReady && (
            <Hint>
              Email isn't set up on this server yet, so nothing is sent until an admin adds the SMTP details
              {auth?.admin && nav ? (
                <>
                  {" "}
                  in{" "}
                  <AppLink className="text-primary hover:underline" href={`${nav.appSettings}#email`}>
                    Settings
                  </AppLink>
                </>
              ) : (
                " in Settings"
              )}
              .
            </Hint>
          )}
          <CheckField id="digest" checked={user.digest} onChange={(v) => router.put(urls.digest, { digest: v ? 1 : 0 }, { preserveScroll: true })}>
            Email me the weekly summary at {user.email}
          </CheckField>
          <CheckField
            id="alerts"
            checked={user.alerts}
            onChange={(v) => router.put(urls.alerts, { alerts: v ? 1 : 0 }, { preserveScroll: true })}
            hint="Checked every hour. Real visitors: the last 24 hours against the 7 days before. Lab tests: the last 3 runs of each page against the ones before. Only clear changes count (for example at least 20% worse, with enough data, and no longer rated good), and each one is emailed once."
          >
            Email me when a site gets clearly slower, for real visitors or in lab tests
          </CheckField>
          {user.alerts && sites.length > 1 && <AlertSites sites={sites} picked={user.alertSites} url={urls.alerts} />}
        </div>
      </Section>

      <AiAccess mcp={mcp} />

      <Section title="Change password">
        <form
          className="grid max-w-sm gap-4"
          onSubmit={(e) => {
            e.preventDefault();
            pw.put(urls.password, { preserveScroll: true, onSuccess: () => pw.reset() });
          }}
        >
          <Field label="Current password" htmlFor="cur" error={pw.errors.current_password}>
            <Input id="cur" type="password" required autoComplete="current-password" value={pw.data.current_password} onChange={(e) => pw.setData("current_password", e.target.value)} />
          </Field>
          <Field label="New password" htmlFor="new" hint="At least 10 characters." error={pw.errors.password}>
            <Input id="new" type="password" required minLength={10} autoComplete="new-password" value={pw.data.password} onChange={(e) => pw.setData("password", e.target.value)} />
          </Field>
          <Field label="Confirm new password" htmlFor="conf" error={pw.errors.password_confirmation}>
            <Input
              id="conf"
              type="password"
              required
              minLength={10}
              autoComplete="new-password"
              value={pw.data.password_confirmation}
              onChange={(e) => pw.setData("password_confirmation", e.target.value)}
            />
          </Field>
          <div>
            <Button type="submit" disabled={pw.processing}>
              Change password
            </Button>
          </div>
        </form>
      </Section>
    </PlainShell>
  );
}

/** Which sites the alert emails cover: every site (the default, including new ones) or a chosen few. */
function AlertSites({ sites, picked, url }: { sites: Props["sites"]; picked: number[] | null; url: string }) {
  const put = (next: number[] | null) => router.put(url, { sites: next }, { preserveScroll: true });
  return (
    <fieldset className="ml-6 grid gap-2 rounded-lg border p-3">
      <legend className="px-1 text-xs font-medium text-muted-foreground">Sites to alert me about</legend>
      <CheckField id="alert-all" checked={picked === null} onChange={(v) => put(v ? null : sites.map((s) => s.id))}>
        All sites, including ones added later
      </CheckField>
      {picked !== null && (
        <div className="grid gap-2 pl-6 sm:grid-cols-2">
          {sites.map((s) => (
            <CheckField
              key={s.id}
              id={`alert-site-${s.id}`}
              checked={picked.includes(s.id)}
              onChange={(v) => put(v ? [...picked, s.id] : picked.filter((id) => id !== s.id))}
            >
              {s.name}
            </CheckField>
          ))}
        </div>
      )}
    </fieldset>
  );
}

/** Personal tokens for AI assistants (MCP), and how to connect one. */
function AiAccess({ mcp }: { mcp: Mcp }) {
  const form = useForm({ name: "", run: false });
  const token = mcp.newToken?.token ?? "TOKEN";
  const command = `claude mcp add --scope user --transport http perfwatch ${mcp.url} --header "Authorization: Bearer ${token}"`;

  return (
    <Section
      id="ai"
      title="AI assistant access"
      description="Let an AI assistant such as Claude read this dashboard's numbers for you over MCP, with your access. Each token is yours: revoke it here when you stop using it."
    >
      <div className="grid gap-5">
        <form
          className="grid max-w-md gap-3"
          onSubmit={(e) => {
            e.preventDefault();
            form.post(mcp.store, { preserveScroll: true, onSuccess: () => form.reset() });
          }}
        >
          <Field label="Token name" htmlFor="token-name" hint="So you can tell tokens apart, e.g. Claude Code on my laptop." error={form.errors.name}>
            <Input id="token-name" required maxLength={100} value={form.data.name} onChange={(e) => form.setData("name", e.target.value)} />
          </Field>
          {mcp.canRun && (
            <CheckField
              id="token-run"
              checked={form.data.run}
              onChange={(v) => form.setData("run", v)}
              hint="Lets the assistant start lab tests, staging checks and experiments. Without it, the token can only read."
            >
              Can run lab tests
            </CheckField>
          )}
          <div>
            <Button type="submit" disabled={form.processing}>
              Create token
            </Button>
          </div>
        </form>

        {mcp.newToken && (
          <div className="grid gap-2">
            <Hint>
              Your new token <strong>{mcp.newToken.name}</strong>. Copy it now: it won't be shown again.
            </Hint>
            <CopyBlock text={mcp.newToken.token} />
          </div>
        )}

        <div className="grid gap-2 text-sm">
          <h3 className="font-medium">Connect Claude Code</h3>
          <p className="text-muted-foreground">Run this in a terminal{mcp.newToken ? "" : ", with your token in place of TOKEN"}. It works in every project, in the terminal and the desktop app's Code tab:</p>
          <CopyBlock text={command} />
        </div>

        <div className="grid gap-2 text-sm">
          <h3 className="font-medium">Connect the Claude app (web, desktop and phone)</h3>
          <ol className="ml-5 list-decimal space-y-1 text-muted-foreground">
            <li>Open Settings → Connectors and choose Add custom connector.</li>
            <li>
              Name it PerfWatch and enter the URL <Code>{mcp.url}</Code>.
            </li>
            <li>
              Under Authentication, choose <strong>No sign-in</strong>. PerfWatch uses the token, not OAuth.
            </li>
            <li>
              Under Request headers, add <Code>Authorization</Code> with your token as the value: <Code>{token}</Code>.
            </li>
            <li>Turn PerfWatch on in a chat from the tools menu. A connector added on the website also appears in the desktop and phone apps.</li>
          </ol>
        </div>

        {mcp.tokens.length > 0 && (
          <div className="grid gap-2 text-sm">
            <h3 className="font-medium">Your tokens</h3>
            <ul className="divide-y rounded-lg border">
              {mcp.tokens.map((t) => (
                <li key={t.id} className="flex flex-wrap items-center gap-x-4 gap-y-1 px-3 py-2">
                  <span className="min-w-0 flex-1 font-medium break-words">{t.name}</span>
                  <span className="text-xs text-muted-foreground">{t.canRun ? "Read and run lab tests" : "Read only"}</span>
                  <span className="text-xs text-muted-foreground">
                    Created {t.created ?? "–"} · {t.lastUsed ? `last used ${t.lastUsed}` : "never used"}
                  </span>
                  <ConfirmAction url={t.revoke} title={`Revoke ${t.name}?`} description="Anything using this token stops working straight away." confirm="Revoke">
                    Revoke
                  </ConfirmAction>
                </li>
              ))}
            </ul>
          </div>
        )}
      </div>
    </Section>
  );
}

import { router, useForm, usePage } from "@inertiajs/react";
import { ExternalLink } from "lucide-react";
import { PlainShell } from "@/layouts/PlainShell";
import { AppLink } from "@/components/app-link";
import { CheckField, Field, Hint, Section } from "@/components/kit";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import type { SharedProps } from "@/lib/types";

type Props = {
  user: { name: string; email: string; role: string; digest: boolean; alerts: boolean; alertSites: number[] | null };
  sites: { id: number; name: string }[];
  mailReady: boolean;
  urls: { digest: string; alerts: string; preview: string; password: string };
};

export default function Account({ user, sites, mailReady, urls }: Props) {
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

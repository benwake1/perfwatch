import { router, useForm, usePage } from "@inertiajs/react";
import { ExternalLink } from "lucide-react";
import { PlainShell } from "@/layouts/PlainShell";
import { AppLink } from "@/components/app-link";
import { CheckField, Field, Hint, Section } from "@/components/kit";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import type { SharedProps } from "@/lib/types";

type Props = {
  user: { name: string; email: string; role: string; digest: boolean };
  mailReady: boolean;
  urls: { digest: string; preview: string; password: string };
};

export default function Account({ user, mailReady, urls }: Props) {
  const { auth, nav } = usePage<SharedProps>().props;
  const pw = useForm({ current_password: "", password: "", password_confirmation: "" });

  return (
    <PlainShell section="account" title="Your account" intro={`${user.name} · ${user.email} · ${user.role}`}>
      <Section
        title="Weekly email"
        description={
          <>
            A short summary every Monday: Core Web Vitals for each site over the last 7 days, targets, and what needs attention.{" "}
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

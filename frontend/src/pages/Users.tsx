import { Fragment, useState } from "react";
import { router, useForm, usePage } from "@inertiajs/react";
import { PlainShell } from "@/layouts/PlainShell";
import { ErrorBox } from "@/components/flash";
import {
  CheckField,
  Code,
  ConfirmAction,
  Field,
  NativeSelect,
  Section,
  Tag,
} from "@/components/kit";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from "@/components/ui/table";
import type { SharedProps } from "@/lib/types";

type User = {
  id: number;
  name: string;
  email: string;
  role: string;
  me: boolean;
  lastLogin: string;
  url: string;
  allSites: boolean;
  siteIds: number[];
  twoFactor: boolean;
  twoFactorUrl: string;
};
type SiteRef = { id: number; name: string };

type Props = {
  users: User[];
  roles: Record<string, string>;
  sites: SiteRef[];
  providers: string[];
  domains: string[];
  callback: string;
  storeUrl: string;
};

const join = (xs: string[], last = " or ") =>
  xs.length < 2
    ? xs.join("")
    : `${xs.slice(0, -1).join(", ")}${last}${xs[xs.length - 1]}`;

export default function Users({
  users,
  roles,
  sites,
  providers,
  domains,
  callback,
  storeUrl,
}: Props) {
  const { errors } = usePage<SharedProps>().props;
  const form = useForm({
    name: "",
    email: "",
    role: "viewer",
    all_sites: true,
    sites: [] as number[],
  });
  const [open, setOpen] = useState<number | null>(null);

  return (
    <PlainShell
      section="users"
      title="Users"
      intro="Admins add sites, change settings and manage users, and see every site. Viewers see the dashboards of the sites they’re given (every site, unless you pick some) and can run lab tests. Accessibility testers are viewers who can also record accessibility results by hand, with screenshots, and mark issues."
    >
      <ErrorBox errors={[errors.role, errors.user]} />
      <Section>
        <div className="overflow-x-auto">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Name</TableHead>
                <TableHead>Email</TableHead>
                <TableHead>Role</TableHead>
                <TableHead>Sites</TableHead>
                <TableHead>Last sign-in</TableHead>
                <TableHead />
              </TableRow>
            </TableHeader>
            <TableBody>
              {users.map((u) => (
                <Fragment key={u.id}>
                  <TableRow>
                    <TableCell className="font-medium whitespace-nowrap">
                      {u.name} {u.me && <Tag>you</Tag>} {u.twoFactor && <Tag>2FA</Tag>}
                    </TableCell>
                    <TableCell>{u.email}</TableCell>
                    <TableCell>
                      <NativeSelect
                        className="h-8 w-36"
                        aria-label={`Role for ${u.name}`}
                        value={u.role}
                        onChange={(e) =>
                          router.put(
                            u.url,
                            { role: e.target.value },
                            { preserveScroll: true },
                          )
                        }
                      >
                        {Object.entries(roles).map(([v, l]) => (
                          <option key={v} value={v}>
                            {l}
                          </option>
                        ))}
                      </NativeSelect>
                    </TableCell>
                    <TableCell className="whitespace-nowrap">
                      {u.role === "admin" ? (
                        <span className="text-muted-foreground">
                          All (admin)
                        </span>
                      ) : (
                        <Button
                          variant="outline"
                          size="sm"
                          aria-expanded={open === u.id}
                          onClick={() => setOpen(open === u.id ? null : u.id)}
                        >
                          {u.allSites
                            ? "All sites"
                            : `${u.siteIds.length} of ${sites.length}`}
                        </Button>
                      )}
                    </TableCell>
                    <TableCell className="text-muted-foreground">
                      {u.lastLogin}
                    </TableCell>
                    <TableCell className="text-right whitespace-nowrap">
                      {u.twoFactor && !u.me && (
                        <ConfirmAction
                          url={u.twoFactorUrl}
                          title={`Reset two-factor for ${u.name}?`}
                          description="Their authenticator app and recovery codes stop working, and they can sign in with just their password. They can set it up again on their account page."
                          confirm="Reset"
                        >
                          Reset 2FA
                        </ConfirmAction>
                      )}{" "}
                      {!u.me && (
                        <ConfirmAction
                          url={u.url}
                          title={`Remove ${u.name}?`}
                          description="They lose access straight away."
                        >
                          Remove
                        </ConfirmAction>
                      )}
                    </TableCell>
                  </TableRow>
                  {open === u.id && u.role !== "admin" && (
                    <TableRow>
                      <TableCell colSpan={6} className="bg-muted/30">
                        <SitePicker
                          idPrefix={`u${u.id}`}
                          sites={sites}
                          all={u.allSites}
                          picked={u.siteIds}
                          onChange={(all, picked) =>
                            router.put(
                              u.url,
                              { all_sites: all, sites: picked },
                              { preserveScroll: true },
                            )
                          }
                        />
                      </TableCell>
                    </TableRow>
                  )}
                </Fragment>
              ))}
            </TableBody>
          </Table>
        </div>
      </Section>

      <Section
        title="Add a person"
        description={
          <>
            They get a temporary password, shown once after you add them.
            {providers.length > 0 &&
              ` They can also sign in with ${join(providers)} using this email.`}
          </>
        }
      >
        <form
          className="grid items-end gap-3 sm:grid-cols-[1fr_1fr_10rem_auto]"
          onSubmit={(e) => {
            e.preventDefault();
            form.post(storeUrl, {
              preserveScroll: true,
              onSuccess: () => form.reset(),
            });
          }}
        >
          <Field label="Name" htmlFor="u-name" error={form.errors.name}>
            <Input
              id="u-name"
              required
              maxLength={100}
              value={form.data.name}
              onChange={(e) => form.setData("name", e.target.value)}
            />
          </Field>
          <Field label="Email" htmlFor="u-email" error={form.errors.email}>
            <Input
              id="u-email"
              type="email"
              required
              value={form.data.email}
              onChange={(e) => form.setData("email", e.target.value)}
            />
          </Field>
          <Field label="Role" htmlFor="u-role" error={form.errors.role}>
            <NativeSelect
              id="u-role"
              value={form.data.role}
              onChange={(e) => form.setData("role", e.target.value)}
            >
              {Object.entries(roles).map(([v, l]) => (
                <option key={v} value={v}>
                  {l}
                </option>
              ))}
            </NativeSelect>
          </Field>
          <Button type="submit" disabled={form.processing}>
            Add person
          </Button>
          {form.data.role !== "admin" && sites.length > 0 && (
            <div className="sm:col-span-4">
              <SitePicker
                idPrefix="new"
                sites={sites}
                all={form.data.all_sites}
                picked={form.data.sites}
                onChange={(all, picked) =>
                  form.setData((d) => ({ ...d, all_sites: all, sites: picked }))
                }
              />
            </div>
          )}
        </form>
      </Section>

      <Section title="Single sign-on">
        {providers.length ? (
          <p className="text-sm leading-relaxed">
            Enabled: {providers.join(", ")}.{" "}
            {domains.length ? (
              `Anyone with an email at ${domains.join(", ")} gets a viewer account the first time they sign in.`
            ) : (
              <>
                Only people already added here can sign in with it. Set{" "}
                <Code>SSO_ALLOWED_DOMAINS</Code> in <Code>.env</Code> to let
                your whole company in.
              </>
            )}
          </p>
        ) : (
          <p className="text-sm leading-relaxed">
            Off. To let people sign in with Google or GitHub, set{" "}
            <Code>GOOGLE_CLIENT_ID</Code> and <Code>GOOGLE_CLIENT_SECRET</Code>{" "}
            (or the <Code>GITHUB_</Code> pair) in <Code>.env</Code> and run{" "}
            <Code>docker compose up -d</Code>. Use <Code>{callback}</Code> as
            the redirect URL.
          </p>
        )}
      </Section>
    </PlainShell>
  );
}

/** "All sites", or tick the ones this person may see: for client logins that should only show their own sites. */
function SitePicker({
  idPrefix,
  sites,
  all,
  picked,
  onChange,
}: {
  idPrefix: string;
  sites: SiteRef[];
  all: boolean;
  picked: number[];
  onChange: (all: boolean, picked: number[]) => void;
}) {
  return (
    <fieldset className="grid gap-2">
      <legend className="mb-1 text-xs font-medium text-muted-foreground">
        Sites they can see
      </legend>
      <CheckField
        id={`${idPrefix}-all`}
        checked={all}
        onChange={(v) => onChange(v, picked)}
        hint={
          all
            ? undefined
            : "Only the sites ticked below: the others don't appear anywhere for them, including the weekly email, alerts and AI access."
        }
      >
        All sites, including ones added later
      </CheckField>
      {!all && (
        <div className="grid gap-2 pl-6 sm:grid-cols-3">
          {sites.map((s) => (
            <CheckField
              key={s.id}
              id={`${idPrefix}-site-${s.id}`}
              checked={picked.includes(s.id)}
              onChange={(v) =>
                onChange(
                  false,
                  v ? [...picked, s.id] : picked.filter((id) => id !== s.id),
                )
              }
            >
              {s.name}
            </CheckField>
          ))}
        </div>
      )}
    </fieldset>
  );
}

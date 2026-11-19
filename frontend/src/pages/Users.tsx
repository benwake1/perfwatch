import { router, useForm, usePage } from "@inertiajs/react";
import { PlainShell } from "@/layouts/PlainShell";
import { ErrorBox } from "@/components/flash";
import { Code, ConfirmAction, Field, NativeSelect, Section, Tag } from "@/components/kit";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import type { SharedProps } from "@/lib/types";

type User = { id: number; name: string; email: string; role: string; me: boolean; lastLogin: string; url: string };

type Props = {
  users: User[];
  roles: Record<string, string>;
  providers: string[];
  domains: string[];
  callback: string;
  storeUrl: string;
};

const join = (xs: string[], last = " or ") => (xs.length < 2 ? xs.join("") : `${xs.slice(0, -1).join(", ")}${last}${xs[xs.length - 1]}`);

export default function Users({ users, roles, providers, domains, callback, storeUrl }: Props) {
  const { errors } = usePage<SharedProps>().props;
  const form = useForm({ name: "", email: "", role: "viewer" });

  return (
    <PlainShell section="users" title="Users" intro="Admins add sites, change settings and manage users. Viewers see every dashboard and can run lab tests.">
      <ErrorBox errors={[errors.role, errors.user]} />
      <Section>
        <div className="overflow-x-auto">
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Name</TableHead>
                <TableHead>Email</TableHead>
                <TableHead>Role</TableHead>
                <TableHead>Last sign-in</TableHead>
                <TableHead />
              </TableRow>
            </TableHeader>
            <TableBody>
              {users.map((u) => (
                <TableRow key={u.id}>
                  <TableCell className="font-medium whitespace-nowrap">
                    {u.name} {u.me && <Tag>you</Tag>}
                  </TableCell>
                  <TableCell>{u.email}</TableCell>
                  <TableCell>
                    <NativeSelect
                      className="h-8 w-36"
                      aria-label={`Role for ${u.name}`}
                      value={u.role}
                      onChange={(e) => router.put(u.url, { role: e.target.value }, { preserveScroll: true })}
                    >
                      {Object.entries(roles).map(([v, l]) => (
                        <option key={v} value={v}>
                          {l}
                        </option>
                      ))}
                    </NativeSelect>
                  </TableCell>
                  <TableCell className="text-muted-foreground">{u.lastLogin}</TableCell>
                  <TableCell className="text-right">
                    {!u.me && (
                      <ConfirmAction url={u.url} title={`Remove ${u.name}?`} description="They lose access straight away.">
                        Remove
                      </ConfirmAction>
                    )}
                  </TableCell>
                </TableRow>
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
            {providers.length > 0 && ` They can also sign in with ${join(providers)} using this email.`}
          </>
        }
      >
        <form
          className="grid items-end gap-3 sm:grid-cols-[1fr_1fr_10rem_auto]"
          onSubmit={(e) => {
            e.preventDefault();
            form.post(storeUrl, { preserveScroll: true, onSuccess: () => form.reset() });
          }}
        >
          <Field label="Name" htmlFor="u-name" error={form.errors.name}>
            <Input id="u-name" required maxLength={100} value={form.data.name} onChange={(e) => form.setData("name", e.target.value)} />
          </Field>
          <Field label="Email" htmlFor="u-email" error={form.errors.email}>
            <Input id="u-email" type="email" required value={form.data.email} onChange={(e) => form.setData("email", e.target.value)} />
          </Field>
          <Field label="Role" htmlFor="u-role" error={form.errors.role}>
            <NativeSelect id="u-role" value={form.data.role} onChange={(e) => form.setData("role", e.target.value)}>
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
                Only people already added here can sign in with it. Set <Code>SSO_ALLOWED_DOMAINS</Code> in <Code>.env</Code> to let your whole company in.
              </>
            )}
          </p>
        ) : (
          <p className="text-sm leading-relaxed">
            Off. To let people sign in with Google or GitHub, set <Code>GOOGLE_CLIENT_ID</Code> and <Code>GOOGLE_CLIENT_SECRET</Code> (or the <Code>GITHUB_</Code> pair) in{" "}
            <Code>.env</Code> and run <Code>docker compose up -d</Code>. Use <Code>{callback}</Code> as the redirect URL.
          </p>
        )}
      </Section>
    </PlainShell>
  );
}

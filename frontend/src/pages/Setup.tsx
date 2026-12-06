import { useForm } from "@inertiajs/react";
import { AuthLayout } from "@/layouts/AuthLayout";
import { useBrandName } from "@/components/brand";
import { Field } from "@/components/kit";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";

export default function Setup() {
  const form = useForm({ name: "", email: "", password: "", password_confirmation: "" });
  const brandName = useBrandName();
  const set = (k: keyof typeof form.data) => (e: { target: { value: string } }) => form.setData(k, e.target.value);
  return (
    <AuthLayout
      title={`Welcome to ${brandName}`}
      description="Create the first admin account. You can add your team from the Users page afterwards."
    >
      <form
        className="grid gap-4"
        onSubmit={(e) => {
          e.preventDefault();
          form.post("/setup", { onFinish: () => form.reset("password", "password_confirmation") });
        }}
      >
        <Field label="Your name" htmlFor="name" error={form.errors.name}>
          <Input id="name" required maxLength={100} autoFocus value={form.data.name} onChange={set("name")} />
        </Field>
        <Field label="Email" htmlFor="email" error={form.errors.email}>
          <Input
            id="email"
            type="email"
            required
            autoComplete="username"
            value={form.data.email}
            onChange={set("email")}
          />
        </Field>
        <Field label="Password" htmlFor="password" hint="At least 10 characters." error={form.errors.password}>
          <Input
            id="password"
            type="password"
            required
            minLength={10}
            autoComplete="new-password"
            value={form.data.password}
            onChange={set("password")}
          />
        </Field>
        <Field label="Confirm password" htmlFor="password_confirmation" error={form.errors.password_confirmation}>
          <Input
            id="password_confirmation"
            type="password"
            required
            minLength={10}
            autoComplete="new-password"
            value={form.data.password_confirmation}
            onChange={set("password_confirmation")}
          />
        </Field>
        <Button type="submit" className="w-full" disabled={form.processing}>
          Create admin account
        </Button>
      </form>
    </AuthLayout>
  );
}

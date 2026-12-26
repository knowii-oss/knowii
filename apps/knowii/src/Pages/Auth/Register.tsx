import Footer from '@/Components/Footer';
import OpenIdConnectButton from '@/Components/Auth/OpenIdConnectButton';
import { Button, InputError, InputLabel, TextInput, Turnstile, useFocusOnRefusal } from '@/Components/ui';
import AuthenticationCard from '@/Components/AuthenticationCard';
import { Head, Link, useForm } from '@inertiajs/react';
import type { FormEventHandler } from 'react';
import { useState } from 'react';
import { LOGIN_URL, REGISTER_URL, SIGNUP_HONEYPOT_FIELD } from '@knowii/common';
import { useRoute } from 'ziggy-js';
import { FaAt, FaUser } from 'react-icons/fa';

interface RegisterFormData {
  name: string;
  email: string;
  turnstile_token: string;
  website: string;
}

interface Props {
  // Null when the instance has no Turnstile keys: no bot check then (#737)
  turnstileSiteKey?: string | null;
  // The answer of the form, the same for every address (ADR 0065): it shows in the place of the form
  status?: string | null;
}

/**
 * The sign-up form (ADR 0065): the name and the address. The answer is the same for every address: the mail has the next
 * step. The password and the box of the terms are on the page of the link of the mail (Auth/FinishSignUp).
 */
export default function RegisterPage({ turnstileSiteKey = null, status = null }: Props) {
  const route = useRoute();

  const form = useForm<RegisterFormData>({
    name: '',
    email: '',
    turnstile_token: '',
    website: '',
  });
  const { fields, refused } = useFocusOnRefusal<HTMLFormElement>({ busy: form.processing });
  // A Turnstile token works once: a new key mounts a new widget after each attempt
  const [turnstileKey, setTurnstileKey] = useState(0);

  const submit: FormEventHandler = (e) => {
    e.preventDefault();
    form.post(route(REGISTER_URL), {
      onError: () => refused(),
      onFinish: () => {
        form.reset('turnstile_token');
        setTurnstileKey((current) => current + 1);
      },
    });
  };

  if (status) {
    return (
      <>
        <Head title="Register" />
        <AuthenticationCard>
          <div className="flex flex-col gap-4">
            <p role="status" className="text-sm font-medium text-success">
              {status}
            </p>
            <Link href={route(LOGIN_URL)} className="simple-link touch-target">
              Back to sign in
            </Link>
          </div>
        </AuthenticationCard>
        <Footer variant="compact" />
      </>
    );
  }

  return (
    <>
      <Head title="Register" />
      <AuthenticationCard>
        <OpenIdConnectButton />
        <form ref={fields} onSubmit={submit}>
          {/* Name */}
          <div>
            <InputLabel htmlFor="name">Name</InputLabel>
            <TextInput
              icon={<FaUser />}
              size="lg"
              wrapperClassName="mt-1"
              id="name"
              type="text"
              value={form.data.name}
              onChange={(e) => form.setData('name', e.target.value)}
              autoComplete="name"
              autoFocus={true}
              required
              disabled={form.processing}
              invalid={!!form.errors.name}
              aria-describedby={form.errors.name ? 'name-hint name-error' : 'name-hint'}
            />
            <p id="name-hint" className="mt-1 text-xs text-muted">
              Shown next to what you write. In a public space, visitors see it too.
            </p>
            <InputError id="name-error" className="mt-2" message={form.errors.name} />
          </div>

          {/* Email */}
          <div className="mt-4">
            <InputLabel htmlFor="email">Email</InputLabel>
            <TextInput
              icon={<FaAt />}
              size="lg"
              wrapperClassName="mt-1"
              id="email"
              type="email"
              value={form.data.email}
              onChange={(e) => form.setData('email', e.target.value)}
              autoComplete="username"
              required
              invalid={!!form.errors.email}
              aria-describedby={form.errors.email ? 'email-error' : undefined}
              disabled={form.processing}
            />
            <InputError id="email-error" className="mt-2" message={form.errors.email} />
          </div>

          {/* Honeypot (#737): hidden from people and from screen readers, bots fill it in */}
          <div aria-hidden="true" className="absolute -left-[10000px] h-px w-px overflow-hidden">
            <label htmlFor="register-website">Website</label>
            <input
              id="register-website"
              type="text"
              name={SIGNUP_HONEYPOT_FIELD}
              tabIndex={-1}
              autoComplete="off"
              value={form.data.website}
              onChange={(event) => form.setData('website', event.target.value)}
            />
          </div>

          {/* Bot check (#737) */}
          {turnstileSiteKey && (
            <div className="mt-4">
              <Turnstile
                key={turnstileKey}
                siteKey={turnstileSiteKey}
                onTokenChange={(token) => form.setData('turnstile_token', token ?? '')}
              />
              <InputError className="mt-2" message={form.errors.turnstile_token} />
            </div>
          )}

          {/* Actions */}
          <div className="mt-4 flex items-center justify-end">
            {/* Login */}
            <Link href={route(LOGIN_URL)} className="simple-link touch-target">
              Already registered?
            </Link>

            {/* Register */}
            <Button
              type="submit"
              className="ml-4"
              loading={form.processing}
              disabled={!!turnstileSiteKey && form.data.turnstile_token === ''}
            >
              Register
            </Button>
          </div>
        </form>
      </AuthenticationCard>
      <Footer variant="compact" />
    </>
  );
}

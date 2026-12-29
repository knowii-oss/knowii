import { Link, useForm, Head } from '@inertiajs/react';
import type { FormEventHandler } from 'react';
import { useState } from 'react';
import { EXPIRED_FORM_ERROR } from '@/Components/LostConnection';
import AuthenticationCard from '@/Components/AuthenticationCard';
import { useRoute } from 'ziggy-js';
import { FORGOT_PASSWORD_URL, LOGIN_LINK_STORE_URL, LOGIN_URL, REGISTER_URL } from '@knowii/common';
import { FaAt, FaLock } from 'react-icons/fa';
import { FaTriangleExclamation } from 'react-icons/fa6';
import Footer from '@/Components/Footer';
import OpenIdConnectButton from '@/Components/Auth/OpenIdConnectButton';
import { ProgramLinkLine } from '@/Components/Auth/ProgramLinkLine';
import { PROGRAM_LINK_SIGN_IN_ID } from '@/Components/Communities/no-access-texts';
import { Button, Checkbox, FormField, PasswordInput, TextInput, useFocusOnRefusal } from '@/Components/ui';
import { inWords } from '@/visit-action';

interface LoginFormData {
  email: string;
  password: string;
  remember: string;
}

interface Props {
  canResetPassword: boolean;
  /**
   * The word of a success, for example after a reset of the password
   */
  status: string;
  /**
   * The words of a session that the server ended: "Too many wrong passwords. Sign in again.", "Your account changed on
   * another device. Sign in again.". A warning, never a success
   */
  warning?: string | null;
  /**
   * The person comes from a link to a program (#1883)
   */
  opensProgram?: boolean;
}

export default function LoginPage({ canResetPassword, status, warning, opensProgram = false }: Props) {
  const route = useRoute();

  const form = useForm<LoginFormData>({
    email: '',
    password: '',
    remember: '',
  });

  const { fields, refused } = useFocusOnRefusal<HTMLFormElement>({ busy: form.processing });

  // Sign in with a link sent by email instead of the password (#703)
  const [linkMode, setLinkMode] = useState(false);
  const linkForm = useForm({ email: '' });
  const { fields: linkFields, refused: linkRefused } = useFocusOnRefusal<HTMLFormElement>({ busy: linkForm.processing });
  const sendLink: FormEventHandler = (event) => {
    event.preventDefault();
    linkForm.post(route(LOGIN_LINK_STORE_URL), {
      ...inWords('send the link'),
      onSuccess: () => setLinkMode(false),
      onError: () => linkRefused(),
    });
  };

  const submit: FormEventHandler = (e) => {
    e.preventDefault();
    form.post(route(LOGIN_URL), {
      ...inWords('sign you in'),
      // Not in onFinish: without an answer of the server, the password stays, and the person tries again
      onError: (errors) => {
        // A form that came too late was not checked: the password stays, as without an answer
        if (!(EXPIRED_FORM_ERROR in errors)) {
          form.reset('password');
        }
        refused();
      },
    });
  };

  return (
    <>
      <Head title="Log in" />
      <AuthenticationCard title="Log in">
        {opensProgram && <ProgramLinkLine />}
        {warning && (
          <p
            role="alert"
            className="mb-4 flex items-start gap-2 rounded-lg border border-warning bg-warning/10 p-3 text-sm font-medium text-primary"
          >
            <FaTriangleExclamation aria-hidden="true" className="mt-0.5 shrink-0 text-warning" />
            <span>{warning}</span>
          </p>
        )}

        {status && (
          <div role="status" className="mb-4 text-sm font-medium whitespace-pre-line text-success">
            {status}
          </div>
        )}

        {/* The provider comes first: above the password and the sign-in link (#1385) */}
        <OpenIdConnectButton />

        {linkMode ? (
          <form ref={linkFields} onSubmit={sendLink} className="flex flex-col gap-4">
            <p className="text-sm text-muted">
              We email you a link that signs you in, without your password. It works once, for 15 minutes.
            </p>
            <FormField id="link-email" label="Email" error={linkForm.errors.email}>
              {(field) => (
                <TextInput
                  {...field}
                  type="email"
                  icon={<FaAt />}
                  size="lg"
                  value={linkForm.data.email}
                  onChange={(event) => linkForm.setData('email', event.target.value)}
                  autoComplete="username"
                  autoFocus
                  required
                />
              )}
            </FormField>
            <div className="flex flex-wrap items-center justify-between gap-3">
              <Button type="button" variant="ghost" size="sm" className="touch-target" onClick={() => setLinkMode(false)}>
                Use my password
              </Button>
              <Button type="submit" size="lg" loading={linkForm.processing}>
                Email me a link
              </Button>
            </div>
          </form>
        ) : (
          <form ref={fields} onSubmit={submit}>
            {/* Email */}
            <FormField id="email" label="Email" error={form.errors.email}>
              {(field) => (
                <TextInput
                  {...field}
                  aria-describedby={
                    [opensProgram && PROGRAM_LINK_SIGN_IN_ID, field['aria-describedby']].filter(Boolean).join(' ') || undefined
                  }
                  icon={<FaAt />}
                  size="lg"
                  type="email"
                  value={form.data.email}
                  onChange={(e) => form.setData('email', e.target.value)}
                  autoComplete="username"
                  autoFocus={true}
                  required
                  disabled={form.processing}
                />
              )}
            </FormField>

            {/* Password */}
            <FormField id="password" className="mt-4" label="Password" error={form.errors.password}>
              {(field) => (
                <PasswordInput
                  {...field}
                  icon={<FaLock />}
                  size="lg"
                  value={form.data.password}
                  onChange={(e) => form.setData('password', e.target.value)}
                  required
                  autoComplete="current-password"
                  disabled={form.processing}
                />
              )}
            </FormField>

            {/* Remember me */}
            <div className="mt-4">
              <label className="flex w-fit cursor-pointer items-center gap-2">
                <Checkbox
                  name="remember"
                  checked={form.data.remember === 'on'}
                  onChange={(e) => form.setData('remember', e.target.checked ? 'on' : '')}
                  disabled={form.processing}
                />
                <span className="text-sm text-muted">Remember me</span>
              </label>
            </div>

            {/* Actions */}
            <div className="mt-4 flex flex-col sm:flex-row sm:items-center sm:justify-between">
              <div className="flex flex-col sm:flex-row sm:items-center sm:gap-4">
                {/* Password reset */}
                {canResetPassword && (
                  <Link href={route(FORGOT_PASSWORD_URL)} className="simple-link touch-target">
                    Forgot your password?
                  </Link>
                )}

                {/* Register */}
                <Link href={route(REGISTER_URL)} className="simple-link touch-target">
                  Need an account?
                </Link>
              </div>

              <div className="mt-4 sm:mt-0 flex justify-center sm:justify-start">
                {/* Log in */}
                <Button type="submit" size="lg" className="w-full sm:w-auto" loading={form.processing}>
                  Log in
                </Button>
              </div>
            </div>
          </form>
        )}
        {!linkMode && (
          <div className="mt-6 border-t border-border pt-4 text-center">
            <Button
              type="button"
              variant="ghost"
              size="sm"
              className="touch-target"
              onClick={() => {
                linkForm.setData('email', form.data.email);
                setLinkMode(true);
              }}
            >
              Email me a sign-in link instead
            </Button>
          </div>
        )}
      </AuthenticationCard>
      <Footer variant="compact" />
    </>
  );
}

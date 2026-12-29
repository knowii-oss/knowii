import type { FormEventHandler } from 'react';
import { useEffect, useRef, useState } from 'react';
import { Head, useForm } from '@inertiajs/react';
import { useRoute } from 'ziggy-js';
import { TWO_FACTOR_LOGIN_URL } from '@knowii/common';
import { FaKey } from 'react-icons/fa';
import AuthenticationCard from '@/Components/AuthenticationCard';
import Footer from '@/Components/Footer';
import { Button, FormField, TextInput, useFocusOnRefusal } from '@/Components/ui';
import { inWords } from '@/visit-action';

/**
 * The second step of the sign-in for an account with two-factor authentication (#690): the code of the authenticator
 * app, or a recovery code.
 */
export default function TwoFactorChallengePage() {
  const route = useRoute();
  const [recovery, setRecovery] = useState(false);
  const form = useForm({ code: '', recovery_code: '' });
  const { fields, refused } = useFocusOnRefusal<HTMLFormElement>({ busy: form.processing });
  const codeInput = useRef<HTMLInputElement>(null);
  const recoveryInput = useRef<HTMLInputElement>(null);

  // Keep the focus on the field that the member must fill when they switch between the two ways
  useEffect(() => {
    (recovery ? recoveryInput : codeInput).current?.focus();
  }, [recovery]);

  const toggle = () => {
    form.setData(recovery ? 'recovery_code' : 'code', '');
    // The error of the other field says nothing about this one
    form.clearErrors();
    setRecovery(!recovery);
  };

  const submit: FormEventHandler = (event) => {
    event.preventDefault();
    form.post(route(TWO_FACTOR_LOGIN_URL), { ...inWords('check the code'), onError: () => refused() });
  };

  return (
    <>
      <Head title="Two-factor authentication" />
      <AuthenticationCard title="Two-factor authentication">
        <p className="mb-4 text-sm text-muted">
          {recovery
            ? 'Enter one of your recovery codes. Each code works once.'
            : 'Enter the code that your authenticator app shows for Knowii.'}
        </p>
        <form ref={fields} onSubmit={submit} noValidate>
          {recovery ? (
            // The server gives the error of an empty form to the code
            <FormField id="recovery_code" label="Recovery code" error={form.errors.recovery_code ?? form.errors.code}>
              {(field) => (
                <TextInput
                  {...field}
                  ref={recoveryInput}
                  icon={<FaKey />}
                  size="lg"
                  // A password manager writes the code of the app in a field for a one-time code: this one takes another code
                  autoComplete="off"
                  value={form.data.recovery_code}
                  onChange={(event) => form.setData('recovery_code', event.target.value)}
                />
              )}
            </FormField>
          ) : (
            <FormField id="code" label="Code" error={form.errors.code}>
              {(field) => (
                <TextInput
                  {...field}
                  ref={codeInput}
                  icon={<FaKey />}
                  size="lg"
                  inputMode="numeric"
                  autoComplete="one-time-code"
                  autoFocus
                  value={form.data.code}
                  onChange={(event) => form.setData('code', event.target.value)}
                />
              )}
            </FormField>
          )}
          <div className="mt-4 flex flex-wrap items-center justify-end gap-3">
            <Button type="button" variant="ghost" size="sm" onClick={toggle}>
              {recovery ? 'Use the code of the app' : 'Use a recovery code'}
            </Button>
            <Button type="submit" loading={form.processing}>
              Sign in
            </Button>
          </div>
        </form>
      </AuthenticationCard>
      <Footer variant="compact" />
    </>
  );
}

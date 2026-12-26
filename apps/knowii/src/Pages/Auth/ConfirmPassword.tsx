import Footer from '@/Components/Footer';
import { Button, InputError, InputLabel, PasswordInput } from '@/Components/ui';
import { Head, useForm } from '@inertiajs/react';
import type { FormEventHandler } from 'react';
import { useRoute } from 'ziggy-js';
import { PASSWORD_CONFIRM_URL } from '@knowii/common';
import AuthenticationCard from '@/Components/AuthenticationCard';
import { FaLock } from 'react-icons/fa';

interface ConfirmPasswordFormData {
  password: string;
}

export default function ConfirmPasswordPage() {
  const route = useRoute();
  const form = useForm<ConfirmPasswordFormData>({
    password: '',
  });

  const submit: FormEventHandler = (e) => {
    e.preventDefault();
    form.post(route(PASSWORD_CONFIRM_URL), {
      // Not in onFinish: without an answer of the server, the password stays, and the person tries again
      onError: () => form.reset(),
    });
  };

  return (
    <>
      <Head title="Confirm Password" />

      <AuthenticationCard>
        <div className="mb-4 text-sm text-muted">For your security, confirm your password to continue.</div>

        <form onSubmit={submit}>
          <div className="mt-4">
            <InputLabel htmlFor="password">Password</InputLabel>
            <PasswordInput
              icon={<FaLock />}
              size="lg"
              wrapperClassName="mt-1"
              id="password"
              value={form.data.password}
              onChange={(e) => form.setData('password', e.target.value)}
              required
              autoComplete="current-password"
              disabled={form.processing}
              invalid={!!form.errors.password}
              aria-describedby={form.errors.password ? 'password-error' : undefined}
            />
            <InputError id="password-error" className="mt-2" message={form.errors.password} />
          </div>
          <div className="mt-4 flex items-center justify-end">
            <Button type="submit" className="ml-4" loading={form.processing}>
              Confirm
            </Button>
          </div>
        </form>
      </AuthenticationCard>
      <Footer variant="compact" />
    </>
  );
}

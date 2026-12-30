import Footer from '@/Components/Footer';
import { Button, FormField, PasswordInput, useFocusOnRefusal } from '@/Components/ui';
import { Head, useForm } from '@inertiajs/react';
import type { FormEventHandler } from 'react';
import { useRoute } from 'ziggy-js';
import { PASSWORD_CONFIRM_URL } from '@knowii/common';
import AuthenticationCard from '@/Components/AuthenticationCard';
import { FaLock } from 'react-icons/fa';
import { inWords } from '@/visit-action';

interface ConfirmPasswordFormData {
  password: string;
}

export default function ConfirmPasswordPage() {
  const route = useRoute();
  const form = useForm<ConfirmPasswordFormData>({
    password: '',
  });

  const { fields, refused } = useFocusOnRefusal<HTMLFormElement>({ busy: form.processing });

  const submit: FormEventHandler = (e) => {
    e.preventDefault();
    form.post(route(PASSWORD_CONFIRM_URL), {
      ...inWords('check the password'),
      // Not in onFinish: without an answer of the server, the password stays, and the person tries again
      onError: () => {
        form.reset();
        refused();
      },
    });
  };

  return (
    <>
      <Head title="Confirm password" />

      <AuthenticationCard title="Confirm password">
        <div className="mb-4 text-sm text-muted">For your security, confirm your password to continue.</div>

        <form ref={fields} onSubmit={submit}>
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

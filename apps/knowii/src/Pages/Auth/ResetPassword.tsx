import Footer from '@/Components/Footer';
import { Button, FormField, PasswordInput, TextInput, useFocusOnRefusal } from '@/Components/ui';
import AuthenticationCard from '@/Components/AuthenticationCard';
import { Head, useForm } from '@inertiajs/react';
import type { FormEventHandler } from 'react';
import { MIN_LENGTH_USER_PASSWORD, PASSWORD_UPDATE_URL } from '@knowii/common';
import { useRoute } from 'ziggy-js';
import { FaAt, FaLock } from 'react-icons/fa';
import { inWords } from '@/visit-action';

interface Props {
  token: string;
  email: string;
}

interface ResetPasswordFormData {
  token: string;
  email: string;
  password: string;
  password_confirmation: string;
}

export default function ResetPasswordPage(props: Props) {
  const route = useRoute();

  const form = useForm<ResetPasswordFormData>({
    token: props.token,
    email: props.email,
    password: '',
    password_confirmation: '',
  });

  const { fields, refused } = useFocusOnRefusal<HTMLFormElement>({ busy: form.processing });

  const submit: FormEventHandler = (e) => {
    e.preventDefault();
    form.post(route(PASSWORD_UPDATE_URL), {
      ...inWords('save your new password'),
      // Not in onFinish: without an answer of the server, the password stays, and the person tries again
      onError: () => {
        form.reset('password', 'password_confirmation');
        refused();
      },
    });
  };

  return (
    <>
      <Head title="Reset Password" />

      <AuthenticationCard title="Reset password">
        <form ref={fields} onSubmit={submit}>
          {/* Email */}
          <FormField id="email" className="mt-4" label="Email" error={form.errors.email}>
            {(field) => (
              <TextInput
                {...field}
                icon={<FaAt />}
                size="lg"
                type="email"
                value={form.data.email}
                onChange={(e) => form.setData('email', e.target.value)}
                autoComplete="username"
                required
                disabled={form.processing}
              />
            )}
          </FormField>

          {/* Password */}
          <FormField
            id="password"
            className="mt-4"
            label="Password"
            hint={
              <>
                At least {MIN_LENGTH_USER_PASSWORD} characters. Use a password that you use nowhere else. A new password also removes your
                API tokens.
              </>
            }
            error={form.errors.password}
          >
            {(field) => (
              <PasswordInput
                {...field}
                icon={<FaLock />}
                size="lg"
                showStrength
                name="password"
                value={form.data.password}
                onChange={(e) => form.setData('password', e.target.value)}
                autoComplete="new-password"
                required
                disabled={form.processing}
              />
            )}
          </FormField>

          {/* Confirm password */}
          <FormField id="password_confirmation" className="mt-4" label="Confirm password" error={form.errors.password_confirmation}>
            {(field) => (
              <PasswordInput
                {...field}
                icon={<FaLock />}
                size="lg"
                name="password_confirmation"
                value={form.data.password_confirmation}
                onChange={(e) => form.setData('password_confirmation', e.target.value)}
                autoComplete="new-password"
                required
                disabled={form.processing}
              />
            )}
          </FormField>

          {/* Actions */}
          <div className="mt-4 flex items-center justify-end">
            {/* Reset password */}
            <Button type="submit" className="ml-4" loading={form.processing}>
              Reset password
            </Button>
          </div>
        </form>
      </AuthenticationCard>
      <Footer variant="compact" />
    </>
  );
}

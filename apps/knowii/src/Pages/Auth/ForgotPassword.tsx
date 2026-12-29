import Footer from '@/Components/Footer';
import { Button, FormField, TextInput, useFocusOnRefusal } from '@/Components/ui';
import { Head, useForm } from '@inertiajs/react';
import type { FormEventHandler } from 'react';
import { useRoute } from 'ziggy-js';
import { EMAIL_PASSWORD_URL } from '@knowii/common';
import AuthenticationCard from '@/Components/AuthenticationCard';
import { FaAt } from 'react-icons/fa';
import { inWords } from '@/visit-action';

interface Props {
  status?: string;
}

interface ForgotPasswordFormData {
  email: string;
}

export default function ForgotPasswordPage(props: Props) {
  const route = useRoute();
  const form = useForm<ForgotPasswordFormData>({
    email: '',
  });

  const { fields, refused } = useFocusOnRefusal<HTMLFormElement>({ busy: form.processing });

  const submit: FormEventHandler = (e) => {
    e.preventDefault();
    form.post(route(EMAIL_PASSWORD_URL), { ...inWords('send the link'), onError: () => refused() });
  };

  return (
    <>
      <Head title="Forgot Password" />
      <AuthenticationCard title="Forgot password">
        <div className="mb-4 text-sm text-muted">Enter the email address of your account. We send you a link to choose a new password.</div>

        {props.status && (
          <div role="status" className="mb-4 text-sm font-medium text-success">
            {props.status}
          </div>
        )}

        <form ref={fields} onSubmit={submit}>
          <FormField id="email" label="Email" error={form.errors.email}>
            {(field) => (
              <TextInput
                {...field}
                icon={<FaAt />}
                size="lg"
                type="email"
                value={form.data.email}
                onChange={(e) => form.setData('email', e.target.value)}
                autoComplete="username"
                autoFocus={true}
                required
              />
            )}
          </FormField>
          <div className="mt-4 flex items-center justify-end">
            <Button type="submit" className="ml-4" loading={form.processing}>
              Email me a link
            </Button>
          </div>
        </form>
      </AuthenticationCard>
      <Footer variant="compact" />
    </>
  );
}

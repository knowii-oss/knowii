import { MIN_LENGTH_USER_PASSWORD, useAppData, USER_PROFILE_PASSWORD_UPDATE_URL, useTypedPage } from '@knowii/common';
import { useForm } from '@inertiajs/react';
import { useRoute } from 'ziggy-js';
import type { FormEventHandler } from 'react';
import FormSection from '@/Components/FormSection';
import { FaLock } from 'react-icons/fa';
import { Button, FormField, PasswordInput, useFocusOnRefusal } from '@/Components/ui';
import { inWords } from '@/visit-action';

interface UpdatePasswordFormData {
  current_password: string;
  password: string;
  password_confirmation: string;
}

interface Props {
  /**
   * A member did not answer the question of this person about a new owner yet (#1910): a new password ends it
   */
  asksNewOwner?: boolean;
}

export default function UpdatePasswordForm({ asksNewOwner = false }: Props) {
  const page = useTypedPage();
  const route = useRoute();

  const { showToast } = useAppData();

  const form = useForm<UpdatePasswordFormData>({
    current_password: '',
    password: '',
    password_confirmation: '',
  });

  const { fields, refused } = useFocusOnRefusal<HTMLFormElement>({ busy: form.processing });

  const updatePassword: FormEventHandler = (e) => {
    e.preventDefault();

    form.put(route(USER_PROFILE_PASSWORD_UPDATE_URL), {
      ...inWords('change your password'),
      // The server validates this form in its own error bag: with the name, each error shows under its field
      errorBag: 'updatePassword',
      preserveScroll: true,
      onSuccess: (response) => {
        form.reset();
        // The answer says how many API tokens went with the password of before (ADR 0078)
        const flash = (response.props as unknown as { jetstream?: { flash?: { removed_api_tokens?: number } } }).jetstream?.flash;
        const removed = Number(flash?.removed_api_tokens ?? 0);
        const tokens = removed === 1 ? '1 API token was removed.' : `${removed} API tokens were removed.`;
        showToast({
          severity: 'success',
          summary: 'Password changed',
          ...(removed > 0 ? { detail: tokens } : {}),
        });
      },
      onError: (errors) => {
        if (errors['password']) {
          form.reset('password', 'password_confirmation');
        }
        if (errors['current_password']) {
          form.reset('current_password');
        }
        refused();
      },
    });
  };

  return (
    <FormSection
      formRef={fields}
      onSubmit={updatePassword}
      title={'Update Password'}
      description={`Use a long password that you use nowhere else. A new password also removes your API tokens${
        asksNewOwner ? ', and it ends your question to a member to become the owner of your community' : ''
      }.`}
      renderActions={() => (
        <Button type="submit" loading={form.processing}>
          Save
        </Button>
      )}
    >
      {/* The account of the password, for password managers: they save and suggest passwords per username (#813) */}
      <input type="text" name="username" autoComplete="username" value={page.props.auth.user?.email ?? ''} readOnly hidden />

      {/* Current password */}
      <FormField id="current_password" className="col-span-6 sm:col-span-4" label="Current Password" error={form.errors.current_password}>
        {(field) => (
          <PasswordInput
            {...field}
            icon={<FaLock />}
            name="current_password"
            value={form.data.current_password}
            onChange={(e) => form.setData('current_password', e.target.value)}
            required
            autoComplete="current-password"
            disabled={form.processing}
          />
        )}
      </FormField>

      {/* New password */}
      <FormField
        id="password"
        className="col-span-6 sm:col-span-4"
        label="New Password"
        hint={<>At least {MIN_LENGTH_USER_PASSWORD} characters.</>}
        error={form.errors.password}
      >
        {(field) => (
          <PasswordInput
            {...field}
            icon={<FaLock />}
            name="password"
            showStrength
            value={form.data.password}
            onChange={(e) => form.setData('password', e.target.value)}
            required
            autoComplete="new-password"
            disabled={form.processing}
          />
        )}
      </FormField>

      {/* New password confirmation */}
      <FormField
        id="password_confirmation"
        className="col-span-6 sm:col-span-4"
        label="Confirm Password"
        error={form.errors.password_confirmation}
      >
        {(field) => (
          <PasswordInput
            {...field}
            icon={<FaLock />}
            name="password_confirmation"
            value={form.data.password_confirmation}
            onChange={(e) => form.setData('password_confirmation', e.target.value)}
            required
            autoComplete="new-password"
            disabled={form.processing}
          />
        )}
      </FormField>
    </FormSection>
  );
}

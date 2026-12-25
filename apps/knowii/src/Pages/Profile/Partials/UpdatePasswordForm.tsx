import { MIN_LENGTH_USER_PASSWORD, useAppData, USER_PROFILE_PASSWORD_UPDATE_URL, useTypedPage } from '@knowii/common';
import { useForm } from '@inertiajs/react';
import { useRoute } from 'ziggy-js';
import type { FormEventHandler } from 'react';
import { useRef } from 'react';
import FormSection from '@/Components/FormSection';
import { FaLock } from 'react-icons/fa';
import { Button, InputError, InputLabel, PasswordInput } from '@/Components/ui';

interface UpdatePasswordFormData {
  current_password: string;
  password: string;
  password_confirmation: string;
}

export default function UpdatePasswordForm() {
  const page = useTypedPage();
  const route = useRoute();

  const { showToast } = useAppData();

  const form = useForm<UpdatePasswordFormData>({
    current_password: '',
    password: '',
    password_confirmation: '',
  });

  const passwordRef = useRef<HTMLInputElement | null>(null);
  const currentPasswordRef = useRef<HTMLInputElement | null>(null);

  const updatePassword: FormEventHandler = (e) => {
    e.preventDefault();

    form.put(route(USER_PROFILE_PASSWORD_UPDATE_URL), {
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
          summary: 'Success',
          detail: removed > 0 ? `Password updated successfully. ${tokens}` : 'Password updated successfully.',
        });
      },
      onError: (errors) => {
        if (errors['password']) {
          form.reset('password', 'password_confirmation');
          passwordRef.current?.focus();
        }

        if (errors['current_password']) {
          form.reset('current_password');
          currentPasswordRef.current?.focus();
        }
      },
    });
  };

  return (
    <FormSection
      onSubmit={updatePassword}
      title={'Update Password'}
      description="Use a long password that you use nowhere else. A new password also removes your API tokens."
      renderActions={() => (
        <Button type="submit" loading={form.processing}>
          Save
        </Button>
      )}
    >
      {/* The account of the password, for password managers: they save and suggest passwords per username (#813) */}
      <input type="text" name="username" autoComplete="username" value={page.props.auth.user?.email ?? ''} readOnly hidden />

      {/* Current password */}
      <div className="col-span-6 sm:col-span-4">
        <InputLabel htmlFor="current_password">Current Password</InputLabel>
        <PasswordInput
          icon={<FaLock />}
          wrapperClassName="mt-1"
          id="current_password"
          name="current_password"
          ref={currentPasswordRef}
          value={form.data.current_password}
          onChange={(e) => form.setData('current_password', e.target.value)}
          required
          autoComplete="current-password"
          disabled={form.processing}
          invalid={!!form.errors.current_password}
          aria-describedby={form.errors.current_password ? 'current_password-error' : undefined}
        />
        <InputError id="current_password-error" className="mt-2" message={form.errors.current_password} />
      </div>

      {/* New password */}
      <div className="col-span-6 sm:col-span-4">
        <InputLabel htmlFor="password">New Password</InputLabel>
        <PasswordInput
          icon={<FaLock />}
          wrapperClassName="mt-1"
          id="password"
          name="password"
          showStrength
          ref={passwordRef}
          value={form.data.password}
          onChange={(e) => form.setData('password', e.target.value)}
          required
          autoComplete="new-password"
          disabled={form.processing}
          invalid={!!form.errors.password}
          aria-describedby={form.errors.password ? 'password-hint password-error' : 'password-hint'}
        />
        <p id="password-hint" className="mt-1 text-xs text-muted">
          At least {MIN_LENGTH_USER_PASSWORD} characters.
        </p>
        <InputError id="password-error" className="mt-2" message={form.errors.password} />
      </div>

      {/* New password confirmation */}
      <div className="col-span-6 sm:col-span-4">
        <InputLabel htmlFor="password_confirmation">Confirm Password</InputLabel>
        <PasswordInput
          icon={<FaLock />}
          wrapperClassName="mt-1"
          id="password_confirmation"
          name="password_confirmation"
          value={form.data.password_confirmation}
          onChange={(e) => form.setData('password_confirmation', e.target.value)}
          required
          autoComplete="new-password"
          disabled={form.processing}
          invalid={!!form.errors.password_confirmation}
          aria-describedby={form.errors.password_confirmation ? 'password_confirmation-error' : undefined}
        />
        <InputError id="password_confirmation-error" className="mt-2" message={form.errors.password_confirmation} />
      </div>
    </FormSection>
  );
}

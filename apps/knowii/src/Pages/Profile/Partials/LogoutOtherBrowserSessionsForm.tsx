import type { ActionProofState, Session } from '@knowii/common';
import { actionKey, DESTROY_OTHER_BROWSER_SESSIONS_URL, useAppData } from '@knowii/common';
import { router, useForm } from '@inertiajs/react';
import { useRoute } from 'ziggy-js';
import type { FormEventHandler } from 'react';
import { useState } from 'react';
import ActionSection from '@/Components/ActionSection';
import ConfirmsPassword from '@/Components/ConfirmsPassword';
import { EXPIRED_FORM_ERROR } from '@/Components/LostConnection';
import { FaDesktop, FaLock, FaMobile } from 'react-icons/fa';
import { Badge, Button, Dialog, InputError, MetaLine, PasswordInput, useFocusOnRefusal } from '@/Components/ui';
import { inWords } from '@/visit-action';

interface Props {
  sessions: Session[];
  // The proof of the account (ADR 0078): an account without a password confirms with a new sign-in, not with a password
  proof?: ActionProofState | undefined;
}

interface LogoutOtherBrowserSessionsFormProps {
  password: string;
}

export default function LogoutOtherBrowserSessionsForm(props: Props) {
  const route = useRoute();

  const { showToast } = useAppData();

  const form = useForm<LogoutOtherBrowserSessionsFormProps>({
    password: '',
  });

  const { fields, refused } = useFocusOnRefusal<HTMLFormElement>({ busy: form.processing });

  const [confirmingLogout, setConfirmingLogout] = useState(false);

  const confirmLogout = () => {
    setConfirmingLogout(true);
  };

  const logoutOtherBrowserSessions: FormEventHandler = (e) => {
    e.preventDefault();

    form.delete(route(DESTROY_OTHER_BROWSER_SESSIONS_URL), {
      ...inWords('sign out your other browsers'),
      preserveScroll: true,
      onSuccess: () => {
        closeModal();
        showToast({ severity: 'success', summary: 'Your other browsers are signed out' });
      },
      onError: () => refused(),
      onFinish: () => form.reset(),
    });
  };

  // An account without a password: the proof of a new sign-in of this session stands for the password (ADR 0078)
  const logoutWithProof = () => {
    router.delete(route(DESTROY_OTHER_BROWSER_SESSIONS_URL), {
      ...inWords('sign out your other browsers'),
      preserveScroll: true,
      onSuccess: () => showToast({ severity: 'success', summary: 'Your other browsers are signed out' }),
      onError: (errors) => {
        // The message of the application says that the page was open for too long (LostConnection)
        if (!(EXPIRED_FORM_ERROR in errors)) {
          showToast({
            severity: 'error',
            summary: errors['proof'] ?? 'Your other browsers are not signed out. Try again.',
            failedAction: actionKey('delete', route(DESTROY_OTHER_BROWSER_SESSIONS_URL)),
          });
        }
      },
    });
  };

  const closeModal = () => {
    setConfirmingLogout(false);
    form.reset();
  };

  // What to do about a browser that is not theirs: the button below, then a new password when the account has one
  const hasPassword = !props.proof || props.proof.kind === 'password';
  const advice = [
    props.sessions.length > 0
      ? 'These browsers used your account recently. If you do not know one of them, choose "Sign out of other browsers"'
      : 'If you think that someone else uses your account, choose "Sign out of other browsers"',
    hasPassword ? ', then change your password.' : '.',
  ].join('');

  return (
    <ActionSection title={'Browser Sessions'} description={'See the browsers that use your account, and sign out of the other ones.'}>
      <div className="max-w-xl text-sm text-muted">{advice}</div>

      {/* <!-- Other Browser Sessions --> */}
      {props.sessions.length > 0 && (
        <div className="mt-5 space-y-6">
          {props.sessions.map((session, i) => (
            <div className="flex items-center" key={i}>
              <div>
                {session.agent.is_desktop ? (
                  <FaDesktop aria-hidden="true" className="h-8 w-8 text-muted" />
                ) : (
                  <FaMobile aria-hidden="true" className="h-8 w-8 text-muted" />
                )}
              </div>

              <div className="ml-3">
                <div className="flex flex-wrap items-center gap-x-2 text-sm">
                  {session.agent.platform} - {session.agent.browser}
                  {session.is_current_device && <Badge>This device</Badge>}
                </div>

                <div className="text-xs">
                  <MetaLine>
                    {session.ip_address}
                    {!session.is_current_device && `Last active ${session.last_active}`}
                  </MetaLine>
                </div>
              </div>
            </div>
          ))}
        </div>
      )}

      <div className="mt-5 flex items-center">
        {props.proof && props.proof.kind !== 'password' ? (
          <ConfirmsPassword proof={props.proof} returnTo="profile" onConfirm={logoutWithProof}>
            {(start) => (
              <Button wraps onClick={start}>
                Sign out of other browsers
              </Button>
            )}
          </ConfirmsPassword>
        ) : (
          <Button wraps onClick={confirmLogout}>
            Sign out of other browsers
          </Button>
        )}
      </div>

      <Dialog
        open={confirmingLogout}
        onClose={closeModal}
        title="Sign out of other browsers?"
        description="Every other browser is signed out of your account. This browser stays signed in."
        footer={
          <>
            <Button variant="secondary" onClick={closeModal}>
              Cancel
            </Button>
            <Button type="submit" form="logout-other-sessions-form" loading={form.processing}>
              Sign out of other browsers
            </Button>
          </>
        }
      >
        <form ref={fields} id="logout-other-sessions-form" onSubmit={logoutOtherBrowserSessions}>
          <label htmlFor="logout-other-sessions-password" className="text-sm">
            Enter your password to confirm.
          </label>
          <div className="mt-4">
            <PasswordInput
              id="logout-other-sessions-password"
              icon={<FaLock />}
              value={form.data.password}
              onChange={(e) => form.setData('password', e.target.value)}
              autoFocus
              required
              autoComplete="current-password"
              invalid={!!form.errors.password}
              aria-describedby={form.errors.password ? 'logout-other-sessions-password-error' : undefined}
            />
            <InputError id="logout-other-sessions-password-error" className="mt-2" message={form.errors.password} />
          </div>
        </form>
      </Dialog>
    </ActionSection>
  );
}

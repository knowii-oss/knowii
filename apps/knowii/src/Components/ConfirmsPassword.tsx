import type { ReactNode } from 'react';
import { useRef, useState } from 'react';
import axios from 'axios';
import { router } from '@inertiajs/react';
import { useRoute } from 'ziggy-js';
import {
  LOGIN_LINK_CONFIRM_URL,
  LOGIN_URL,
  OIDC_CONFIRM_URL,
  PASSWORD_CONFIRM_URL,
  PASSWORD_CONFIRMATION_URL,
  TWO_FACTOR_CODE_CONFIRM_URL,
  TWO_FACTOR_CODE_STATUS_URL,
} from '@knowii/common';
import type { ActionProofState } from '@knowii/common';
import { FaKey, FaLock } from 'react-icons/fa';
import { Button, Dialog, InputError, InputLabel, PasswordInput, TextInput } from '@/Components/ui';

const HTTP_UNAUTHORIZED = 401;

/**
 * The pages that a new sign-in brings the member back to. WARNING: aligned with App\Support\ActionProof::RETURN_PAGES
 */
export type ActionProofReturnPage = 'profile' | 'api-tokens';

type Step = 'password' | 'code' | 'sign-in';

export interface ConfirmationOptions {
  title?: string;
  content?: string;
  button?: string;
  // The proof of the account (ADR 0078). Without it, or for an account with a password: the password. An account without a
  // password signs in again: at the provider, or with a sign-in link
  proof?: ActionProofState | undefined;
  // The page that a new sign-in brings the member back to
  returnTo?: ActionProofReturnPage;
  // The settings of a second factor that is on also ask for a code of the second factor (ADR 0078)
  withSecondFactorCode?: boolean;
}

interface FailedRequest {
  response?: { status?: number; data?: { errors?: Record<string, string[] | undefined> } };
}

function provedNow(proof: ActionProofState): boolean {
  if (proof.proved_until === null) {
    return false;
  }
  const until = new Date(proof.proved_until).getTime();

  return !Number.isNaN(until) && until > Date.now();
}

interface Props extends ConfirmationOptions {
  onConfirm: () => void;
  // The control that starts the action: a button, usually
  children: (start: () => void) => ReactNode;
}

/**
 * Asks for a proof before a sensitive action (two-factor settings #690, API tokens, connected accounts, ADR 0078), unless it
 * was made a few minutes ago: the password (Fortify's password.confirm), then a code of the second factor when the action
 * asks for it. An account without a password signs in again instead: at the provider, or with a sign-in link sent to its
 * address. The new sign-in leaves the page and brings the member back to it; the action is then started again.
 */
export default function ConfirmsPassword({ onConfirm, children, ...options }: Props) {
  const { start, dialog } = useConfirmsPassword(options);

  return (
    <>
      {children(() => start(onConfirm))}
      {dialog}
    </>
  );
}

/**
 * The same, for a form that starts the action from its own submit: `start(action)` runs the action after the proof, and
 * `dialog` is rendered once in the page
 */
export function useConfirmsPassword({
  title = 'Confirm your password',
  content = 'For your security, confirm your password to continue.',
  button = 'Confirm',
  proof,
  returnTo = 'profile',
  withSecondFactorCode = false,
}: ConfirmationOptions): { start: (action: () => void) => void; dialog: ReactNode } {
  const pending = useRef<() => void>(() => undefined);
  const onConfirm = () => pending.current();
  const route = useRoute();
  const [step, setStep] = useState<Step | null>(null);
  const [value, setValue] = useState('');
  const [error, setError] = useState<string | undefined>(undefined);
  const [processing, setProcessing] = useState(false);
  const [linkSent, setLinkSent] = useState(false);
  const input = useRef<HTMLInputElement>(null);

  const close = () => {
    setStep(null);
    setValue('');
    setError(undefined);
    setLinkSent(false);
  };

  const afterPassword = () => {
    if (!withSecondFactorCode) {
      onConfirm();
      return;
    }
    void axios.get(route(TWO_FACTOR_CODE_STATUS_URL)).then((response) => {
      if ((response.data as { confirmed?: boolean }).confirmed) {
        onConfirm();
      } else {
        setStep('code');
      }
    });
  };

  const start = (action: () => void) => {
    pending.current = action;
    if (proof && proof.kind !== 'password') {
      if (provedNow(proof)) {
        onConfirm();
      } else {
        setStep('sign-in');
      }
      return;
    }
    void axios.get(route(PASSWORD_CONFIRMATION_URL)).then((response) => {
      if ((response.data as { confirmed?: boolean }).confirmed) {
        afterPassword();
      } else {
        setStep('password');
      }
    });
  };

  const failed = (reason: FailedRequest, field: 'password' | 'code', fallback: string) => {
    setProcessing(false);
    // The server ends the session at its fifth wrong password in 15 minutes (401): the sign-in page says why
    if (reason.response?.status === HTTP_UNAUTHORIZED) {
      close();
      router.get(route(LOGIN_URL));
      return;
    }
    setError(reason.response?.data?.errors?.[field]?.[0] ?? fallback);
    input.current?.focus();
  };

  const confirm = () => {
    setProcessing(true);
    if (step === 'code') {
      axios
        .post(route(TWO_FACTOR_CODE_CONFIRM_URL), { code: value })
        .then(() => {
          setProcessing(false);
          close();
          onConfirm();
        })
        .catch((reason: FailedRequest) => failed(reason, 'code', 'The code is not correct.'));
      return;
    }
    axios
      .post(route(PASSWORD_CONFIRM_URL), { password: value })
      .then(() => {
        setProcessing(false);
        close();
        afterPassword();
      })
      .catch((reason: FailedRequest) => failed(reason, 'password', 'The password is not correct.'));
  };

  const signInAgain = () => {
    if (proof?.kind === 'sign_in') {
      setProcessing(true);
      // The server answers with the address of the provider, as a full page visit
      router.post(route(OIDC_CONFIRM_URL), { return: returnTo }, { onFinish: () => setProcessing(false) });
      return;
    }
    setProcessing(true);
    router.post(
      route(LOGIN_LINK_CONFIRM_URL),
      { return: returnTo },
      {
        preserveScroll: true,
        onSuccess: () => setLinkSent(true),
        onError: (errors) => setError(errors['proof'] ?? 'The link could not be sent. Please try again.'),
        onFinish: () => setProcessing(false),
      },
    );
  };

  const providerLabel = proof?.label ?? 'your sign-in provider';
  const signInDescription =
    proof?.kind === 'sign_in'
      ? `For your security, confirm with ${providerLabel}: sign in again when it asks you to. Then you come back to this page.`
      : 'For your security, confirm with a sign-in link: we send it to your email address. Open it in this browser, then you come back to this page.';

  const dialog = (
    <Dialog
      open={step !== null}
      onClose={close}
      size="sm"
      title={step === 'code' ? 'Enter a code' : step === 'sign-in' ? 'Confirm it is you' : title}
      description={
        step === 'code'
          ? 'For your security, enter a code of your authenticator app or a recovery code.'
          : step === 'sign-in'
            ? signInDescription
            : content
      }
      footer={
        step === 'sign-in' ? (
          <>
            <Button variant="secondary" onClick={close}>
              {linkSent ? 'Close' : 'Cancel'}
            </Button>
            {!linkSent && (
              <Button onClick={signInAgain} loading={processing}>
                {proof?.kind === 'sign_in' ? `Confirm with ${providerLabel}` : 'Send me a link'}
              </Button>
            )}
          </>
        ) : (
          <>
            <Button variant="secondary" onClick={close}>
              Cancel
            </Button>
            <Button type="submit" form="confirm-password-form" loading={processing}>
              {step === 'code' ? 'Confirm' : button}
            </Button>
          </>
        )
      }
    >
      {step === 'sign-in' ? (
        <>
          {linkSent && (
            <p role="status" className="text-sm font-medium text-success">
              We sent a sign-in link to your email address. Open it in this browser: it brings you back to this page.
            </p>
          )}
          <InputError message={error} />
        </>
      ) : (
        <form
          id="confirm-password-form"
          onSubmit={(event) => {
            event.preventDefault();
            confirm();
          }}
        >
          {step === 'code' ? (
            <>
              <InputLabel htmlFor="confirm-code">Code</InputLabel>
              <TextInput
                ref={input}
                id="confirm-code"
                icon={<FaKey />}
                wrapperClassName="mt-1"
                value={value}
                onChange={(event) => setValue(event.target.value)}
                autoComplete="one-time-code"
                autoFocus
                invalid={!!error}
                aria-describedby={error ? 'confirm-code-error' : undefined}
              />
              <InputError id="confirm-code-error" className="mt-2" message={error} />
            </>
          ) : (
            <>
              <InputLabel htmlFor="confirm-password">Password</InputLabel>
              <PasswordInput
                ref={input}
                id="confirm-password"
                icon={<FaLock />}
                wrapperClassName="mt-1"
                value={value}
                onChange={(event) => setValue(event.target.value)}
                autoComplete="current-password"
                autoFocus
                invalid={!!error}
                aria-describedby={error ? 'confirm-password-error' : undefined}
              />
              <InputError id="confirm-password-error" className="mt-2" message={error} />
            </>
          )}
        </form>
      )}
    </Dialog>
  );

  return { start, dialog };
}

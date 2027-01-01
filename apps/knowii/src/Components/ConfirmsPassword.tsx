import type { ReactNode } from 'react';
import { Fragment, useEffect, useRef, useState } from 'react';
import axios from 'axios';
import { router } from '@inertiajs/react';
import { useRoute } from 'ziggy-js';
import {
  accountOfRefusal,
  ACTION_PROOF_STATUS_URL,
  LOGIN_LINK_CONFIRM_URL,
  LOGIN_URL,
  OIDC_CONFIRM_URL,
  PASSWORD_CONFIRM_URL,
  PASSWORD_CONFIRMATION_URL,
  TWO_FACTOR_CODE_CONFIRM_URL,
  TWO_FACTOR_CODE_STATUS_URL,
  actionWorked,
  couldNot,
  fieldErrors,
  HttpStatus,
  useAppData,
} from '@knowii/common';
import type { ActionProofState } from '@knowii/common';
import { FaKey, FaLock } from 'react-icons/fa';
import { leaveWithoutQuestion } from '@/Components/LeaveGuard/LeaveGuard';
import { EXPIRED_FORM_ERROR } from '@/Components/LostConnection';
import { Button, Dialog, FormField, InputError, PasswordInput, TextInput } from '@/Components/ui';
import type { FailedRequest } from '@/refusal-words';
import { wordsOfFailedRequest } from '@/refusal-words';
import { inWords } from '@/visit-action';

// The questions before an action, in the words of their failure
const ASK_FOR_PASSWORD = 'ask for your password';
const ASK_FOR_CODE = 'ask for a code of your second factor';
const ASK_FOR_SIGN_IN = 'ask for a new sign-in';

const EMPTY_PROOF: ActionProofState = { kind: 'password', label: null, proved_until: null, error: null, status: null };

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
  const { showToast } = useAppData();
  const pending = useRef<() => void>(() => undefined);
  const onConfirm = () => pending.current();
  const route = useRoute();
  const [step, setStep] = useState<Step | null>(null);
  const [value, setValue] = useState('');
  const [error, setError] = useState<string | undefined>(undefined);
  const [processing, setProcessing] = useState(false);
  const [linkSent, setLinkSent] = useState(false);
  const [linkStatus, setLinkStatus] = useState<string | null>(null);
  const [provedMeanwhile, setProvedMeanwhile] = useState(false);
  const input = useRef<HTMLInputElement>(null);
  // The step on screen: the last open one, also while the dialog fades out. A closing dialog never draws the password
  // step in place of the step that it closes from (#1775)
  const [shown, setShown] = useState<Step>('password');
  if (step !== null && step !== shown) {
    setShown(step);
  }
  const view = step ?? shown;

  // The password and the error go at once: the password step closes before the code step opens
  const close = () => {
    setStep(null);
    setValue('');
    setError(undefined);
  };

  // The state of a link stays while the dialog fades out, and goes when an action starts again: every opening of the dialog
  // comes from start()
  const reset = () => {
    setLinkSent(false);
    setLinkStatus(null);
    setProvedMeanwhile(false);
  };

  // The buttons of the dialog still answer while it fades out. A click there does nothing: the render after the close has no
  // step, and its buttons call the functions of that render
  const goOn = () => {
    if (step === null) {
      return;
    }
    close();
    onConfirm();
  };

  // The question before the action did not come: the action did not start, and no dialog says why. It is the second argument of
  // then(): an error of the action itself is not a failure of the question
  const notStarted = (question: string) => (reason: FailedRequest) =>
    showToast({ severity: 'error', summary: wordsOfFailedRequest(reason, question), failedAction: question });

  const afterPassword = () => {
    if (!withSecondFactorCode) {
      onConfirm();
      return;
    }
    void axios.get(route(TWO_FACTOR_CODE_STATUS_URL)).then((response) => {
      actionWorked(ASK_FOR_CODE);
      if ((response.data as { confirmed?: boolean }).confirmed) {
        onConfirm();
      } else {
        setStep('code');
      }
    }, notStarted(ASK_FOR_CODE));
  };

  // The state of the proof as the server has it: a sign-in link opened in another tab proves this session too. On the page of another
  // account than the one of now (ADR 0107) there is nothing to prove
  const askProof = (): Promise<boolean> =>
    axios
      .get(route(ACTION_PROOF_STATUS_URL))
      .then((response) => provedNow({ ...(proof ?? EMPTY_PROOF), ...(response.data as Partial<ActionProofState>) }))
      .catch((reason: FailedRequest) => {
        if (accountOfRefusal(reason.response?.data) !== undefined) {
          throw reason;
        }
        return proof ? provedNow(proof) : false;
      });

  // While the dialog waits for a new sign-in, the tab asks the server again when it gets the focus back
  useEffect(() => {
    if (step !== 'sign-in') {
      return undefined;
    }
    const onFocus = () => {
      void askProof().then(
        (proved) => setProvedMeanwhile(proved),
        () => undefined,
      );
    };
    window.addEventListener('focus', onFocus);
    return () => window.removeEventListener('focus', onFocus);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [step]);

  const start = (action: () => void) => {
    pending.current = action;
    reset();
    if (proof && proof.kind !== 'password') {
      void askProof().then((proved) => {
        if (proved) {
          onConfirm();
        } else {
          setStep('sign-in');
        }
      }, notStarted(ASK_FOR_SIGN_IN));
      return;
    }
    void axios.get(route(PASSWORD_CONFIRMATION_URL)).then((response) => {
      actionWorked(ASK_FOR_PASSWORD);
      if ((response.data as { confirmed?: boolean }).confirmed) {
        afterPassword();
      } else {
        setStep('password');
      }
    }, notStarted(ASK_FOR_PASSWORD));
  };

  const failed = (reason: FailedRequest, field: 'password' | 'code') => {
    setProcessing(false);
    // The server ends the session at its fifth wrong password in 15 minutes (401): the sign-in page says why
    // For the page of another account, the message beside the page says it, and the words of the page stay
    if (typeof accountOfRefusal(reason.response?.data) === 'string') {
      close();
      return;
    }
    if (reason.response?.status === HttpStatus.UNAUTHORIZED) {
      close();
      // The words of a form of the page cannot be saved any more: a question about them would only hide why (#1580)
      leaveWithoutQuestion(route(LOGIN_URL));
      return;
    }
    // Without an error of the field, the server did not look at it: nobody knows whether it is right
    setError(
      fieldErrors((reason.response?.data as { errors?: unknown } | undefined)?.errors)[field]?.[0] ??
        wordsOfFailedRequest(reason, `check the ${field}`),
    );
    input.current?.focus();
  };

  const confirm = () => {
    // A click while the dialog fades out (see goOn)
    if (step === null) {
      return;
    }
    setProcessing(true);
    if (step === 'code') {
      void axios.post(route(TWO_FACTOR_CODE_CONFIRM_URL), { code: value }).then(
        () => {
          setProcessing(false);
          close();
          onConfirm();
        },
        (reason: FailedRequest) => failed(reason, 'code'),
      );
      return;
    }
    void axios.post(route(PASSWORD_CONFIRM_URL), { password: value }).then(
      () => {
        setProcessing(false);
        close();
        afterPassword();
      },
      (reason: FailedRequest) => failed(reason, 'password'),
    );
  };

  const signInAgain = () => {
    // A click while the dialog fades out (see goOn)
    if (step === null) {
      return;
    }
    if (proof?.kind === 'sign_in') {
      // The server answers with the address of the provider, as a full page visit. Busy once the request goes: a page with words that are
      // not saved asks first, and "Keep editing" stops it before that (#1580)
      router.post(
        route(OIDC_CONFIRM_URL),
        { return: returnTo },
        { ...inWords('start the new sign-in'), onStart: () => setProcessing(true), onFinish: () => setProcessing(false) },
      );
      return;
    }
    setProcessing(true);
    router.post(
      route(LOGIN_LINK_CONFIRM_URL),
      { return: returnTo },
      {
        ...inWords('send the link'),
        preserveScroll: true,
        // The words of the server: the link went, a link went a moment ago, or the account got all its links of the day
        onSuccess: (page) => {
          const answer = (page.props as { actionProof?: Partial<ActionProofState> }).actionProof;
          setLinkSent(true);
          setLinkStatus(answer?.status ?? null);
          setError(answer?.error ?? undefined);
        },
        // The message of the application says that the page was open for too long (LostConnection)
        onError: (errors) => setError(errors['proof'] ?? (EXPIRED_FORM_ERROR in errors ? undefined : couldNot('send the link'))),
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
      title={view === 'code' ? 'Enter a code' : view === 'sign-in' ? 'Confirm it is you' : title}
      description={
        view === 'code'
          ? 'For your security, enter a code of your authenticator app or a recovery code.'
          : view === 'sign-in'
            ? signInDescription
            : content
      }
      footer={
        // Each step has its own buttons (the keys): a button of one step never becomes a button of another step. So the
        // button that was clicked never becomes the submit button of the password form, which the browser would submit right
        // after the click (#1775)
        view === 'sign-in' ? (
          <Fragment key="sign-in">
            <Button variant="secondary" onClick={close}>
              {linkSent || provedMeanwhile ? 'Close' : 'Cancel'}
            </Button>
            {provedMeanwhile ? (
              <Button onClick={goOn}>Continue</Button>
            ) : (
              !linkSent && (
                <Button onClick={signInAgain} loading={processing}>
                  {proof?.kind === 'sign_in' ? `Confirm with ${providerLabel}` : 'Send me a link'}
                </Button>
              )
            )}
          </Fragment>
        ) : (
          <Fragment key="password">
            <Button variant="secondary" onClick={close}>
              Cancel
            </Button>
            <Button type="submit" form="confirm-password-form" loading={processing}>
              {view === 'code' ? 'Confirm' : button}
            </Button>
          </Fragment>
        )
      }
    >
      {view === 'sign-in' ? (
        <>
          {provedMeanwhile ? (
            <p role="status" className="text-sm font-medium text-success">
              You confirmed it is you. Choose &ldquo;Continue&rdquo; to go on.
            </p>
          ) : (
            linkStatus && (
              <p role="status" className="text-sm font-medium text-success">
                {linkStatus}
              </p>
            )
          )}
          {/* A refusal of the server: the reason of a refused new sign-in at the provider, with the way out, or of a link */}
          {!provedMeanwhile && <InputError message={error ?? proof?.error ?? undefined} />}
        </>
      ) : (
        <form
          id="confirm-password-form"
          onSubmit={(event) => {
            event.preventDefault();
            confirm();
          }}
        >
          {view === 'code' ? (
            <FormField id="confirm-code" label="Code" error={error}>
              {(field) => (
                <TextInput
                  {...field}
                  ref={input}
                  icon={<FaKey />}
                  value={value}
                  onChange={(event) => setValue(event.target.value)}
                  autoComplete="one-time-code"
                  autoFocus
                />
              )}
            </FormField>
          ) : (
            <FormField id="confirm-password" label="Password" error={error}>
              {(field) => (
                <PasswordInput
                  {...field}
                  ref={input}
                  icon={<FaLock />}
                  value={value}
                  onChange={(event) => setValue(event.target.value)}
                  autoComplete="current-password"
                  autoFocus
                />
              )}
            </FormField>
          )}
        </form>
      )}
    </Dialog>
  );

  return { start, dialog };
}

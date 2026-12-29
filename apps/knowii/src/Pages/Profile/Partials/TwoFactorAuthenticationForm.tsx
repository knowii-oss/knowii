import { useRef, useState } from 'react';
import axios from 'axios';
import { router, useForm } from '@inertiajs/react';
import { useRoute } from 'ziggy-js';
import {
  TWO_FACTOR_CONFIRM_URL,
  TWO_FACTOR_DISABLE_URL,
  TWO_FACTOR_ENABLE_URL,
  TWO_FACTOR_QR_CODE_URL,
  TWO_FACTOR_RECOVERY_CODES_URL,
  TWO_FACTOR_REGENERATE_RECOVERY_CODES_URL,
  TWO_FACTOR_SECRET_KEY_URL,
  actionWorked,
  useAppData,
  useTypedPage,
} from '@knowii/common';
import { FaKey } from 'react-icons/fa';
import ActionSection from '@/Components/ActionSection';
import ConfirmsPassword from '@/Components/ConfirmsPassword';
import { Button, FormField, TextInput, useFocusAfterRender } from '@/Components/ui';
import type { FailedRequest } from '@/refusal-words';
import { wordsOfFailedRequest } from '@/refusal-words';
import { inWords } from '@/visit-action';

interface Props {
  requiresConfirmation: boolean;
}

// What the form loads or makes, in the words of a failure
const LOAD_SET_UP = 'load the code to scan';
const LOAD_RECOVERY_CODES = 'load the recovery codes';
const MAKE_RECOVERY_CODES = 'make new recovery codes';

export const RECOVERY_CODES_NOT_SHOWN = 'Your new recovery codes are ready, but we could not show them. Choose "Show the recovery codes".';

/**
 * Two-factor authentication (#690) on top of Fortify: turn it on (QR code and setup key), confirm it with a code, see
 * and renew the recovery codes, turn it off. Every step asks for the password first (ConfirmsPassword), and the steps of a
 * second factor that is on ask for a code of it too (ADR 0078).
 */
export default function TwoFactorAuthenticationForm({ requiresConfirmation }: Props) {
  const route = useRoute();
  const page = useTypedPage();
  const { showToast } = useAppData();
  const user = page.props.auth.user;
  // Turned on but never confirmed (the page was left during the setup): finish it or cancel it
  const unfinished = requiresConfirmation && user?.two_factor_enabled === true && !user.two_factor_confirmed_at;
  const [enabling, setEnabling] = useState(false);
  const [disabling, setDisabling] = useState(false);
  const [confirming, setConfirming] = useState(unfinished);
  const [qrCode, setQrCode] = useState<string | null>(null);
  const [setupKey, setSetupKey] = useState<string | null>(null);
  const [recoveryCodes, setRecoveryCodes] = useState<string[]>([]);
  const confirmationForm = useForm({ code: '' });
  const codeInput = useRef<HTMLInputElement>(null);
  const showCodesButton = useRef<HTMLButtonElement>(null);
  const focusAfterRender = useFocusAfterRender();

  const twoFactorEnabled = !enabling && user?.two_factor_enabled === true;

  // The server ends a set-up that waits for its code when the profile page loads again (Jetstream), also after the save of
  // another form: its QR code, its key and its recovery codes are worth nothing then, and go. "Turn on" empties the code
  if (user?.two_factor_enabled !== true && (confirming || qrCode !== null || setupKey !== null || recoveryCodes.length > 0)) {
    setConfirming(false);
    setQrCode(null);
    setSetupKey(null);
    setRecoveryCodes([]);
  }

  const loadRecoveryCodes = () =>
    axios.get<string[]>(route(TWO_FACTOR_RECOVERY_CODES_URL)).then((response) => {
      actionWorked(LOAD_RECOVERY_CODES);
      return response.data;
    });
  const notDone = (action: string) => (reason: FailedRequest) =>
    showToast({ severity: 'error', summary: wordsOfFailedRequest(reason, action), failedAction: action });

  // All of it or nothing: without the QR code, the button "Show the QR code" stays for the next try
  const loadSetUp = () =>
    Promise.all([
      axios.get<{ svg: string }>(route(TWO_FACTOR_QR_CODE_URL)),
      axios.get<{ secretKey: string }>(route(TWO_FACTOR_SECRET_KEY_URL)),
      loadRecoveryCodes(),
    ]).then(([qr, key, codes]) => {
      actionWorked(LOAD_SET_UP);
      setQrCode(qr.data.svg);
      setSetupKey(key.data.secretKey);
      setRecoveryCodes(codes);
    }, notDone(LOAD_SET_UP));
  const showRecoveryCodes = () => loadRecoveryCodes().then(setRecoveryCodes, notDone(LOAD_RECOVERY_CODES));

  const enable = () => {
    setEnabling(true);
    // A new set-up starts with an empty field, also after "Cancel" or "Turn off". Not reset(): after a success, the form of
    // Inertia keeps the sent code as its first value
    confirmationForm.setData('code', '');
    confirmationForm.clearErrors();
    router.post(
      route(TWO_FACTOR_ENABLE_URL),
      {},
      {
        ...inWords('turn on two-factor authentication'),
        preserveScroll: true,
        onSuccess: () => void loadSetUp(),
        onFinish: () => {
          setEnabling(false);
          setConfirming(requiresConfirmation);
        },
      },
    );
  };

  const confirm = () => {
    confirmationForm.post(route(TWO_FACTOR_CONFIRM_URL), {
      ...inWords('check the code'),
      errorBag: 'confirmTwoFactorAuthentication',
      preserveScroll: true,
      preserveState: true,
      onSuccess: () => {
        setConfirming(false);
        setQrCode(null);
        setSetupKey(null);
        showToast({ severity: 'success', summary: 'Two-factor authentication is on' });
      },
      // The set-up goes on after a wrong code: the next code that the member types takes the place of the wrong one
      onError: () => {
        codeInput.current?.focus();
        codeInput.current?.select();
      },
    });
  };

  const regenerateRecoveryCodes = () => {
    void axios.post(route(TWO_FACTOR_REGENERATE_RECOVERY_CODES_URL)).then(() => {
      actionWorked(MAKE_RECOVERY_CODES);
      return loadRecoveryCodes().then(setRecoveryCodes, () => {
        // The new codes are there, so the ones on the screen open nothing any more
        setRecoveryCodes([]);
        focusAfterRender(() => showCodesButton.current);
        showToast({ severity: 'error', summary: RECOVERY_CODES_NOT_SHOWN, failedAction: LOAD_RECOVERY_CODES });
      });
    }, notDone(MAKE_RECOVERY_CODES));
  };

  const disable = () => {
    setDisabling(true);
    router.delete(route(TWO_FACTOR_DISABLE_URL), {
      ...inWords('turn off two-factor authentication'),
      preserveScroll: true,
      onSuccess: () => {
        setConfirming(false);
        setQrCode(null);
        setSetupKey(null);
        setRecoveryCodes([]);
        showToast({ severity: 'success', summary: 'Two-factor authentication is off' });
      },
      onFinish: () => setDisabling(false),
    });
  };

  const status = twoFactorEnabled && !confirming ? 'on' : confirming ? 'finishing' : 'off';

  return (
    <ActionSection
      title="Two-factor authentication"
      description="A code from an authenticator app on your phone, asked at each sign-in, after your password."
    >
      <h3 className="text-lg font-bold" aria-live="polite">
        {status === 'on' && 'Two-factor authentication is on.'}
        {status === 'finishing' && 'Finish turning on two-factor authentication.'}
        {status === 'off' && 'Two-factor authentication is off.'}
      </h3>
      <p className="mt-2 max-w-xl text-sm text-muted">
        At each sign-in, you enter a code from an authenticator app (for example Aegis, 2FAS or 1Password) after your password.
      </p>

      {qrCode && (
        <div className="mt-4 flex flex-col gap-4">
          <p className="max-w-xl text-sm">
            {confirming
              ? 'Scan this QR code with your authenticator app, or enter the setup key. Then enter the code that the app shows.'
              : 'Two-factor authentication is on. Scan this QR code with your authenticator app, or enter the setup key.'}
          </p>
          {/* An image, not markup: the SVG of the server never runs in the page. The white edge stays in forced colors: a
              camera needs it around the code */}
          <img
            src={`data:image/svg+xml;base64,${btoa(qrCode)}`}
            alt="QR code to scan with your authenticator app"
            className="size-48 rounded-lg bg-white p-2 forced-color-adjust-none"
          />
          {setupKey && (
            <p className="text-sm">
              Setup key: <code className="font-mono font-bold select-all">{setupKey}</code>
            </p>
          )}
          {confirming && (
            <form
              className="flex max-w-xs flex-col gap-2"
              onSubmit={(event) => {
                event.preventDefault();
                confirm();
              }}
            >
              <FormField id="two-factor-code" label="Code" error={confirmationForm.errors.code}>
                {(field) => (
                  <TextInput
                    {...field}
                    ref={codeInput}
                    inputMode="numeric"
                    autoFocus
                    autoComplete="one-time-code"
                    value={confirmationForm.data.code}
                    onChange={(event) => confirmationForm.setData('code', event.target.value)}
                  />
                )}
              </FormField>
            </form>
          )}
        </div>
      )}

      {recoveryCodes.length > 0 && !confirming && (
        <div className="mt-4 flex flex-col gap-2">
          <p className="max-w-xl text-sm">
            Keep these recovery codes in a password manager. Each one lets you sign in once if you lose your phone.
          </p>
          <ul aria-label="Recovery codes" className="grid max-w-xl gap-1 rounded-lg bg-well p-4 font-mono text-sm">
            {recoveryCodes.map((code) => (
              <li key={code}>{code}</li>
            ))}
          </ul>
        </div>
      )}

      <div className="mt-5 flex flex-wrap gap-3">
        {!twoFactorEnabled ? (
          <ConfirmsPassword onConfirm={enable}>
            {(start) => (
              <Button loading={enabling} leftIcon={<FaKey aria-hidden="true" />} onClick={start}>
                Turn on
              </Button>
            )}
          </ConfirmsPassword>
        ) : (
          <>
            {confirming && !qrCode && (
              <ConfirmsPassword onConfirm={() => void loadSetUp()}>
                {(start) => <Button onClick={start}>Show the QR code</Button>}
              </ConfirmsPassword>
            )}
            {confirming && qrCode && (
              <ConfirmsPassword onConfirm={confirm}>
                {(start) => (
                  <Button loading={confirmationForm.processing} onClick={start}>
                    Confirm
                  </Button>
                )}
              </ConfirmsPassword>
            )}
            {recoveryCodes.length > 0 && !confirming && (
              <ConfirmsPassword withSecondFactorCode onConfirm={regenerateRecoveryCodes}>
                {(start) => (
                  <Button variant="secondary" onClick={start}>
                    New recovery codes
                  </Button>
                )}
              </ConfirmsPassword>
            )}
            {recoveryCodes.length === 0 && !confirming && (
              <ConfirmsPassword withSecondFactorCode onConfirm={() => void showRecoveryCodes()}>
                {(start) => (
                  <Button ref={showCodesButton} variant="secondary" onClick={start}>
                    Show the recovery codes
                  </Button>
                )}
              </ConfirmsPassword>
            )}
            <ConfirmsPassword withSecondFactorCode onConfirm={disable}>
              {(start) => (
                <Button variant={confirming ? 'secondary' : 'danger'} loading={disabling} onClick={start}>
                  {confirming ? 'Cancel' : 'Turn off'}
                </Button>
              )}
            </ConfirmsPassword>
          </>
        )}
      </div>
    </ActionSection>
  );
}

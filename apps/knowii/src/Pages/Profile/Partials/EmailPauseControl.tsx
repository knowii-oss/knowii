import { useCallback, useEffect, useId, useRef, useState } from 'react';
import type { ApiResult, NotificationEmailPause, NotificationEmailSettings } from '@knowii/common';
import { knowiiApiClient, NOTIFICATION_EMAIL_PAUSES } from '@knowii/common';
import { EMAIL_SETTINGS_WORDS } from '@/Components/Notifications/email-settings-words';
import { Button, useFocusAfterRender } from '@/Components/ui';
import type { EmailSettingsPartProps } from './EmailSettingsForm';

// How often an open page looks if the pause is over
const CHECK_MS = 60_000;

export interface EmailPauseControlProps extends EmailSettingsPartProps {
  // The zone of the end of the pause: the one of the account, or of the instance
  zone: string;
}

/**
 * "Pause all email" (#1393, design 5.9 point 5): two weeks or one month. During a pause, its end and "End the pause". The
 * buttons take the place of each other, so the focus goes to the first button that is there after the action, unless the
 * member moved on. A pause that ends while the page is open gives the pauses back.
 */
export function EmailPauseControl({ settings, onChange, onStatus, reasonId, zone }: EmailPauseControlProps) {
  const id = useId();
  const [busy, setBusy] = useState<NotificationEmailPause | 'end' | null>(null);
  const [failed, setFailed] = useState(false);
  const running = useRef(false);
  const buttons = useRef<HTMLDivElement>(null);
  const focusAfterRender = useFocusAfterRender();
  const [now, setNow] = useState(() => Date.now());
  const pausedUntil = settings.paused_until;
  const until = pausedUntil !== null && Date.parse(pausedUntil) > now ? pausedUntil : null;

  // The new buttons get the focus only from the button that goes away
  const keepFocus = useCallback(() => {
    if (buttons.current?.contains(document.activeElement)) {
      focusAfterRender(() => buttons.current?.querySelector('button'));
    }
  }, [focusAfterRender]);

  useEffect(() => {
    if (until === null) {
      return undefined;
    }
    const timer = setInterval(() => {
      if (Date.parse(until) <= Date.now()) {
        keepFocus();
        setNow(Date.now());
      }
    }, CHECK_MS);
    return () => clearInterval(timer);
  }, [until, keepFocus]);

  const run = async (
    action: NotificationEmailPause | 'end',
    request: () => Promise<ApiResult<NotificationEmailSettings>>,
    done: (answer: NotificationEmailSettings) => string,
  ) => {
    if (running.current || reasonId !== undefined) {
      return;
    }
    running.current = true;
    setBusy(action);
    setFailed(false);
    const result = await request();
    running.current = false;
    setBusy(null);
    if (!result.ok) {
      setFailed(true);
      return;
    }
    keepFocus();
    onChange({ paused_until: result.data.paused_until });
    onStatus(done(result.data));
  };

  const unavailable = { 'aria-disabled': reasonId !== undefined || undefined, 'aria-describedby': reasonId };

  return (
    <section aria-labelledby={id}>
      <h3 id={id} className="text-base font-extrabold">
        {EMAIL_SETTINGS_WORDS.pauseTitle}
      </h3>
      <p className="mt-1 text-sm wrap-anywhere">
        {until === null ? EMAIL_SETTINGS_WORDS.pauseText : EMAIL_SETTINGS_WORDS.pausedUntil(until, zone)}
      </p>
      <div ref={buttons} className="mt-3 flex flex-wrap gap-3">
        {until === null ? (
          NOTIFICATION_EMAIL_PAUSES.map((duration) => (
            <Button
              key={duration}
              variant="secondary"
              wraps
              loading={busy === duration}
              className="max-md:min-h-11"
              onClick={() =>
                void run(
                  duration,
                  () => knowiiApiClient.notifications.pauseEmail(duration),
                  (answer) => (answer.paused_until === null ? '' : EMAIL_SETTINGS_WORDS.pausedUntil(answer.paused_until, zone)),
                )
              }
              {...unavailable}
            >
              {EMAIL_SETTINGS_WORDS.pauses[duration]}
            </Button>
          ))
        ) : (
          <Button
            key="end"
            variant="secondary"
            wraps
            loading={busy === 'end'}
            className="max-md:min-h-11"
            onClick={() =>
              void run(
                'end',
                () => knowiiApiClient.notifications.endEmailPause(),
                () => EMAIL_SETTINGS_WORDS.pauseEnded,
              )
            }
            {...unavailable}
          >
            {EMAIL_SETTINGS_WORDS.endPause}
          </Button>
        )}
      </div>
      {failed && (
        <p role="alert" className="mt-2 text-sm text-danger-text">
          {EMAIL_SETTINGS_WORDS.notSaved}
        </p>
      )}
    </section>
  );
}

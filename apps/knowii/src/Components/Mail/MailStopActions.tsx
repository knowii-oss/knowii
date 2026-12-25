import { useRef, useState } from 'react';
import type { ApiResult, NotificationEmailSettings } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import { MAIL_STOP_WORDS } from '@/Components/Mail/mail-stop-words';
import { EMAIL_SETTINGS_WORDS } from '@/Components/Notifications/email-settings-words';
import { Button } from '@/Components/ui';

export interface MailStopActionsProps {
  // The community of the email, or null for an email about several communities
  communityCuid: string | null;
}

type Action = 'two_weeks' | 'one_month' | 'community';

// The person is not in the community any more, or the community is gone
const NO_COMMUNITY_STATUSES: readonly number[] = [403, 404];

/**
 * What else a member can do after a stop (#1393, ADR 0084, design 5.6 point 8): pause all email for 2 weeks or 1 month, and
 * stop all email from the community of the email. The page shows it only to the reader who is signed in to the account of the
 * link, and each button calls the API with the session of this reader: the signature of the link proves nothing here. The
 * page does not name the community. The buttons stay, so the focus stays on the one that was pressed. The status region
 * says the result, and an error is an alert.
 */
export function MailStopActions({ communityCuid }: MailStopActionsProps) {
  const [busy, setBusy] = useState<Action | null>(null);
  const [result, setResult] = useState('');
  const [error, setError] = useState('');
  // One call at a time: a second press does nothing
  const running = useRef(false);

  const run = async (
    action: Action,
    request: () => Promise<ApiResult<NotificationEmailSettings>>,
    done: (settings: NotificationEmailSettings) => string,
  ) => {
    if (running.current) {
      return;
    }
    running.current = true;
    setBusy(action);
    setResult('');
    setError('');
    const answer = await request();
    running.current = false;
    setBusy(null);
    if (answer.ok) {
      setResult(done(answer.data));
    } else {
      setError(
        action === 'community' && NO_COMMUNITY_STATUSES.includes(answer.status) ? MAIL_STOP_WORDS.noCommunity : MAIL_STOP_WORDS.failed,
      );
    }
  };

  const pause = (duration: 'two_weeks' | 'one_month') =>
    run(
      duration,
      () => knowiiApiClient.notifications.pauseEmail(duration),
      (settings) =>
        settings.paused_until === null
          ? ''
          : `${EMAIL_SETTINGS_WORDS.pausedUntil(settings.paused_until, settings.time_zone)} ${MAIL_STOP_WORDS.changeInSettings}`,
    );

  const stopCommunity = (cuid: string) =>
    run(
      'community',
      () => knowiiApiClient.notifications.stopCommunityEmail(cuid),
      () => `${MAIL_STOP_WORDS.communityStopped} ${MAIL_STOP_WORDS.changeInSettings}`,
    );

  const buttonClasses = 'h-auto min-h-11 py-2 text-left whitespace-normal';

  return (
    <section aria-labelledby="mail-stop-more" className="mt-4 flex flex-col gap-3 border-t border-border pt-6">
      <h2 id="mail-stop-more" className="text-lg font-bold">
        {MAIL_STOP_WORDS.moreTitle}
      </h2>
      <div className="flex flex-col items-start gap-3">
        <Button variant="secondary" loading={busy === 'two_weeks'} onClick={() => void pause('two_weeks')} className={buttonClasses}>
          {MAIL_STOP_WORDS.pauseTwoWeeks}
        </Button>
        <Button variant="secondary" loading={busy === 'one_month'} onClick={() => void pause('one_month')} className={buttonClasses}>
          {MAIL_STOP_WORDS.pauseOneMonth}
        </Button>
        {communityCuid !== null && (
          <Button
            variant="secondary"
            loading={busy === 'community'}
            onClick={() => void stopCommunity(communityCuid)}
            className={buttonClasses}
          >
            {MAIL_STOP_WORDS.stopCommunity}
          </Button>
        )}
      </div>
      <p role="status" className={result ? 'text-sm font-bold' : 'sr-only'}>
        {result}
      </p>
      {error && (
        <p role="alert" className="text-sm font-bold text-danger-text">
          {error}
        </p>
      )}
    </section>
  );
}

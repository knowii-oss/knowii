import { useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import type { NotificationEmailGroup } from '@knowii/common';
import { USER_NOTIFICATIONS_URL } from '@knowii/common';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import { MAIL_STOP_WORDS } from '@/Components/Mail/mail-stop-words';
import { MailStopActions } from '@/Components/Mail/MailStopActions';
import { Button, LinkButton, PageHeading } from '@/Components/ui';
import { PAGE_NAMES } from '@/page-names';

export type MailStopState = 'confirm' | 'done' | 'undone' | 'invalid';

interface Props {
  // WARNING: aligned with MailStopController.php
  state: MailStopState;
  // The groups of the link. Empty for a link that is not valid
  groups: readonly NotificationEmailGroup[];
  // The signed addresses of the stop (the confirm state) and of the undo (the done state), else null
  stopUrl: string | null;
  undoUrl: string | null;
  // The done state only: the reader is signed in to the account of the link, and the community of the email for this reader
  ownAccount: boolean;
  communityCuid: string | null;
}

const HTTP_GONE = 410;

/**
 * The address of the page after an action, from the answer of the server, or null
 */
const nextOf = (body: unknown): string | null =>
  typeof body === 'object' && body !== null && 'next' in body && typeof body.next === 'string' ? body.next : null;

/**
 * The page of the stop link of a notification email (#1478, ADR 0054, design 5.6 point 8 and 8.3 point 3). It opens
 * without a sign-in: the signature of the address is the proof. A GET changes nothing: the confirm state has one button,
 * and a link shows this state each time that it is opened, for every account (#1393, ADR 0084). The button sends the POST of
 * the page (`source=page`), and the answer holds the address of the next state: what stopped and what still arrives, with
 * "Undo" for 24 hours. The page names no person, no address and no community, because the link can be forwarded. The state is
 * in text, never only in a color or an icon. After an action, the heading of the new state gets the focus. A failed POST
 * shows an alert and keeps the focus on the button. A reader who is signed in to the account of the link also gets the pause
 * and the stop of the community (`MailStopActions`); every other reader gets "Notification settings", which asks for a sign-in.
 */
export default function MailStop({ state, groups, stopUrl, undoUrl, ownAccount, communityCuid }: Props) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  // A POST that is in flight: a second click or Enter does nothing
  const running = useRef(false);
  const heading = useRef<HTMLHeadingElement>(null);

  // The button of the action is gone with its state: the heading says what the action did
  useEffect(() => {
    if (state === 'done' || state === 'undone') {
      heading.current?.focus();
    }
  }, [state]);

  const post = async (url: string | null) => {
    if (running.current || url === null) {
      return;
    }
    running.current = true;
    setBusy(true);
    setError('');
    let next: string | null = null;
    let gone = false;
    try {
      const response = await fetch(url, {
        method: 'POST',
        body: new URLSearchParams({ source: 'page' }),
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
      });
      gone = response.status === HTTP_GONE;
      next = response.ok ? nextOf(await response.json()) : null;
    } catch {
      next = null;
    }
    running.current = false;
    setBusy(false);
    if (next !== null) {
      router.visit(next);
    } else {
      setError(gone ? MAIL_STOP_WORDS.undoTooLate : MAIL_STOP_WORDS.failed);
    }
  };

  const title =
    state === 'invalid'
      ? MAIL_STOP_WORDS.invalidTitle
      : state === 'confirm'
        ? MAIL_STOP_WORDS.confirmTitle(groups)
        : state === 'done'
          ? MAIL_STOP_WORDS.doneTitle(groups)
          : MAIL_STOP_WORDS.undoneTitle(groups);
  const settingsLink = (
    <LinkButton href={route(USER_NOTIFICATIONS_URL)} variant="secondary" className="touch-target">
      {PAGE_NAMES.notificationSettings}
    </LinkButton>
  );

  return (
    <AppLayout
      browserPageTitle={title}
      breadcrumbItems={[{ label: title }]}
      breadcrumbHome={breadcrumbHome()}
      titleInContent
      contentWidth="form"
    >
      <section aria-labelledby="mail-stop-title" className="mx-auto mt-6 flex max-w-3xl flex-col gap-4">
        <PageHeading ref={heading} id="mail-stop-title" tabIndex={-1}>
          {title}
        </PageHeading>

        {state === 'confirm' && (
          <>
            <p className="text-base">{MAIL_STOP_WORDS.confirmText}</p>
            <div>
              {/* The names of several groups are longer than a phone is wide */}
              <Button
                variant="primary"
                loading={busy}
                onClick={() => void post(stopUrl)}
                className="h-auto min-h-11 py-2 whitespace-normal"
              >
                {MAIL_STOP_WORDS.confirmButton(groups)}
              </Button>
            </div>
          </>
        )}

        {state === 'done' && (
          <>
            <p className="text-base">{MAIL_STOP_WORDS.doneEveryCommunity(groups)}</p>
            <p className="text-base">{MAIL_STOP_WORDS.doneStillArrives}</p>
            <div className="flex flex-wrap items-center gap-3">
              <Button variant="primary" loading={busy} onClick={() => void post(undoUrl)} className="touch-target">
                {MAIL_STOP_WORDS.undo}
              </Button>
              {settingsLink}
            </div>
          </>
        )}

        {state === 'undone' && (
          <>
            <p className="text-base">{MAIL_STOP_WORDS.undoneText}</p>
            <div>{settingsLink}</div>
          </>
        )}

        {state === 'invalid' && (
          <>
            <p className="text-base">{MAIL_STOP_WORDS.invalidText}</p>
            <div>{settingsLink}</div>
          </>
        )}

        {error && (
          <p role="alert" className="text-sm font-bold text-danger-text">
            {error}
          </p>
        )}

        {state === 'done' && ownAccount && <MailStopActions communityCuid={communityCuid} />}
      </section>
    </AppLayout>
  );
}

import { useEffect, useId, useState } from 'react';
import type { NotificationEmailSettings } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import { EMAIL_SETTINGS_WORDS } from '@/Components/Notifications/email-settings-words';
import { Callout } from '@/Components/ui';
import { EmailGroupSwitches } from './EmailGroupSwitches';
import { EmailPauseControl } from './EmailPauseControl';
import { EmailRhythmField } from './EmailRhythmField';
import { QuietHoursField } from './QuietHoursField';
import { StoppedCommunities } from './StoppedCommunities';

/**
 * What a part saved: only its own fields. The answers of two parts can come in another order than the calls, so a part never
 * writes the fields of another one
 */
export type EmailSettingsChange = Partial<Pick<NotificationEmailSettings, 'rhythm' | 'paused_until'>> & {
  quiet_hours?: Partial<NotificationEmailSettings['quiet_hours']>;
  groups?: Partial<NotificationEmailSettings['groups']>;
  // The community whose email is on again
  turnedOn?: string;
};

export interface EmailSettingsPartProps {
  settings: NotificationEmailSettings;
  onChange: (change: EmailSettingsChange) => void;
  // The status region of the page ("Saved")
  onStatus: (text: string) => void;
  // The id of the text that says why the choices are not available, or undefined when they are
  reasonId: string | undefined;
}

export interface EmailSettingsFormProps {
  // The time zone of the account, null when it is not known. A change on the page comes here with it
  timeZone: string | null;
  // The address of the account is verified
  verified: boolean;
  // The notification emails of the address stopped after a report of the mail provider (`EmailStatusBox`)
  suppressed: boolean;
  onStatus: (text: string) => void;
}

/**
 * "Email" of the notification settings (#1393, ADR 0084, design 5.9 and 9.6): when an email comes, what it is about, the quiet
 * hours, the pause, the communities whose email is stopped, and the emails that always come. A change is saved at once and the
 * page says "Saved". On an error the old value stays, and an alert next to the control says so.
 *
 * With an address that gets no email, the choices stay readable and in the tab order (`aria-disabled`), and a text says why
 * nothing goes. An address that is not verified cannot read the API, so only the text shows.
 */
export function EmailSettingsForm({ timeZone, verified, suppressed, onStatus }: EmailSettingsFormProps) {
  const id = useId();
  const [settings, setSettings] = useState<NotificationEmailSettings | null>(null);
  const [loadFailed, setLoadFailed] = useState(false);

  useEffect(() => {
    if (!verified) {
      return undefined;
    }
    const controller = new AbortController();
    void knowiiApiClient.notifications.emailSettings(controller.signal).then((result) => {
      if (controller.signal.aborted) {
        return;
      }
      if (result.ok) {
        setSettings(result.data);
      } else {
        setLoadFailed(true);
      }
    });
    return () => controller.abort();
  }, [verified]);

  if (!verified) {
    return <Callout tone="warning">{EMAIL_SETTINGS_WORDS.notVerified}</Callout>;
  }
  if (loadFailed) {
    return <p role="alert">{EMAIL_SETTINGS_WORDS.loadFailed}</p>;
  }
  if (settings === null) {
    return (
      <p aria-busy="true" className="text-sm text-muted">
        {EMAIL_SETTINGS_WORDS.loading}
      </p>
    );
  }

  const change = ({ quiet_hours, groups, turnedOn, ...fields }: EmailSettingsChange) =>
    setSettings(
      (current) =>
        current && {
          ...current,
          ...fields,
          quiet_hours: { ...current.quiet_hours, ...quiet_hours },
          groups: { ...current.groups, ...groups },
          stopped_communities: current.stopped_communities.filter((community) => community.cuid !== turnedOn),
        },
    );
  const zone = timeZone ?? settings.time_zone;
  const part: EmailSettingsPartProps = { settings, onChange: change, onStatus, reasonId: suppressed ? `${id}-reason` : undefined };

  return (
    <div className="flex flex-col gap-8">
      {suppressed && (
        <Callout tone="warning" id={`${id}-reason`}>
          {EMAIL_SETTINGS_WORDS.suppressed}
        </Callout>
      )}
      <EmailRhythmField {...part} />
      <EmailGroupSwitches {...part} />
      <QuietHoursField {...part} zone={zone} />
      <EmailPauseControl {...part} zone={zone} />
      <StoppedCommunities {...part} />
      <section aria-labelledby={`${id}-account`}>
        <h3 id={`${id}-account`} className="text-base font-extrabold">
          {EMAIL_SETTINGS_WORDS.accountTitle}
        </h3>
        <p className="mt-1 text-sm">{EMAIL_SETTINGS_WORDS.accountText}</p>
      </section>
    </div>
  );
}

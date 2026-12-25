import { useId, useState } from 'react';
import type { NotificationEmailSettings } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import { EMAIL_SETTINGS_WORDS } from '@/Components/Notifications/email-settings-words';
import { InputLabel, TextInput } from '@/Components/ui';
import type { EmailSettingsPartProps } from './EmailSettingsForm';
import { sendOutcome, useLatestSave } from './use-latest-save';

type QuietHours = NotificationEmailSettings['quiet_hours'];

const sameHours = (a: QuietHours, b: QuietHours) => a.from === b.from && a.until === b.until;

export interface QuietHoursFieldProps extends EmailSettingsPartProps {
  // The zone of the times: the one of the account, or of the instance
  zone: string;
}

/**
 * The quiet hours (#1393, design 6.7 and 9.6 point 3): two time fields in one fieldset, and the result as text with the zone.
 * A time is saved when the member leaves the field or presses Enter, not at each key: a time that is half typed is no choice.
 * On an error, or with no time in a field, the fields show the saved times again.
 */
export function QuietHoursField({ settings, onChange, onStatus, reasonId, zone }: QuietHoursFieldProps) {
  const id = useId();
  const saved = settings.quiet_hours;
  const [typed, setTyped] = useState(saved);
  const [error, setError] = useState('');
  const hours = useLatestSave(
    saved,
    async (next: QuietHours) => {
      const result = await knowiiApiClient.notifications.updateEmailSettings({ quiet_hours: next });
      if (result.ok) {
        onChange({ quiet_hours: result.data.quiet_hours });
      }
      return sendOutcome(result);
    },
    sameHours,
  );

  const commit = async () => {
    if (reasonId !== undefined || sameHours(typed, hours.value)) {
      return;
    }
    if (typed.from === '' || typed.until === '') {
      setTyped(hours.value);
      setError(EMAIL_SETTINGS_WORDS.quietNoTime);
      return;
    }
    setError('');
    const { outcome, value, sent } = await hours.save(typed);
    if (outcome === 'saved') {
      onStatus(EMAIL_SETTINGS_WORDS.saved);
    } else if (outcome === 'refused') {
      // Only what was refused goes back: a time that the member typed since stays
      setTyped((now) => ({
        from: now.from === sent.from ? value.from : now.from,
        until: now.until === sent.until ? value.until : now.until,
      }));
      setError(EMAIL_SETTINGS_WORDS.notSaved);
    }
  };

  const field = (name: keyof QuietHours, label: string) => (
    <div className="min-w-0">
      <InputLabel htmlFor={`${id}-${name}`}>{label}</InputLabel>
      <TextInput
        id={`${id}-${name}`}
        type="time"
        wrapperClassName="mt-1"
        value={typed[name]}
        className={reasonId === undefined ? undefined : 'cursor-not-allowed opacity-60'}
        readOnly={reasonId !== undefined}
        aria-disabled={reasonId !== undefined || undefined}
        aria-describedby={`${id}-result${reasonId === undefined ? '' : ` ${reasonId}`}`}
        onChange={(event) => setTyped({ ...typed, [name]: event.target.value })}
        onBlur={() => void commit()}
        onKeyDown={(event) => {
          if (event.key === 'Enter') {
            void commit();
          }
        }}
      />
    </div>
  );

  return (
    <fieldset className="min-w-0" aria-busy={hours.busy || undefined}>
      <legend className="mb-3 text-base font-extrabold">{EMAIL_SETTINGS_WORDS.quietLegend}</legend>
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        {field('from', EMAIL_SETTINGS_WORDS.quietFrom)}
        {field('until', EMAIL_SETTINGS_WORDS.quietUntil)}
      </div>
      <p id={`${id}-result`} className="mt-3 text-sm wrap-anywhere">
        {EMAIL_SETTINGS_WORDS.quietHours(saved, zone)}
      </p>
      {error && (
        <p role="alert" className="mt-2 text-sm text-danger-text">
          {error}
        </p>
      )}
    </fieldset>
  );
}

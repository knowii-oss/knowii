import { useEffect, useId, useRef, useState } from 'react';
import type { NotificationEmailSettings } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import { EMAIL_SETTINGS_WORDS } from '@/Components/Notifications/email-settings-words';
import { InputLabel, TextInput } from '@/Components/ui';
import type { EmailSettingsPartProps } from './EmailSettingsForm';
import type { SendOutcome } from './use-latest-save';
import { sendOutcome, useLatestSave } from './use-latest-save';

type TimeName = keyof NotificationEmailSettings['quiet_hours'];

const OTHER = { from: 'until', until: 'from' } as const;

export interface QuietHoursFieldProps extends EmailSettingsPartProps {
  // The zone of the times: the one of the account, or of the instance
  zone: string;
}

/**
 * One of the two times: its save, and what the member types until then (null: the field shows the value of the save)
 */
function useQuietTime(saved: string, send: (time: string) => Promise<SendOutcome>) {
  const [typed, setTyped] = useState<string | null>(null);
  const { value, busy, save, follow } = useLatestSave(saved, send);

  // The answer of the other time can bring another value: another tab changed it
  useEffect(() => follow(saved), [saved, follow]);

  return { typed, setTyped, value, busy, save };
}

/**
 * The quiet hours (#1393, design 6.7 and 9.6 point 3): two time fields in one fieldset, and the result as text with the zone.
 * A time is saved when the member leaves the field or presses Enter, not at each key: a time that is half typed is no choice.
 * Only that time is sent, so the page never writes an old value of the other one. On an error, or with no time in a field, the
 * field shows its saved time again.
 */
export function QuietHoursField({ settings, onChange, onStatus, reasonId, zone }: QuietHoursFieldProps) {
  const id = useId();
  const saved = settings.quiet_hours;
  const [error, setError] = useState('');
  // The starts and the ends of the requests of each time
  const moves = useRef({ from: 0, until: 0 });

  const sendTime = (name: TimeName) => async (time: string) => {
    moves.current[name] += 1;
    const movesOfOther = moves.current[OTHER[name]];
    const result = await knowiiApiClient.notifications.updateEmailSettings({ quiet_hours: { [name]: time } });
    moves.current[name] += 1;
    if (result.ok) {
      const hours = result.data.quiet_hours;
      // The answer has the other time too. It can be older than a save of that time that ran meanwhile
      const isNewest = movesOfOther === moves.current[OTHER[name]];
      onChange({ quiet_hours: isNewest ? hours : { [name]: hours[name] } });
    }
    return sendOutcome(result);
  };
  const times = { from: useQuietTime(saved.from, sendTime('from')), until: useQuietTime(saved.until, sendTime('until')) };

  const commit = async (name: TimeName) => {
    const { typed, setTyped, value, save } = times[name];
    if (reasonId !== undefined || typed === null) {
      return;
    }
    setTyped(null);
    if (typed === value) {
      return;
    }
    if (typed === '') {
      setError(EMAIL_SETTINGS_WORDS.quietNoTime);
      return;
    }
    setError('');
    const outcome = await save(typed);
    if (outcome === 'saved') {
      onStatus(EMAIL_SETTINGS_WORDS.saved);
    } else if (outcome === 'refused') {
      setError(EMAIL_SETTINGS_WORDS.notSaved);
    }
  };

  const field = (name: TimeName, label: string) => (
    <div className="min-w-0">
      <InputLabel htmlFor={`${id}-${name}`}>{label}</InputLabel>
      <TextInput
        id={`${id}-${name}`}
        type="time"
        wrapperClassName="mt-1"
        value={times[name].typed ?? times[name].value}
        className={reasonId === undefined ? undefined : 'cursor-not-allowed opacity-60'}
        readOnly={reasonId !== undefined}
        aria-disabled={reasonId !== undefined || undefined}
        aria-describedby={`${id}-result${reasonId === undefined ? '' : ` ${reasonId}`}`}
        onChange={(event) => times[name].setTyped(event.target.value)}
        onBlur={() => void commit(name)}
        onKeyDown={(event) => {
          if (event.key === 'Enter') {
            void commit(name);
          }
        }}
      />
    </div>
  );

  return (
    <fieldset className="min-w-0" aria-busy={times.from.busy || times.until.busy || undefined}>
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

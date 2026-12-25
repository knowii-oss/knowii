import { useId, useState } from 'react';
import type { NotificationEmailRhythm } from '@knowii/common';
import { knowiiApiClient, NOTIFICATION_EMAIL_RHYTHMS } from '@knowii/common';
import { EMAIL_SETTINGS_WORDS } from '@/Components/Notifications/email-settings-words';
import { Radio } from '@/Components/ui';
import type { EmailSettingsPartProps } from './EmailSettingsForm';
import { sendOutcome, useLatestSave } from './use-latest-save';

/**
 * "Email me when I am away" (#1393, design 5.9 point 5): three radios, each one described by what it does. A choice is saved at
 * once. The arrow keys can pass a radio quickly: the last choice counts.
 */
export function EmailRhythmField({ settings, onChange, onStatus, reasonId }: EmailSettingsPartProps) {
  const id = useId();
  const [failed, setFailed] = useState(false);
  const rhythm = useLatestSave(settings.rhythm, async (next: NotificationEmailRhythm) => {
    const result = await knowiiApiClient.notifications.updateEmailSettings({ rhythm: next });
    if (result.ok) {
      onChange({ rhythm: result.data.rhythm });
    }
    return sendOutcome(result);
  });

  const choose = async (next: NotificationEmailRhythm) => {
    if (reasonId !== undefined) {
      return;
    }
    setFailed(false);
    const { outcome } = await rhythm.save(next);
    if (outcome === 'saved') {
      onStatus(EMAIL_SETTINGS_WORDS.saved);
    } else if (outcome === 'refused') {
      setFailed(true);
    }
  };

  return (
    <fieldset className="flex min-w-0 flex-col gap-4" aria-busy={rhythm.busy || undefined}>
      <legend className="mb-3 text-base font-extrabold">{EMAIL_SETTINGS_WORDS.rhythmLegend}</legend>
      {NOTIFICATION_EMAIL_RHYTHMS.map((value) => {
        const hint = `${id}-${value}`;
        return (
          <label key={value} className="flex min-h-11 cursor-pointer items-start gap-3">
            <Radio
              name={id}
              value={value}
              checked={rhythm.value === value}
              onChange={() => void choose(value)}
              aria-labelledby={`${hint}-name`}
              aria-describedby={reasonId === undefined ? hint : `${hint} ${reasonId}`}
              aria-disabled={reasonId !== undefined || undefined}
            />
            <span className="min-w-0 wrap-anywhere">
              <span id={`${hint}-name`} className="font-bold">
                {EMAIL_SETTINGS_WORDS.rhythms[value].name}
              </span>
              <span id={hint} className="block text-sm text-muted">
                {EMAIL_SETTINGS_WORDS.rhythms[value].description}
              </span>
            </span>
          </label>
        );
      })}
      {failed && (
        <p role="alert" className="text-sm text-danger-text">
          {EMAIL_SETTINGS_WORDS.notSaved}
        </p>
      )}
    </fieldset>
  );
}

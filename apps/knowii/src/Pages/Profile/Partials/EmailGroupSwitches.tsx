import type { NotificationEmailSettings } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import { EMAIL_SETTINGS_WORDS } from '@/Components/Notifications/email-settings-words';
import { Switch, useInstantSave } from '@/Components/ui';
import type { EmailSettingsPartProps } from './EmailSettingsForm';

type Group = keyof NotificationEmailSettings['groups'];

// The groups that have an email: the slice that builds the email of another group adds it. The settings hold `member_places` only for
// a person who can get its email (#1910), and `cohorts` too (#2064)
const GROUPS: readonly Group[] = ['replies_and_mentions', 'direct_messages', 'member_places', 'cohorts'];

/**
 * What the emails are about (#1393): one switch for each group, saved at once
 */
export function EmailGroupSwitches(props: EmailSettingsPartProps) {
  return (
    <fieldset className="flex min-w-0 flex-col gap-5">
      <legend className="mb-3 text-base font-extrabold">{EMAIL_SETTINGS_WORDS.groupsLegend}</legend>
      {GROUPS.filter((group) => props.settings.groups[group] !== undefined).map((group) => (
        <GroupSwitch key={group} group={group} {...props} />
      ))}
      <p className="text-sm">{EMAIL_SETTINGS_WORDS.reports}</p>
      <p className="text-sm">{EMAIL_SETTINGS_WORDS.access}</p>
    </fieldset>
  );
}

function GroupSwitch({ group, settings, onChange, onStatus, reasonId }: EmailSettingsPartProps & { group: Group }) {
  const setting = useInstantSave(settings.groups[group] ?? true);

  const change = async (on: boolean) => {
    const result = await setting.save(on, () => knowiiApiClient.notifications.updateEmailSettings({ groups: { [group]: on } }));
    if (result?.ok) {
      onChange({ groups: { [group]: result.data.groups[group] ?? on } });
      onStatus(EMAIL_SETTINGS_WORDS.saved);
    }
  };

  return (
    <Switch
      checked={setting.value}
      busy={setting.busy}
      unavailableReason={reasonId === undefined ? undefined : EMAIL_SETTINGS_WORDS.suppressed}
      onChange={(on) => void change(on)}
      label={EMAIL_SETTINGS_WORDS.groups[group].name}
      description={EMAIL_SETTINGS_WORDS.groups[group].description}
      status={
        setting.saveState.status === 'error' && (
          <p role="alert" className="mt-1 text-sm text-danger-text">
            {EMAIL_SETTINGS_WORDS.notSaved}
          </p>
        )
      }
    />
  );
}

import { useId, useRef, useState } from 'react';
import type { NotificationEmailSettings } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import { EMAIL_SETTINGS_WORDS } from '@/Components/Notifications/email-settings-words';
import { Button, focusTargetClasses, neighbourOf, useFocusAfterRender } from '@/Components/ui';
import type { EmailSettingsPartProps } from './EmailSettingsForm';

type StoppedCommunity = NotificationEmailSettings['stopped_communities'][number];

/**
 * The communities whose email the member stopped (#1393), with "Turn on again". After it, the row is gone: the focus goes to the
 * button of the row that takes its place, or to the title when the list is empty.
 */
export function StoppedCommunities({ settings, onChange, onStatus, reasonId }: EmailSettingsPartProps) {
  const id = useId();
  const [busy, setBusy] = useState<ReadonlySet<string>>(new Set());
  const [failed, setFailed] = useState<ReadonlySet<string>>(new Set());
  const running = useRef(new Set<string>());
  const title = useRef<HTMLHeadingElement>(null);
  const list = useRef<HTMLUListElement>(null);
  const focusAfterRender = useFocusAfterRender();
  const communities = settings.stopped_communities;

  const turnOn = async (community: StoppedCommunity) => {
    if (running.current.has(community.cuid) || reasonId !== undefined) {
      return;
    }
    running.current.add(community.cuid);
    setBusy(new Set(running.current));
    setFailed((current) => without(current, community.cuid));
    const result = await knowiiApiClient.notifications.turnOnCommunityEmail(community.cuid);
    running.current.delete(community.cuid);
    setBusy(new Set(running.current));
    if (!result.ok) {
      setFailed((current) => new Set([...current, community.cuid]));
      return;
    }
    const neighbour = neighbourOf(
      communities.map((item) => item.cuid),
      community.cuid,
    );
    // Only a member who is still at this row moves with it
    const wasHere = list.current?.querySelector(`[data-community="${community.cuid}"]`)?.contains(document.activeElement) ?? false;
    onChange({ turnedOn: community.cuid });
    onStatus(EMAIL_SETTINGS_WORDS.turnedOn(community.name));
    if (wasHere) {
      focusAfterRender(() => list.current?.querySelector<HTMLElement>(`[data-community="${neighbour}"] button`) ?? title.current);
    }
  };

  return (
    <section aria-labelledby={id}>
      <h3 id={id} ref={title} tabIndex={-1} className={`text-base font-extrabold ${focusTargetClasses}`}>
        {EMAIL_SETTINGS_WORDS.communitiesTitle}
      </h3>
      <p className="mt-1 text-sm">
        {communities.length === 0 ? EMAIL_SETTINGS_WORDS.communitiesNone : EMAIL_SETTINGS_WORDS.communitiesText}
      </p>
      {communities.length > 0 && (
        <ul ref={list} className="mt-3 flex flex-col gap-3">
          {communities.map((community) => (
            <li
              key={community.cuid}
              data-community={community.cuid}
              className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2"
            >
              <span className="min-w-0 font-bold wrap-anywhere">{community.name}</span>
              <Button
                variant="secondary"
                size="sm"
                loading={busy.has(community.cuid)}
                className="touch-target"
                aria-disabled={reasonId !== undefined || undefined}
                aria-describedby={reasonId}
                onClick={() => void turnOn(community)}
              >
                {EMAIL_SETTINGS_WORDS.turnOn}
                <span className="sr-only">: {community.name}</span>
              </Button>
              {failed.has(community.cuid) && (
                <p role="alert" className="w-full text-sm text-danger-text">
                  {EMAIL_SETTINGS_WORDS.notSaved}
                </p>
              )}
            </li>
          ))}
        </ul>
      )}
    </section>
  );
}

function without(set: ReadonlySet<string>, key: string): ReadonlySet<string> {
  return new Set([...set].filter((item) => item !== key));
}

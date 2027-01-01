import { useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import type { Paginated, UserRecording } from '@knowii/common';
import { knowiiApiClient, useAppData } from '@knowii/common';
import ActionSection from '@/Components/ActionSection';
import { EVENT_WORDS } from '@/Components/Events/event-words';
import { dayInWords } from '@/Components/Events/replay-film';
import { TakeMeOut } from '@/Components/Events/TakeMeOut';
import { focusTargetClasses, LoadMoreButton, useAccountTimeZone, useFocusAfterRender } from '@/Components/ui';

const WORDS = EVENT_WORDS.takeMeOut;

/**
 * "Recordings" (#1941, ADR 0104): every event where this person said yes, newest first, also in a community that they left. For a person
 * who never said yes the page has no such section.
 */
export default function RecordingsList({ first }: { first: Paginated<UserRecording> }) {
  const { showToast } = useAppData();
  const zone = useAccountTimeZone();
  const focusAfterRender = useFocusAfterRender();
  const list = useRef<HTMLUListElement>(null);
  const [{ items, nextOffset }, setShown] = useState({ items: first.items, nextOffset: first.pagination.nextOffset });
  const [loading, setLoading] = useState(false);
  const [status, setStatus] = useState('');

  const loadMore = async () => {
    if (nextOffset === null || loading) {
      return;
    }
    setLoading(true);
    const pressed = document.activeElement;
    const result = await knowiiApiClient.users.recordings.list(nextOffset);
    setLoading(false);
    if (!result.ok) {
      showToast({ severity: 'error', summary: result.message });
      return;
    }
    const added = result.data.items.filter(({ event }) => !items.some((shown) => shown.event === event));
    setShown({ items: [...items, ...added], nextOffset: result.data.pagination.nextOffset });
    setStatus(EVENT_WORDS.loaded(added.length));
    // The button can go with the last page. A person who went to another place meanwhile stays there
    if (document.activeElement === pressed) {
      focusAfterRender(() => list.current?.querySelector<HTMLElement>(`[data-event="${added[0]?.event}"]`));
    }
  };

  return (
    <ActionSection title={WORDS.title} description={WORDS.description}>
      <ul ref={list} aria-label={WORDS.list} className="flex flex-col divide-y divide-border">
        {items.map((own, index) => (
          <li
            key={own.event}
            data-event={own.event}
            tabIndex={-1}
            className={`flex flex-col gap-1 py-4 first:pt-0 last:pb-0 ${focusTargetClasses}`}
          >
            <p dir="auto" className="font-bold wrap-anywhere">
              {own.title}
            </p>
            <p className="text-xs text-muted wrap-anywhere">
              <span dir="auto">{own.community.name}</span>, {dayInWords(own.starts_at, zone)}
            </p>
            <TakeMeOut
              own={own}
              isInList
              // The question of "Delete my account", on the same page, is about the replays that still show them
              onOut={() => router.reload({ only: ['ownReplays'], onHttpException: () => false, onNetworkError: () => false })}
              look={async () => {
                const result = await knowiiApiClient.users.recordings.list(index, 1);
                return result.ok ? (result.data.items.find(({ event }) => event === own.event) ?? null) : null;
              }}
            />
          </li>
        ))}
      </ul>
      {nextOffset !== null && (
        <LoadMoreButton className="mt-4" onClick={() => void loadMore()} loading={loading}>
          {EVENT_WORDS.loadMore}
        </LoadMoreButton>
      )}
      <p role="status" className="sr-only">
        {status}
      </p>
    </ActionSection>
  );
}

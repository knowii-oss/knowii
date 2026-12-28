import type { RefObject } from 'react';
import { useCallback, useEffect, useLayoutEffect, useRef } from 'react';
import { useSocketHeardAgain } from '@knowii/common';
import { SHELL_RELOAD_GAP_MS, useSpacedRun } from '@/Components/Spaces/use-spaced-run';
import type { ListRequest, LoadedAgain, ShownList } from './load-shown-again';
import { loadShownAgain } from './load-shown-again';

/**
 * Before items go: when the focus is in one of them, the first link of the next item that stays takes it, else the one of the item
 * before. A card that goes away would drop the focus on the page. The element of each item has its cuid in `data-list-item`
 */
export function moveFocusFrom(section: HTMLElement | null, isGoing: (cuid: string) => boolean, whenEmpty?: () => HTMLElement | null): void {
  const rows = Array.from(section?.querySelectorAll<HTMLElement>('[data-list-item]') ?? []);
  const at = rows.findIndex((row) => row.contains(document.activeElement));
  const stays = (row: HTMLElement) => !isGoing(row.dataset['listItem'] ?? '');
  const row = rows[at];
  if (row === undefined || stays(row)) {
    return;
  }
  const beside = rows.slice(at + 1).find(stays) ?? rows.slice(0, at).findLast(stays);
  (beside?.querySelector<HTMLElement>('a, button') ?? whenEmpty?.())?.focus();
}

export interface ListAfterDropOptions<T> extends ShownList<T> {
  channel: Parameters<typeof useSocketHeardAgain>[0];
  /**
   * False for a visitor, who has no connection
   */
  enabled: boolean;
  /**
   * "Load more" is on its way
   */
  loading: boolean;
  pageSize: number;
  list: ListRequest<T>;
  sectionRef: RefObject<HTMLElement | null>;
  /**
   * What takes the focus when it was in the last item of the list
   */
  whenEmpty?: () => HTMLElement | null;
  onLoaded: (list: LoadedAgain<T>) => void;
}

/**
 * After a lost connection, a list reads what it shows again: the live updates of that time did not come. Only the items change: a
 * dialog, a text that is being written, the scroll and the pages of "Load more" stay. A list that changed during the read is newer
 * than the answer, so it reads once more. An answer that failed changes nothing: the next connection reads again
 */
export function useListAfterDrop<T extends { cuid: string; created_at: Date }>(options: ListAfterDropOptions<T>): void {
  const latest = useRef(options);
  useLayoutEffect(() => {
    latest.current = options;
  });
  const isGone = useRef(false);
  useEffect(() => {
    isGone.current = false;
    return () => {
      isGone.current = true;
    };
  }, []);

  const readRef = useRef<() => void>(() => undefined);
  const read = useSpacedRun(
    useCallback((done: () => void) => {
      const { items, nextOffset, list, pageSize, loading } = latest.current;
      // The first items come with the page: their dates are still texts
      const createdAt = (item: T) => new Date(item.created_at).getTime();
      const newest = Math.max(...items.map(createdAt));
      void loadShownAgain(list, { items, nextOffset }, pageSize, (item) => createdAt(item) > newest).then((loaded) => {
        done();
        if (isGone.current || loaded === null) {
          return;
        }
        const now = latest.current;
        if (loading || now.loading || now.items !== items) {
          readRef.current();
          return;
        }
        const here = new Set(loaded.items.map((item) => item.cuid));
        moveFocusFrom(now.sectionRef.current, (cuid) => !here.has(cuid), now.whenEmpty);
        now.onLoaded(loaded);
      });
    }, []),
    SHELL_RELOAD_GAP_MS,
  );
  useEffect(() => {
    readRef.current = read;
  }, [read]);
  useSocketHeardAgain(options.channel, read, options.enabled);
}

import type { RefObject } from 'react';
import { useCallback, useEffect, useRef } from 'react';

// Nearer to the bottom than this, the reader is at the bottom
const BOTTOM_MARGIN_PX = 80;

/**
 * Scrolls the list, and nothing around it, as little as possible until the element shows. An element that is higher than
 * the list shows its start.
 */
function revealIn(list: HTMLElement, element: HTMLElement): void {
  const area = list.getBoundingClientRect();
  const box = element.getBoundingClientRect();
  if (box.top < area.top) {
    list.scrollTop += box.top - area.top;
  } else if (box.bottom > area.bottom) {
    list.scrollTop += Math.min(box.bottom - area.bottom, box.top - area.top);
  }
}

function showsIn(list: HTMLElement, element: HTMLElement): boolean {
  const area = list.getBoundingClientRect();
  const box = element.getBoundingClientRect();
  return box.bottom > area.top && box.top < area.bottom;
}

/**
 * The element with this id in the list. The first message of a thread is above the list of the replies: it needs no scroll
 */
function keptElement(list: HTMLElement, id: string | null): HTMLElement | null {
  const element = id === null ? null : document.getElementById(id);
  return element && list.contains(element) ? element : null;
}

export interface StickToBottom {
  /**
   * The element that scrolls
   */
  listRef: RefObject<HTMLElement | null>;
  attachList: (list: HTMLElement | null) => (() => void) | undefined;
  onScroll: () => void;
  /**
   * Says that the list stays at the bottom from now on (true, before an own message), or not (false, before a jump)
   */
  stick: (atBottom: boolean) => void;
}

/**
 * Where a list of messages stays (#1582). At the bottom, it stays at the bottom when `content` changes (a message comes)
 * and when a size changes: the keyboard of a phone opens, the message field grows, an image loads. A reader of older
 * messages keeps their place. While `keepInViewId` names an element (the message that the member edits), that element stays
 * in view instead, until the reader scrolls away from it.
 */
export function useStickToBottom(content: unknown, keepInViewId: string | null = null): StickToBottom {
  const listRef = useRef<HTMLElement | null>(null);
  const stickToBottom = useRef(true);
  const keptId = useRef(keepInViewId);
  const keptShows = useRef(false);

  const place = useCallback(() => {
    const list = listRef.current;
    if (!list) {
      return;
    }
    const kept = keptElement(list, keptId.current);
    if (kept && keptShows.current) {
      revealIn(list, kept);
    } else if (stickToBottom.current) {
      list.scrollTop = list.scrollHeight;
    }
  }, []);

  useEffect(() => {
    keptId.current = keepInViewId;
    keptShows.current = keepInViewId !== null;
  }, [keepInViewId]);

  useEffect(() => {
    place();
  }, [content, keepInViewId, place]);

  const attachList = useCallback(
    (list: HTMLElement | null) => {
      listRef.current = list;
      if (!list) {
        return undefined;
      }
      // A list that comes (the first message, a thread that opens) starts at the bottom
      stickToBottom.current = true;
      const observer = new ResizeObserver(place);
      observer.observe(list);
      // What it holds can grow without a new message: an image loads, a font comes
      for (const child of list.children) {
        observer.observe(child);
      }
      return () => {
        observer.disconnect();
        listRef.current = null;
      };
    },
    [place],
  );

  const onScroll = useCallback(() => {
    const list = listRef.current;
    if (list) {
      stickToBottom.current = list.scrollHeight - list.scrollTop - list.clientHeight < BOTTOM_MARGIN_PX;
      const kept = keptElement(list, keptId.current);
      keptShows.current = kept !== null && showsIn(list, kept);
    }
  }, []);

  const stick = useCallback((atBottom: boolean) => {
    stickToBottom.current = atBottom;
  }, []);

  return { listRef, attachList, onScroll, stick };
}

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

export interface StickToBottom {
  /**
   * The element that scrolls
   */
  listRef: RefObject<HTMLElement | null>;
  attachList: (list: HTMLElement | null) => (() => void) | undefined;
  onScroll: () => void;
  /**
   * Whether the reader is at the bottom. Set it to true before an own message, and to false before a jump
   */
  stickToBottom: RefObject<boolean>;
}

/**
 * Where a list of messages stays (#1582). At the bottom, it stays at the bottom when `content` changes (a message comes)
 * and when the list changes size: the keyboard of a phone opens, the message field grows, the window turns. A reader of
 * older messages keeps their place. While `keepInViewId` names an element (the message that the member edits), that
 * element stays in view instead.
 */
export function useStickToBottom(content: unknown, keepInViewId: string | null = null): StickToBottom {
  const listRef = useRef<HTMLElement | null>(null);
  const stickToBottom = useRef(true);
  const keptId = useRef(keepInViewId);

  const place = useCallback(() => {
    const list = listRef.current;
    if (!list) {
      return;
    }
    const kept = keptId.current === null ? null : document.getElementById(keptId.current);
    if (kept) {
      revealIn(list, kept);
    } else if (stickToBottom.current) {
      list.scrollTop = list.scrollHeight;
    }
  }, []);

  useEffect(() => {
    keptId.current = keepInViewId;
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
    }
  }, []);

  return { listRef, attachList, onScroll, stickToBottom };
}

import type { RefObject } from 'react';
import { useCallback, useEffect, useLayoutEffect, useRef } from 'react';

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

/**
 * Whether no part of the element shows in the list
 */
export function isOutOfView(list: HTMLElement, element: HTMLElement): boolean {
  const area = list.getBoundingClientRect();
  const box = element.getBoundingClientRect();
  return box.bottom < area.top || box.top > area.bottom;
}

function showsIn(list: HTMLElement, element: HTMLElement): boolean {
  const area = list.getBoundingClientRect();
  const box = element.getBoundingClientRect();
  return box.bottom > area.top && box.top < area.bottom;
}

/**
 * The element with this id in the list
 */
function keptElement(list: HTMLElement, id: string | null): HTMLElement | null {
  const element = id === null ? null : document.getElementById(id);
  return element && list.contains(element) ? element : null;
}

/**
 * The messages that show in the list, with the place of each one
 */
function placesInView(list: HTMLElement): { message: Element; top: number }[] {
  return [...(list.querySelector('ol')?.children ?? [])].flatMap((row) => {
    // A row holds its message last: the line of new messages can come or go over it
    const message = row.lastElementChild;
    return message instanceof HTMLElement && showsIn(list, message) ? [{ message, top: message.getBoundingClientRect().top }] : [];
  });
}

function isAtBottom(list: HTMLElement): boolean {
  return list.scrollHeight - list.scrollTop - list.clientHeight < BOTTOM_MARGIN_PX;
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
  /**
   * Keeps the element with this id in view while the list gets its new size (a column opens beside it). A reader at the
   * bottom is still there for the next message
   */
  reveal: (id: string) => void;
  /**
   * Before a change of the content that can change the messages over the reader (#1849): the message at the top of the view
   * stays where it is. When it goes away, the next one that shows stays; when they all go away, the list goes to its start.
   * Nothing changes for a reader at the bottom
   */
  keepPlace: () => void;
  isAtEnd: () => boolean;
  /**
   * Whether the reader was at the bottom at a moment since the last call. A call starts the next period
   */
  takeReachedBottom: () => boolean;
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
  // Since the last takeReachedBottom()
  const reachedBottom = useRef(true);
  // Where the list was after its last move: a scroll event says that it moved, not who moved it
  const lastTop = useRef(0);
  const keptId = useRef(keepInViewId);
  const keptShows = useRef(false);
  // The element of the last reveal(): until the next message, or a scroll of the reader
  const revealedId = useRef<string | null>(null);
  // What showed at the last keepPlace(), until the content changes
  const places = useRef<{ message: Element; top: number }[] | null>(null);

  const place = useCallback(() => {
    const list = listRef.current;
    if (!list) {
      return;
    }
    const kept = keptElement(list, keptId.current);
    if (kept && keptShows.current) {
      revealIn(list, kept);
      if (list.scrollTop !== lastTop.current) {
        // The element took the list away from the bottom, or to it: the list stays there after the edit
        stickToBottom.current = isAtBottom(list);
      }
    } else if (stickToBottom.current) {
      list.scrollTop = list.scrollHeight;
    }
    const revealed = kept ? null : keptElement(list, revealedId.current);
    if (revealed) {
      revealIn(list, revealed);
    }
    lastTop.current = list.scrollTop;
  }, []);

  useLayoutEffect(() => {
    const list = listRef.current;
    const before = places.current;
    places.current = null;
    if (!list || before === null || before.length === 0) {
      return;
    }
    const kept = before.find(({ message }) => list.contains(message));
    list.scrollTop = kept ? list.scrollTop + kept.message.getBoundingClientRect().top - kept.top : 0;
    lastTop.current = list.scrollTop;
  }, [content]);

  useEffect(() => {
    keptId.current = keepInViewId;
    keptShows.current = keepInViewId !== null;
  }, [keepInViewId]);

  useEffect(() => {
    revealedId.current = null;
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
      // Only a move up leaves the bottom: the content can grow between a move to the bottom and its scroll event
      stickToBottom.current = isAtBottom(list) || (stickToBottom.current && list.scrollTop >= lastTop.current);
      reachedBottom.current ||= stickToBottom.current;
      if (list.scrollTop !== lastTop.current) {
        revealedId.current = null;
      }
      lastTop.current = list.scrollTop;
      const kept = keptElement(list, keptId.current);
      keptShows.current = kept !== null && showsIn(list, kept);
    }
  }, []);

  const stick = useCallback((atBottom: boolean) => {
    stickToBottom.current = atBottom;
    reachedBottom.current ||= atBottom;
  }, []);

  const reveal = useCallback(
    (id: string) => {
      revealedId.current = id;
      place();
    },
    [place],
  );

  const keepPlace = useCallback(() => {
    const list = listRef.current;
    places.current = list && !stickToBottom.current ? placesInView(list) : null;
  }, []);

  const takeReachedBottom = useCallback(() => {
    const reached = reachedBottom.current || stickToBottom.current;
    // The list of a reader at the bottom follows the next messages: they read these too
    reachedBottom.current = stickToBottom.current;
    return reached;
  }, []);

  const isAtEnd = useCallback(() => stickToBottom.current, []);

  return { listRef, attachList, onScroll, stick, reveal, keepPlace, isAtEnd, takeReachedBottom };
}

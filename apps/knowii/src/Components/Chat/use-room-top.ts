import type { RefObject } from 'react';
import { useLayoutEffect } from 'react';

/**
 * Gives the place of the room in the page to its style sheet, as `--room-top` (px from the top of the page). From `md`, the
 * room is then as high as the rest of the window (`ROOM_HEIGHT`), so the message field shows when the page opens. It follows
 * what is above the room: a banner that comes, a header that opens, a name that takes a second line.
 */
export function useRoomTop(room: RefObject<HTMLElement | null>): void {
  useLayoutEffect(() => {
    const element = room.current;
    if (!element) {
      return undefined;
    }
    const measure = () => {
      element.style.setProperty('--room-top', `${Math.round(element.getBoundingClientRect().top + window.scrollY)}px`);
    };
    measure();
    // In the next frame: the measure changes the sizes that are watched
    let frame = 0;
    const observer = new ResizeObserver(() => {
      cancelAnimationFrame(frame);
      frame = requestAnimationFrame(measure);
    });
    // The elements beside each element around the room: the content can keep its height next to a long navigation
    for (let around = element.parentElement; around; around = around.parentElement) {
      for (const child of around.children) {
        observer.observe(child);
      }
    }
    return () => {
      observer.disconnect();
      cancelAnimationFrame(frame);
    };
  }, [room]);
}

/**
 * The rest of the window under the top of the room, less 1rem; at least 22rem, and then the page scrolls. Under the bar of a
 * program that says an end, at least 16rem: the message field stays in the window. 30 % of the window
 * is above the room until it is measured. The room is a container: at its smallest height, its message field is one row
 * (`compact-editor`)
 */
export const ROOM_HEIGHT = 'h-[calc(100dvh-var(--room-top,30dvh)-1rem)] min-h-88 chat-end:min-h-64 md:[container:room/size]';

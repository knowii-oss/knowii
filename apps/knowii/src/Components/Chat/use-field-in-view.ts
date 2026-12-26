import type { RefObject } from 'react';
import { useEffect } from 'react';
import { useCoarsePointer } from '@/Components/ui';

// A keyboard that opens or a phone that turns takes more than this. The address bar of a phone takes less
const LOST_PX = 100;
// Under it, a room scrolls with the page (30rem, `ChatRoom`)
const LOW_WINDOW_PX = 480;
// A smooth scroll and a new layout are over after this. A later scroll is the one of the member
const SETTLED_MS = 500;

/**
 * Keeps the message field in view when the window gets clearly lower while the member writes in it, on a touch screen or in a
 * low window. The field then follows each further loss, however small, until the window gets higher or the member scrolls. Nothing
 * moves for another change of the window, nor for a member who scrolled away from the field. The buttons of an edit are under the
 * field: the whole form comes into view, or the field alone when there is no room for the form.
 */
export function useFieldInView(form: RefObject<HTMLElement | null>, field: RefObject<HTMLElement | null>): void {
  const isTouch = useCoarsePointer();
  useEffect(() => {
    // The loss counts from the highest window, so many small steps are one large one
    let highest = window.innerHeight;
    // Only a scroll of the member changes it: the layout of the lower window can move the field too
    let wasInView = true;
    let follows = false;
    let changedAt = -Infinity;
    const onScroll = () => {
      if (field.current !== null && performance.now() - changedAt > SETTLED_MS) {
        const { top, bottom } = field.current.getBoundingClientRect();
        wasInView = top < window.innerHeight && bottom > 0;
        follows = false;
      }
    };
    const onResize = () => {
      const height = window.innerHeight;
      changedAt = performance.now();
      if (field.current === null || document.activeElement !== field.current || height > highest) {
        highest = height;
        follows = false;
        return;
      }
      if ((highest - height < LOST_PX && !follows) || !(isTouch || height < LOW_WINDOW_PX)) {
        return;
      }
      highest = height;
      if (wasInView) {
        follows = true;
        // One scroll only: a smooth one that begins stops the one before it
        const hasRoom = form.current !== null && form.current.offsetHeight <= height;
        (hasRoom ? form : field).current?.scrollIntoView({ block: 'nearest' });
      }
    };
    window.addEventListener('scroll', onScroll, { passive: true });
    window.addEventListener('resize', onResize);
    return () => {
      window.removeEventListener('scroll', onScroll);
      window.removeEventListener('resize', onResize);
    };
  }, [form, field, isTouch]);
}

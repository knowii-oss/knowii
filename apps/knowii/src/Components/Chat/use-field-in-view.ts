import type { RefObject } from 'react';
import { useEffect } from 'react';
import { useCoarsePointer } from '@/Components/ui';

// A keyboard that opens or a phone that turns takes more than this. The address bar of a phone takes less
const LOST_PX = 100;
// Under it, a room scrolls with the page (30rem, `ChatRoom`)
const LOW_WINDOW_PX = 480;

/**
 * Keeps the message field in view when the window gets clearly lower while the member writes in it, on a touch screen or in a
 * low window. Nothing moves for another change of the window, nor for a member who scrolled away from the field. The buttons
 * of an edit are under the field: the whole form comes into view, or the field alone when there is no room for the form.
 */
export function useFieldInView(form: RefObject<HTMLElement | null>, field: RefObject<HTMLElement | null>): void {
  const isTouch = useCoarsePointer();
  useEffect(() => {
    // The loss counts from the highest window, so many small steps are one large one
    let highest = window.innerHeight;
    const onResize = () => {
      const height = window.innerHeight;
      if (field.current === null || document.activeElement !== field.current) {
        highest = height;
        return;
      }
      highest = Math.max(highest, height);
      if (highest - height < LOST_PX || !(isTouch || height < LOW_WINDOW_PX)) {
        return;
      }
      const { top, bottom } = field.current.getBoundingClientRect();
      const wasInView = top < highest && bottom > 0;
      highest = height;
      if (wasInView) {
        // One scroll only: a smooth one that begins stops the one before it
        const hasRoom = form.current !== null && form.current.offsetHeight <= height;
        (hasRoom ? form : field).current?.scrollIntoView({ block: 'nearest' });
      }
    };
    window.addEventListener('resize', onResize);
    return () => window.removeEventListener('resize', onResize);
  }, [form, field, isTouch]);
}

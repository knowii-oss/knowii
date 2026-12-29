import type { RefObject } from 'react';
import { useEffect } from 'react';
import { useCoarsePointer } from './use-media-query';

// A keyboard that opens or a phone that turns takes more than this. The address bar of a phone takes less
const LOST_PX = 100;
// Under it, a room scrolls with the page (30rem, `ChatRoom`)
const LOW_WINDOW_PX = 480;
// A smooth scroll and a new layout are over after this. A later scroll is the one of the member
const SETTLED_MS = 500;

/**
 * How much of the window a person sees. An older Safari keeps the window as high as it was, and puts the keyboard over it
 */
const seenHeight = () => (window.visualViewport ? window.visualViewport.height * window.visualViewport.scale : window.innerHeight);

/**
 * Keeps a text field in view when the window gets clearly lower while the member writes in it, on a touch screen or in a low
 * window: a message field, and with `isOn` a field with a row of buttons under it (`MarkdownEditor`). The field then follows each
 * further loss, however small, until the window gets higher or the member scrolls. The field also stays in view when the page grows
 * above it. Nothing moves for another change of the window, nor for a member who scrolled away from the field. The buttons are under
 * the field: the whole form comes into view, or the field alone when there is no room for the form.
 */
export function useFieldInView(form: RefObject<HTMLElement | null>, field: RefObject<HTMLElement | null>, isOn = true): void {
  const isTouch = useCoarsePointer();
  useEffect(() => {
    if (!isOn) {
      return;
    }
    // The loss counts from the highest window, so many small steps are one large one
    let highest = seenHeight();
    // Only a scroll of the member changes it: the layout of the lower window can move the field too
    let wasInView = true;
    let follows = false;
    let changedAt = -Infinity;
    // The whole form, or the field alone when there is no room for the form
    const whole = () => (form.current !== null && form.current.offsetHeight <= seenHeight() ? form : field);
    const onScroll = (event: Event) => {
      // Of the page or of a dialog around the field, not of the field itself, nor of a list beside it
      const isElsewhere = event.target instanceof Element && (event.target === field.current || !event.target.contains(field.current));
      if (field.current !== null && !isElsewhere && performance.now() - changedAt > SETTLED_MS) {
        const { top, bottom } = field.current.getBoundingClientRect();
        wasInView = top < window.innerHeight && bottom > 0;
        follows = false;
      }
    };
    const onResize = () => {
      const height = seenHeight();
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
        whole().current?.scrollIntoView({ block: 'nearest' });
      }
    };
    // The page grows while the member writes: a comment of another person arrives above the field
    const page = new ResizeObserver(() => {
      if (document.activeElement === field.current && wasInView && (isTouch || seenHeight() < LOW_WINDOW_PX)) {
        whole().current?.scrollIntoView({ block: 'nearest', behavior: 'instant' });
      }
    });
    page.observe(document.body);
    // A scroll of a dialog does not come up to the window
    window.addEventListener('scroll', onScroll, { passive: true, capture: true });
    window.addEventListener('resize', onResize);
    window.visualViewport?.addEventListener('resize', onResize);
    return () => {
      page.disconnect();
      window.removeEventListener('scroll', onScroll, { capture: true });
      window.removeEventListener('resize', onResize);
      window.visualViewport?.removeEventListener('resize', onResize);
    };
  }, [form, field, isTouch, isOn]);
}

import type { RefObject } from 'react';
import { useState } from 'react';
import type { SendVerb } from './send-key';
import { goToWaiting } from './send-key';
import { whatIsMissing } from './what-is-missing';

/**
 * What a long form says while the image of a field uploads, in the words of `onWaits`
 */
export const UPLOAD_WAITS = 'Wait until the image is uploaded';

/**
 * The images and the videos that wait in a long form (#1581), whose buttons are far from its editors: an event, the lock screen of a
 * space. A press on a button sends nothing meanwhile: the words stand at the button, and the focus goes to what waits. The page also
 * asks before it goes away (`LeaveGuard when={... || waiting.isWaiting}`). A form in a dialog or under a list turns its button off
 * (`whatIsMissing`).
 */
export function useWaiting(form: RefObject<HTMLElement | null>): {
  isWaiting: boolean;
  /**
   * The `onWaits` of the editor of a field, or of an upload beside it
   */
  onWaits: (field: string) => (words: string | null) => void;
  /**
   * Why the last press sent nothing, until nothing waits any more
   */
  why: string | null;
  /**
   * For a press on a button, before the form checks its fields. True: something waits, and nothing goes out
   */
  stops: (verb: SendVerb) => boolean;
} {
  const [waiting, setWaiting] = useState<Readonly<Record<string, string | null>>>({});
  const [pressed, setPressed] = useState<SendVerb | null>(null);
  const words = Object.values(waiting).find((one) => one !== null) ?? null;
  if (words === null && pressed !== null) {
    // The press is answered: the next image that waits says nothing before the next press
    setPressed(null);
  }

  return {
    isWaiting: words !== null,
    onWaits: (field) => (next) => setWaiting((current) => ({ ...current, [field]: next })),
    why: words !== null && pressed !== null ? whatIsMissing(pressed, words) : null,
    stops: (verb) => {
      setPressed(words === null ? null : verb);
      if (words !== null) {
        goToWaiting(form.current);
      }
      return words !== null;
    },
  };
}

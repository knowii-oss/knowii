import type { KeyboardEvent } from 'react';
import { isComposing } from './is-composing';

/**
 * What the button of a form with a text does, in the words of the screen
 */
export type SendVerb = 'send' | 'save' | 'publish' | `create the ${string}`;

/**
 * The key of `sendWithKey`, for `aria-keyshortcuts` of the button that it presses
 */
export const SEND_KEYS = 'Control+Enter Meta+Enter';

/**
 * The name of that key on this device: a Mac, an iPhone and an iPad have Cmd. Both keys work everywhere
 */
export const sendKeyName = (): string => (/\bMac OS X\b/.test(navigator.userAgent) ? 'Cmd+Enter' : 'Ctrl+Enter');

/**
 * The hint in the row of the editor: "Ctrl+Enter publishes."
 */
export const sendKeyHint = (verb: SendVerb): string =>
  `${sendKeyName()} ${verb.replace(/^\w+/, (word) => (word.endsWith('sh') ? `${word}es` : `${word}s`))}.`;

export const isSendKey = ({ key, ctrlKey, metaKey, altKey, shiftKey }: KeyboardEvent): boolean =>
  key === 'Enter' && (ctrlKey || metaKey) && !altKey && !shiftKey;

/**
 * Closes "Formatting help" of the editor in `root`, when a person sees it, as a press on its button does
 */
export function closeOpenHelp(root: HTMLElement | null): boolean {
  const help = root?.querySelector<HTMLElement>('[data-opens-help][aria-expanded="true"]:not([hidden])');
  // Folded with the tools, where there is little room: the help is out of view too
  if (!help || (typeof help.checkVisibility === 'function' && !help.checkVisibility())) {
    return false;
  }
  help.click();
  return true;
}

/**
 * A key that stays down is one press, also after the press moved the focus or closed the dialog: a button that gets the focus takes
 * each repeat as a press of its own. Until the key is up, or until the next press: a Mac does not say that Enter is up while Cmd is down
 */
function ignoreRepeats(): void {
  const onKey = (event: globalThis.KeyboardEvent) => {
    if (event.type === 'keyup' && event.key !== 'Enter') {
      return;
    }
    if (event.type === 'keydown' && event.repeat) {
      if (event.key === 'Enter') {
        event.preventDefault();
        event.stopPropagation();
      }
      return;
    }
    document.removeEventListener('keydown', onKey, true);
    document.removeEventListener('keyup', onKey, true);
  };
  document.addEventListener('keydown', onKey, true);
  document.addEventListener('keyup', onKey, true);
}

/**
 * Ctrl+Enter or Cmd+Enter in a field of a form does what a press on its button does, with each lock of the button (#1581): the
 * `onKeyDown` of the `<form>`, whose button has `SEND_KEYS`. What is open takes the key first: a list of names (it stops the key), the
 * help (it closes), a question that waits for an answer (`data-asks-first`). While the text is on its way, the key does nothing. When
 * the button is off, the focus goes to what is missing.
 *
 * @param askForWords The button is off, and nothing waits in the box of the text: show the error of the empty field, and give it
 * the focus (`refused` of `useFocusOnRefusal` after the check of the form, because the text can be behind "Preview" until then)
 */
export function sendWithKey(event: KeyboardEvent<HTMLFormElement | HTMLInputElement>, askForWords: () => void): void {
  if (!isSendKey(event) || event.defaultPrevented || isComposing(event)) {
    return;
  }
  if (!(event.target instanceof HTMLElement && event.target.matches('input, textarea'))) {
    return;
  }
  event.preventDefault();
  const form = event.currentTarget instanceof HTMLFormElement ? event.currentTarget : event.currentTarget.form;
  if (event.repeat || form === null) {
    return;
  }
  ignoreRepeats();
  if (closeOpenHelp(form)) {
    return;
  }
  const question = form.querySelector<HTMLElement>('[data-asks-first]');
  if (question) {
    question.focus();
    return;
  }
  // In the form, or in the buttons of the dialog around it
  const button = Array.from(form.elements).find((element) => element instanceof HTMLButtonElement && element.type === 'submit');
  if (!(button instanceof HTMLButtonElement) || button.getAttribute('aria-busy') === 'true') {
    return;
  }
  if (!button.disabled) {
    button.click();
    return;
  }
  if (!goToWaiting(form)) {
    askForWords();
  }
}

/**
 * The focus goes to the image or the video that waits in the box of an editor in `form`: to the field that is empty, else to the button
 * that inserts it. False when nothing waits in a box
 */
export function goToWaiting(form: HTMLElement | null): boolean {
  const box = form?.querySelector<HTMLElement>('[data-waits]');
  if (!box) {
    return false;
  }
  const goToBox = () => {
    const empty = Array.from(box.querySelectorAll('input')).find((input) => input.value.trim() === '');
    (empty ?? box.querySelector<HTMLElement>('[data-goes-on]'))?.focus();
  };
  // Behind "Preview" nothing can have the focus: "Write" opens first
  const panel = box.closest<HTMLElement>('[role="tabpanel"][hidden]');
  if (panel) {
    document.getElementById(panel.getAttribute('aria-labelledby') ?? '')?.click();
    setTimeout(goToBox);
  } else {
    goToBox();
  }
  return true;
}

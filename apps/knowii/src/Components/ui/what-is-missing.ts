import type { SendVerb } from './send-key';

/**
 * Why the button that sends a text is off, in words, for the row under the text and for the hint of a chat (#1581): an image or a
 * video waits in the box, the title is empty, or the text is. Null while the person wrote nothing: a form that opens empty says
 * nothing.
 *
 * @param verb What the button does
 * @param waits What `onWaits` of the editor said last
 * @param form `leftTitle`: the person was in the title and left it. Before that, the words on the text would come with the first letter
 * of the title. `saysText`: an error under the text says it already
 */
export function whatIsMissing(
  verb: SendVerb,
  waits: string | null,
  form?: { title: string; body: string; leftTitle?: boolean | undefined; saysText?: boolean | undefined },
): string | null {
  if (waits !== null) {
    return `${waits}, then ${verb}.`;
  }
  if (!form) {
    return null;
  }
  const { title, body, leftTitle = false, saysText = false } = form;
  if (body.trim() !== '' && title.trim() === '') {
    return `Add a title to ${verb}.`;
  }
  return body === '' && title.trim() !== '' && leftTitle && !saysText ? `Add a text to ${verb}.` : null;
}

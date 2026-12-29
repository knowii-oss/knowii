/**
 * Why the button that sends a text is off, in words, for the row under the text and for the hint of a chat (#1581): an image or a
 * video waits in the box, or the title is empty. Null while the person wrote no text: a form that opens empty says nothing.
 *
 * @param verb What the button does
 * @param waits What `onWaits` of the editor said last
 */
export function whatIsMissing(
  verb: 'send' | 'save' | 'publish' | `create the ${string}`,
  waits: string | null,
  form?: { title: string; body: string },
): string | null {
  if (waits !== null) {
    return `${waits}, then ${verb}.`;
  }
  return form && form.body.trim() !== '' && form.title.trim() === '' ? `Add a title to ${verb}.` : null;
}

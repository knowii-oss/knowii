// A letter of a script that reads from the right to the left
const RIGHT_TO_LEFT =
  /[\p{Script=Hebrew}\p{Script=Arabic}\p{Script=Syriac}\p{Script=Thaana}\p{Script=Nko}\p{Script=Samaritan}\p{Script=Mandaic}\p{Script=Adlam}]/u;

/**
 * A name or a title that a person wrote, for a sentence that is a plain string: an accessible name, the title of the browser,
 * a line of the bell. A text with letters that read from the right gets its own direction (the characters "first strong
 * isolate" and "pop directional isolate", U+2068 and U+2069), so the words and the punctuation around it keep their place.
 * Any other text comes back as it is.
 *
 * On a screen, an element with `dir="auto"` does the same: use `sentence` of the toolkit where an element can be.
 */
export function isolate(text: string): string {
  return RIGHT_TO_LEFT.test(text) ? `\u2068${text}\u2069` : text;
}

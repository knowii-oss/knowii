/**
 * A link on its own or at the end of a line (#1602): pink with a line under it, because a color alone does not say "link". It has
 * the room of a finger on a phone, so it is not for a link inside a sentence: there it pushes the lines apart. For a button that looks like a link add
 * `cursor-pointer`. A title that is a link has the color of a title, and its line comes under
 * the pointer.
 */
export const textLinkClasses =
  'touch-target rounded text-secondary-text underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary';

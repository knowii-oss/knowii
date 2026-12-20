import { cn } from './cn';

/**
 * The tooltip of the dot: what "new" means
 */
const NEW_DOT_TOOLTIP = 'New since your last visit';

/**
 * The color token of the fill. A graphical object needs 3:1 against what is around it (WCAG 1.4.11): `secondary-text`
 * reaches it on every surface of both themes, and on a row under the pointer or current (contrast.spec.ts checks it).
 * `secondary` does not in the dark theme. WARNING: the class of `shapeClasses` names the same token
 */
export const NEW_DOT_FILL_TOKEN = 'secondary-text';

// 8 px, solid accent, with a ring in the color of the surface under it so that it stands out on a hover or a current
// fill. Forced colors drop the fill and the ring: a border that fills the shape keeps the dot, in the color of the text
const shapeClasses = 'block size-2 rounded-full bg-secondary-text ring-2 forced-colors:border-4 forced-colors:border-current';

/**
 * The surface under the dot: the page (`background`), or a raised surface such as a drawer (`surface`). Full class names,
 * so that the style build finds them
 */
const ringClasses = {
  page: 'ring-background',
  surface: 'ring-surface',
} as const;

export type NewDotSurface = keyof typeof ringClasses;

export interface NewDotProps {
  /**
   * The text for screen readers, next to the shape: ", New content". It becomes part of the name of the link around
   * the dot. Without it the dot is decoration.
   */
  label?: string | undefined;
  /**
   * The place of the dot: `shrink-0` in a row
   */
  className?: string | undefined;
  /**
   * The surface under the dot, for the color of its ring: `page` (default) or `surface` (a drawer, a card)
   */
  surface?: NewDotSurface | undefined;
}

/**
 * The mark of new content next to an item (a space of the navigation with content that the member did not see). Put it
 * in a flex row. The tooltip says "New since your last visit".
 *
 * Never a control, and never the only sign of a state: a color and a shape do not reach every person. Not a count
 * (`CountBadge`), not a presence (`Dot`) and not a state in words (`Badge`).
 *
 * The round shape is always hidden from screen readers. With `label`, the text sits next to it for screen readers only:
 * the tooltip is for a pointer and is not read. Without `label` the whole dot, its tooltip too, is hidden from screen
 * readers: the item must then say the same thing in words elsewhere.
 */
export function NewDot({ label, className, surface = 'page' }: NewDotProps) {
  return (
    <span title={NEW_DOT_TOOLTIP} className={cn('inline-flex', className)} {...(label === undefined ? { 'aria-hidden': true } : {})}>
      <span aria-hidden="true" className={cn(shapeClasses, ringClasses[surface])} />
      {label !== undefined && <span className="sr-only">{label}</span>}
    </span>
  );
}

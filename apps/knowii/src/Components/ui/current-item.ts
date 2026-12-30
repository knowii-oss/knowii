/**
 * The current item of a list (#1602): the open lesson, the open conversation, the next step. A bar at its start, beside its fill
 * and its `aria-current`. The fill alone is less than 1.6:1 against the list. The bar is a border and not a fill, so a contrast
 * theme of the system keeps it. The item itself has `relative`.
 */
export const currentItemClasses =
  "before:absolute before:inset-y-0 before:left-0 before:border-l-4 before:border-secondary-text before:content-['']";

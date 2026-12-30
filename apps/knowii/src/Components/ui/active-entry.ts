/**
 * The active entry of a menu or of a list of choices (#1602): the one that Enter takes. Headless UI marks it with `data-focus`,
 * for the keyboard and for the pointer. The fill alone is 1.2:1 to 1.3:1 against the list, and a contrast theme of the system
 * takes it away: the outline is the sign, inside the entry. A list without Headless UI sets `data-focus` itself.
 */
export const activeEntryClasses = 'data-focus:bg-overlay/10 data-focus:outline-2 data-focus:-outline-offset-2 data-focus:outline-primary';

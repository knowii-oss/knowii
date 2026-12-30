import type { ReactElement, ReactNode } from 'react';
import { cn } from './cn';

/**
 * What the label means (#1602). The text says it, the variant supports it:
 * - `neutral`: a fact, without a judgment ("Moderator", "Free preview", "Archived", "Full")
 * - `success`: yes, it is on or it is right ("Published", "You said Yes")
 * - `warning`: look at it: the members do not see it yet ("Draft"), or it is nearly used up ("Almost full")
 * - `danger`: no, it does not happen or it is wrong ("Cancelled")
 * - `accent`: new for you, or the next one ("New", "Next"). It is filled, as the count of what is new
 */
export type BadgeVariant = 'neutral' | 'success' | 'warning' | 'danger' | 'accent';

const boxClasses: Record<BadgeVariant, string> = {
  neutral: 'border-border-strong bg-overlay/5 text-primary',
  success: 'border-success bg-overlay/5 text-primary',
  warning: 'border-warning bg-overlay/5 text-primary',
  danger: 'border-danger-text bg-overlay/5 text-primary',
  // With forced colors the fill goes away, and the border gets a color of the system
  accent: 'border-transparent bg-secondary text-white',
};

const iconClasses: Record<Exclude<BadgeVariant, 'accent'>, string> = {
  neutral: 'text-muted',
  success: 'text-success',
  warning: 'text-warning',
  danger: 'text-danger-text',
};

/**
 * The palette of labels that people name (the member tags, #1389): a color tells the labels apart and carries no
 * meaning. Each key is a token `--color-tag-<key>` of each theme, at 3:1 or more on every surface.
 */
export const BADGE_COLORS = ['gray', 'red', 'orange', 'yellow', 'green', 'teal', 'blue', 'purple'] as const;
export type BadgeColor = (typeof BADGE_COLORS)[number];

// Full class names, so that Tailwind finds them
const colorBoxClasses: Record<BadgeColor, string> = {
  gray: 'border-tag-gray bg-overlay/5 text-primary',
  red: 'border-tag-red bg-overlay/5 text-primary',
  orange: 'border-tag-orange bg-overlay/5 text-primary',
  yellow: 'border-tag-yellow bg-overlay/5 text-primary',
  green: 'border-tag-green bg-overlay/5 text-primary',
  teal: 'border-tag-teal bg-overlay/5 text-primary',
  blue: 'border-tag-blue bg-overlay/5 text-primary',
  purple: 'border-tag-purple bg-overlay/5 text-primary',
};

const colorMarkClasses: Record<BadgeColor, string> = {
  gray: 'bg-tag-gray',
  red: 'bg-tag-red',
  orange: 'bg-tag-orange',
  yellow: 'bg-tag-yellow',
  green: 'bg-tag-green',
  teal: 'bg-tag-teal',
  blue: 'bg-tag-blue',
  purple: 'bg-tag-purple',
};

interface BadgeText {
  /**
   * The text of the label, a few words: it carries the meaning alone
   */
  children: ReactNode;
}

interface FactBadge {
  variant?: 'neutral';
  color?: never;
  /**
   * Decorative icon before the text, hidden from screen readers. Only when it says more than the word
   */
  icon?: ReactElement | undefined;
}

interface StateBadge {
  variant: 'success' | 'warning' | 'danger';
  color?: never;
  /**
   * Not optional: the color of a state never stands alone, and the word is small. Hidden from screen readers
   */
  icon: ReactElement;
}

interface NewBadge {
  variant: 'accent';
  color?: never;
  icon?: never;
}

interface NamedBadge {
  variant?: never;
  /**
   * A color of the palette in place of the variant, for a label that people name (a member tag): it colors the border
   * and a small mark before the text. The text keeps the color of all text.
   */
  color: BadgeColor;
  icon?: ReactElement | undefined;
}

export type BadgeProps = BadgeText & (FactBadge | StateBadge | NewBadge | NamedBadge);

/**
 * A short text label on an item: a state in its life ("Draft", "Cancelled"), or a mark that only some items have ("Free
 * preview", "New"). A fact that each item has is plain text (`MetaLine`). The text is in the color of all text, so it reads on
 * every surface of both themes; the variant colors the border and the icon. Only `accent` is filled.
 *
 * A thing with states (a program, an event, a replay, an invite link) has one map with its words, its variants and its icons:
 * `<Badge {...PROGRAM_STATE_BADGES.draft} />`.
 *
 * A label that people name (a member tag) takes a `color` of the palette instead: the border and a small mark before
 * the text. The color never carries a meaning: the text says it all.
 *
 * Without a word it shows nothing: a page that is older than the server gets a state that its map does not have.
 *
 * Not a button and not a link (it is a `span`: for an action use a `Button`), not a count (`CountBadge`), and not the status of
 * a save (`SaveStatus`). Never show a meaning by the variant alone.
 */
export function Badge({ variant = 'neutral', color, icon, children }: BadgeProps) {
  if (children === undefined || children === null) {
    return null;
  }
  return (
    // The icon is in the line of the text, and the room at the sides does not grow with the text: on a phone with text at 200 % the
    // words stay whole
    <span
      className={cn(
        'inline-block max-w-full rounded-md border px-[8px] py-0.5 text-xs font-bold wrap-anywhere',
        color === undefined ? boxClasses[variant] : colorBoxClasses[color],
      )}
    >
      {color !== undefined && (
        <span aria-hidden="true" data-badge-mark="" className={cn('mr-1.5 inline-block size-2 rounded-full', colorMarkClasses[color])} />
      )}
      {icon !== undefined && (
        <span
          aria-hidden="true"
          className={cn(
            'mr-1.5 inline-block align-[-0.125em]',
            color === undefined && variant !== 'accent' ? iconClasses[variant] : 'text-muted',
          )}
        >
          {icon}
        </span>
      )}
      <span>{children}</span>
    </span>
  );
}

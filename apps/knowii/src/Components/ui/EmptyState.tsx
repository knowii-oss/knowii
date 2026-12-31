import type { ReactNode } from 'react';
import { cn } from './cn';

export type EmptyStateSize = 'box' | 'inline';

export interface EmptyStateProps {
  /**
   * `box` for the empty place of a page or of a list. `inline` for a small list in a card, a dialog or a form: text at the start of the
   * line, without a border and without an icon.
   */
  size?: EmptyStateSize;
  /**
   * The element of the title. A heading only when the empty place is the main part of the page, with the level that comes next.
   */
  titleAs?: 'p' | 'h2' | 'h3';
  /**
   * Decorative icon or emoji, hidden from screen readers. The inline form does not show it.
   */
  icon?: ReactNode;
  title: ReactNode;
  description?: ReactNode;
  /**
   * Call to action (a button or a link)
   */
  action?: ReactNode;
  className?: string;
}

const boxClasses: Record<EmptyStateSize, string> = {
  box: 'flex flex-col items-center gap-3 rounded-xl border border-dashed border-border px-6 py-10 text-center large-text:px-2',
  inline: 'flex flex-col items-start gap-1 text-sm',
};

const titleClasses: Record<EmptyStateSize, string> = {
  // A title can hold what a person typed (the words of a search): a long word or an address breaks, and never widens the page
  box: 'text-lg font-bold wrap-anywhere text-primary',
  inline: 'font-semibold wrap-anywhere text-primary',
};

/**
 * What a list or a page shows when it has nothing yet: what will be here, and what to do first. The first action is here, and not
 * a second time in the header of the list.
 */
export function EmptyState({ size = 'box', titleAs: Title = 'p', icon, title, description, action, className }: EmptyStateProps) {
  return (
    <div className={cn(boxClasses[size], className)}>
      {icon && size === 'box' && (
        <div aria-hidden="true" className="text-4xl text-muted">
          {icon}
        </div>
      )}
      <Title className={titleClasses[size]}>{title}</Title>
      {description && <p className="max-w-prose text-sm wrap-anywhere text-muted">{description}</p>}
      {/* The action is 44 px high on a touch screen */}
      {action && <div className="mt-2 [&_:is(a,button)]:touch-target">{action}</div>}
    </div>
  );
}

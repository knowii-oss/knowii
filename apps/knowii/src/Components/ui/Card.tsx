import type { HTMLAttributes, ReactNode } from 'react';
import { cn } from './cn';

export interface CardProps extends HTMLAttributes<HTMLElement> {
  as?: 'section' | 'article' | 'div';
  /**
   * Hover effect for cards that are links or buttons: a thin layer and a stronger line, a slight lift and a shadow
   */
  interactive?: boolean;
}

/**
 * Card surface ("Knowii Brand Style": rounded-xl, surface color, subtle border)
 */
export function Card({ as: Element = 'section', interactive = false, className, ...props }: CardProps) {
  return (
    <Element
      className={cn(
        'rounded-xl border border-border bg-surface text-primary',
        interactive && 'hover-layer transition duration-200 hover:shadow-xl motion-safe:hover:-translate-y-0.5',
        className,
      )}
      {...props}
    />
  );
}

export interface CardHeaderProps {
  title: ReactNode;
  icon?: ReactNode;
  /**
   * Buttons or links shown at the end of the header
   */
  actions?: ReactNode;
  /**
   * Heading level of the title
   */
  titleAs?: 'h2' | 'h3';
  className?: string;
}

/**
 * Card title. Its icon is muted: the magenta marks an action, what is new and what is chosen, never a title (#1602)
 */
export function CardHeader({ title, icon, actions, titleAs: Title = 'h2', className }: CardHeaderProps) {
  return (
    <div className={cn('flex flex-wrap items-start justify-between gap-4 px-5 pt-5 large-text:px-[12px]', className)}>
      <div className="min-w-0">
        <Title className="flex items-center gap-2 text-lg leading-tight font-extrabold">
          {icon && (
            <span aria-hidden="true" className="text-muted">
              {icon}
            </span>
          )}
          {/* A long title goes on in a second line, also with large text on a phone: a cut title says too little */}
          <span className="min-w-0 wrap-anywhere">{title}</span>
        </Title>
      </div>
      {/* The actions move under the title when the card is too narrow, instead of overflowing it */}
      {actions && <div className="flex flex-wrap items-center gap-2">{actions}</div>}
    </div>
  );
}

export function CardBody({ className, ...props }: HTMLAttributes<HTMLDivElement>) {
  return <div className={cn('px-5 pt-4 pb-5 large-text:px-[12px]', className)} {...props} />;
}

import { cn } from './cn';

export type SpinnerSize = 'sm' | 'md' | 'lg';

const sizeClasses: Record<SpinnerSize, string> = {
  sm: 'size-4 border-2',
  md: 'size-8 border-[3px]',
  lg: 'size-12 border-4',
};

interface SpinnerProps {
  size?: SpinnerSize;
  /**
   * Text for screen readers
   */
  label?: string;
  className?: string;
}

/**
 * Loading indicator, announced to screen readers through role="status"
 */
export function Spinner({ size = 'md', label = 'Loading', className }: SpinnerProps) {
  return (
    <span role="status" className={cn('inline-flex items-center justify-center', className)}>
      {/* Forced colors give the four sides one color: the top side takes the color of the page, so the turn shows */}
      <span
        aria-hidden="true"
        className={cn(
          'animate-spin rounded-full border-overlay/20 border-t-secondary forced-colors:border-t-[color:Canvas]',
          sizeClasses[size],
        )}
      />
      <span className="sr-only">{label}</span>
    </span>
  );
}

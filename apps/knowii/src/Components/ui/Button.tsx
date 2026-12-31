import type { ButtonHTMLAttributes, ComponentType, FocusEvent, MouseEvent, ReactNode, Ref } from 'react';
import { useState } from 'react';
import { cn } from './cn';
import { Spinner } from './Spinner';
import type { ToolkitLinkProps } from './ToolkitContext';
import { useToolkit } from './ToolkitContext';

export type ButtonVariant = 'primary' | 'secondary' | 'danger' | 'ghost';
export type ButtonSize = 'sm' | 'md' | 'lg';

export interface ButtonStyleOptions {
  variant?: ButtonVariant | undefined;
  size?: ButtonSize | undefined;
  fullWidth?: boolean | undefined;
  /**
   * Square button that only holds an icon. Give it an aria-label.
   */
  iconOnly?: boolean | undefined;
  /**
   * A long text in a narrow place: the button is never wider than its place, and
   * its text goes on in a second line. On one line, the button looks as without it.
   */
  wraps?: boolean | undefined;
}

// Forced colors take the fill away: a filled button then gets a border, so that it does not look like text
const variantClasses: Record<ButtonVariant, string> = {
  // "Knowii Brand Style": primary = solid magenta, soft magenta shadow
  primary: 'forced-colors:border bg-secondary text-white shadow-glow hover:bg-secondary-hover',
  // Secondary = solid subtle slate, white bold text. Never an outlined pink button.
  secondary: 'forced-colors:border bg-overlay/10 text-primary hover:bg-overlay/15',
  danger: 'forced-colors:border bg-danger text-white hover:bg-danger-hover',
  ghost: 'bg-transparent text-primary hover:bg-overlay/10',
};

const sizeClasses: Record<ButtonSize, string> = {
  sm: 'h-8 px-3 text-sm',
  md: 'h-10 px-4 text-base',
  lg: 'h-12 px-6 text-lg',
};

const iconOnlySizeClasses: Record<ButtonSize, string> = {
  sm: 'w-8 px-0 text-sm',
  md: 'w-10 px-0 text-base',
  lg: 'w-12 px-0 text-xl',
};

const wrapSizeClasses: Record<ButtonSize, string> = {
  sm: 'h-auto min-h-8 py-1.5',
  md: 'h-auto min-h-10 py-2',
  lg: 'h-auto min-h-12 py-2.5',
};

// The same on a phone with large text, where few buttons have room for one line: no button makes the page wider than the window
const largeTextClasses: Record<ButtonSize, string> = {
  sm: 'large-text:h-auto large-text:min-h-8 large-text:px-1.5 large-text:py-1.5',
  md: 'large-text:h-auto large-text:min-h-10 large-text:px-2 large-text:py-2',
  lg: 'large-text:h-auto large-text:min-h-12 large-text:px-2 large-text:py-2.5',
};

/**
 * Classes of a button. Use them to style an element that must stay a link (for example an Inertia <Link>).
 */
export function buttonClasses({
  variant = 'primary',
  size = 'md',
  fullWidth = false,
  iconOnly = false,
  wraps = false,
}: ButtonStyleOptions = {}): string {
  return cn(
    'inline-flex shrink-0 cursor-pointer items-center justify-center gap-2 rounded-lg font-bold whitespace-nowrap select-none',
    'transition-[background-color,box-shadow,transform] duration-150 motion-safe:active:translate-y-px',
    'disabled:pointer-events-none disabled:opacity-50 aria-disabled:pointer-events-none aria-disabled:opacity-50',
    variantClasses[variant],
    iconOnly ? [sizeClasses[size], iconOnlySizeClasses[size]] : sizeClasses[size],
    fullWidth && 'w-full',
    !iconOnly && [
      'large-text:[&>svg]:shrink-0',
      'large-text:max-w-full large-text:text-center large-text:wrap-anywhere large-text:whitespace-normal',
      largeTextClasses[size],
    ],
    wraps && ['max-w-full text-center whitespace-normal wrap-anywhere', wrapSizeClasses[size]],
  );
}

export interface ButtonProps extends ButtonHTMLAttributes<HTMLButtonElement>, ButtonStyleOptions {
  ref?: Ref<HTMLButtonElement>;
  /**
   * Shows a spinner and makes the button busy. The button keeps the focus (it is not disabled): it gets
   * aria-disabled and aria-busy, and a click (also Enter and Space) does nothing and does not submit the form.
   */
  loading?: boolean | undefined;
  leftIcon?: ReactNode;
  rightIcon?: ReactNode;
}

/**
 * Button. The default type is "button": set type="submit" to submit a form.
 * `disabled` takes the button out of the tab order. `loading` does not: a disabled button loses the focus (#1564).
 * A button never becomes disabled while it has the focus (#1618): when `disabled` turns true on the focused button, it
 * gets aria-disabled and ignores a click until the focus leaves it. Then it is really disabled.
 */
export function Button({
  variant,
  size,
  fullWidth,
  iconOnly,
  wraps,
  loading = false,
  leftIcon,
  rightIcon,
  className,
  children,
  disabled,
  type = 'button',
  ref,
  onClick,
  onFocus,
  onBlur,
  'aria-busy': ariaBusy,
  'aria-disabled': ariaDisabled,
  ...props
}: ButtonProps) {
  // The button has the focus. Set by its focus events, never read from the page during the render.
  const [focused, setFocused] = useState(false);
  // Disabled while it has the focus: it stays focusable until the focus leaves it (a disabled button loses the focus)
  const disabledWithFocus = !!disabled && focused;
  const inactive = loading || disabledWithFocus;

  const handleFocus = (event: FocusEvent<HTMLButtonElement>) => {
    setFocused(true);
    onFocus?.(event);
  };

  const handleBlur = (event: FocusEvent<HTMLButtonElement>) => {
    // When the window loses the focus, the button stays the active element of the page and gets the focus again when the
    // window comes back. It must not become disabled in the meantime.
    if (event.currentTarget.ownerDocument.activeElement !== event.currentTarget) {
      setFocused(false);
    }
    onBlur?.(event);
  };

  const handleClick = (event: MouseEvent<HTMLButtonElement>) => {
    if (inactive) {
      // The button is busy, or disabled while it has the focus: the click does nothing. Prevent the default action, so
      // that a submit button does not submit its form (a click, Enter or Space on the button, or Enter in a field of
      // the form)
      event.preventDefault();
      event.stopPropagation();
      return;
    }
    onClick?.(event);
  };

  return (
    <button
      ref={ref}
      type={type}
      // aria-disabled, not disabled, while loading and while it has the focus: a disabled button loses the focus
      // (#1564, #1618). The classes give both states the same look.
      disabled={disabled && !focused}
      aria-disabled={inactive || ariaDisabled}
      aria-busy={loading || ariaBusy}
      className={cn(buttonClasses({ variant, size, fullWidth, iconOnly, wraps }), className)}
      {...props}
      onClick={handleClick}
      onFocus={handleFocus}
      onBlur={handleBlur}
    >
      {loading ? <Spinner size="sm" label="Loading" /> : leftIcon}
      {children}
      {!loading && rightIcon}
    </button>
  );
}

export type LinkButtonProps = Omit<ToolkitLinkProps, keyof ButtonStyleOptions> &
  ButtonStyleOptions & {
    /**
     * The link component for this button only. Default: the link of the ToolkitProvider (the Inertia link in the
     * application)
     */
    linkComponent?: ComponentType<ToolkitLinkProps>;
  };

/**
 * A link that looks like a button: the link of the toolkit (the Inertia link in the application, a plain <a> without a
 * ToolkitProvider). Use it for navigation instead of a <Button> inside a link (a button inside a link is invalid HTML
 * and confuses screen readers). With method="post" (or another non-GET method), it renders a <button> element.
 */
export function LinkButton({ variant, size, fullWidth, iconOnly, wraps, className, linkComponent, ...props }: LinkButtonProps) {
  const toolkit = useToolkit();
  const Link = linkComponent ?? toolkit.linkComponent;
  const isGet = props.method === undefined || props.method === 'get';
  return (
    <Link as={isGet ? 'a' : 'button'} {...props} className={cn(buttonClasses({ variant, size, fullWidth, iconOnly, wraps }), className)} />
  );
}

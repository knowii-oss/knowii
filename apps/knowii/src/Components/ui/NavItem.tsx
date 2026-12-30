import type { ReactNode } from 'react';
import { cn } from './cn';
import type { ToolkitLinkProps } from './ToolkitContext';
import { useToolkit } from './ToolkitContext';

/**
 * The look of the entry of the open page, the same in every navigation: a fill and a bold text, so the marker is never a
 * color alone. The entry that a menu holds under its keyboard cursor (`data-focus`) gets a stronger fill
 */
const currentClasses = 'bg-overlay/15 font-bold text-primary hover:bg-overlay/15 data-focus:bg-overlay/20';

export interface NavItemProps extends ToolkitLinkProps {
  /**
   * The words of the entry, the name of the link. They stay on one line and are cut when the row is too narrow, or see `wrap`
   */
  children: ReactNode;
  /**
   * The icon or the emoji before the words: decoration, hidden from screen readers. Null or an empty text keeps the place
   * empty, so that the words of a list stay in one column
   */
  icon?: ReactNode;
  /**
   * What follows the words, at the end of the row: a count, a dot, a mark
   */
  end?: ReactNode;
  /**
   * The page of the entry is open: `aria-current="page"` and the look of the open entry
   */
  current?: boolean | undefined;
  /**
   * The page is outside the application: a plain link that opens a new tab and does not send the address of the page. Say
   * it in the words of the entry
   */
  external?: boolean | undefined;
  /**
   * Words that have no room take a second line, whole: for a menu with a fixed width, where two names can start alike
   */
  wrap?: boolean | undefined;
}

/**
 * One entry of a navigation: an icon, words, and what follows them. The space navigation, the links of a member above it
 * ("Messages") and the user menu use it, so the open page looks the same everywhere (#1579).
 *
 * It is a link: give it a place in a list, a `nav` or a `DropdownMenuItem` (Headless UI gives it the role and the state of
 * a menu entry). `className` changes the size of the row, never the look of the open entry. Not for the views of one page
 * (`LinkTabs`), not for the path to the page (`Breadcrumb`).
 *
 * Accessibility: `aria-current="page"` on the open entry, a visible focus, and 44 px of height on small screens. With
 * another method than GET ("Log out") it is a button: give `as="button"`.
 */
export function NavItem({ children, icon, end, current = false, external = false, wrap = false, className, ...props }: NavItemProps) {
  const Link = useToolkit().linkComponent;
  const attributes = {
    ...props,
    ...(current ? { 'aria-current': 'page' as const } : {}),
    className: cn(
      // Not the utility touch-target for the 44 px: it sets inline-flex, which would fight flex here
      'flex min-h-11 items-center gap-2 rounded-lg px-2 py-1.5 text-sm text-primary/90 transition-colors md:min-h-0',
      'hover:bg-overlay/10 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary',
      className,
      current && currentClasses,
    ),
  };
  const content = (
    <>
      {icon !== undefined && (
        <span aria-hidden="true" className="inline-flex w-5 shrink-0 items-center justify-center">
          {icon}
        </span>
      )}
      {/* Forced colors show no fill: a line under the words marks the open page there */}
      <span
        className={cn(
          'min-w-0 grow',
          wrap ? 'wrap-anywhere' : 'truncate',
          current && 'forced-colors:underline forced-colors:underline-offset-4',
        )}
      >
        {children}
      </span>
      {end}
    </>
  );

  if (external) {
    const {
      as: _as,
      method: _method,
      preserveState: _state,
      preserveScroll: _scroll,
      replace: _replace,
      onStart: _start,
      ...anchor
    } = attributes;
    return (
      <a {...anchor} target="_blank" rel="noopener noreferrer">
        {content}
      </a>
    );
  }
  return <Link {...attributes}>{content}</Link>;
}

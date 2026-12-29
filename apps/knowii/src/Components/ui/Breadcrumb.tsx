import type { ComponentType, ReactNode } from 'react';
import { useEffect, useRef, useState } from 'react';
import { FaChevronRight, FaEllipsis } from 'react-icons/fa6';
import { cn } from './cn';
import type { ToolkitLinkProps } from './ToolkitContext';
import { useToolkit } from './ToolkitContext';

export interface BreadcrumbItem {
  label: string;
  /**
   * Link target. The last item is the current page and is never a link.
   */
  href?: string;
  icon?: ReactNode;
  /**
   * Not on a phone (under `md`): the header of the page has the same way there ("Home", #1580)
   */
  wideOnly?: boolean;
}

interface BreadcrumbProps {
  items: readonly BreadcrumbItem[];
  className?: string;
  /**
   * The page shows its own title at the top of its content: on a phone, the path then keeps the open page for screen readers
   * only, and the parent gets the room (#1873)
   */
  titleInContent?: boolean | undefined;
  /**
   * The link component of this path only. Default: the link of the ToolkitProvider (the Inertia link in the application)
   */
  linkComponent?: ComponentType<ToolkitLinkProps>;
}

/**
 * The path to the open page. On a phone (under `md`, #1873) it is one line of 44 px with two names at most: the parent, then
 * the open page, or the step before the parent when the page shows its own title. Long names end with "…". A longer path has the
 * button "Show the full path" in the place of its first items, which shows them on as many lines as they need. Links are 44 px high
 * there (`touch-target`). An item with `wideOnly` never shows on a phone.
 */
export function Breadcrumb({ items, className, titleInContent = false, linkComponent }: BreadcrumbProps) {
  const toolkit = useToolkit();
  const Link = linkComponent ?? toolkit.linkComponent;
  const [expanded, setExpanded] = useState(false);
  // The layout can stay from one page to the next (`preserveState`): the path of another page is one line again
  const path = JSON.stringify(items.map(({ label, href }) => [label, href]));
  const [shownPath, setShownPath] = useState(path);
  if (path !== shownPath) {
    setShownPath(path);
    setExpanded(false);
  }
  const listRef = useRef<HTMLOListElement>(null);
  // The button goes away with the focus (#1651): the focus moves to the link of the first item that it showed, else to
  // the list itself, never to the page
  useEffect(() => {
    if (expanded) {
      const list = listRef.current;
      const link = list?.querySelector<HTMLElement>(':scope > li:not([data-wide-only])')?.querySelector<HTMLElement>('a');
      (link ?? list)?.focus();
    }
  }, [expanded]);
  // What a phone has room for: two names in the line
  const onPhone = items.filter((item) => !item.wideOnly).length;
  const hidesCurrent = titleInContent && onPhone > 1 && !expanded;
  const collapsible = onPhone - (hidesCurrent ? 1 : 0) > 2 && !expanded;
  // Two steps before the open page share the line: the parent, which says where the page is, stays readable
  const sharesLine = hidesCurrent && onPhone === 3;
  // The items before the parent of the open page
  const isCollapsed = (index: number) => collapsible && index < items.length - 2 && !items[index]?.wideOnly;

  return (
    <nav aria-label="Breadcrumb" className={cn('min-w-0', className)}>
      <ol
        ref={listRef}
        // The focus target after "Show the full path" when the first item that it shows has no link
        tabIndex={-1}
        className={cn(
          'flex flex-wrap items-center gap-x-2 gap-y-1 rounded text-sm font-bold outline-none focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary sm:text-base',
          !expanded && 'max-md:min-h-11 max-md:flex-nowrap',
        )}
      >
        {collapsible && (
          // The dots, not the edge of their target, are in line with the content of the page
          <li className="-ml-3.5 flex shrink-0 items-center md:hidden">
            <button
              type="button"
              aria-label="Show the full path"
              onClick={() => setExpanded(true)}
              className="flex size-11 cursor-pointer items-center justify-center rounded text-muted transition-colors hover:text-primary"
            >
              <FaEllipsis aria-hidden="true" />
            </button>
            <FaChevronRight aria-hidden="true" className="-ml-1 size-3 shrink-0 text-secondary-text" />
          </li>
        )}
        {items.map((item, index) => {
          const isLast = index === items.length - 1;
          const isParent = index === items.length - 2;
          const content = (
            <>
              {item.icon && (
                <span aria-hidden="true" className={cn('shrink-0', index > 0 && !expanded && 'max-md:hidden')}>
                  {item.icon}
                </span>
              )}
              {/* In the full path of a phone, the open page can use the full line; the other items stay short */}
              <span dir="auto" className={cn('truncate md:max-w-md', expanded && !isLast && 'max-md:max-w-48')}>
                {item.label}
              </span>
            </>
          );

          return (
            <li
              key={`${index}-${item.label}`}
              className={cn(
                'flex min-w-0 items-center gap-2',
                (item.wideOnly || isCollapsed(index)) && 'max-md:hidden',
                // The two names of the line share it: the parent takes 60 % at most, and the home stays complete
                isParent && !expanded && !hidesCurrent && (items.length === 2 ? 'max-md:shrink-0' : 'max-md:max-w-[60%]'),
                sharesLine && isParent && 'max-md:max-w-[60%] max-md:shrink-0',
                sharesLine && !isParent && !isLast && !item.wideOnly && 'max-md:min-w-14',
                isLast && (expanded ? 'max-md:min-h-11' : 'max-md:min-w-14 max-md:flex-1'),
                isLast && hidesCurrent && 'max-md:sr-only',
              )}
              data-collapsed={isCollapsed(index) ? '' : undefined}
              data-wide-only={item.wideOnly ? '' : undefined}
            >
              {isLast || !item.href ? (
                <span className="flex min-w-0 items-center gap-2 text-primary" aria-current={isLast ? 'page' : undefined}>
                  {content}
                </span>
              ) : (
                <Link
                  href={item.href}
                  preserveState={true}
                  className="touch-target min-w-0 gap-2 rounded text-muted transition-colors hover:text-primary"
                >
                  {content}
                </Link>
              )}
              {!isLast && (
                <FaChevronRight
                  aria-hidden="true"
                  className={cn('size-3 shrink-0 text-secondary-text', isParent && hidesCurrent && 'max-md:hidden')}
                />
              )}
            </li>
          );
        })}
      </ol>
    </nav>
  );
}

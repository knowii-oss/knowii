import type { ReactNode } from 'react';
import { useRef } from 'react';
import { FaEllipsis, FaFlag, FaTrash } from 'react-icons/fa6';
import type { ReportTarget } from '@/Components/Reports/report-context';
import { useReport } from '@/Components/Reports/report-context';
import { REPORT_WORDS, reportThis } from '@/Components/Reports/report-words';
import { cn, DropdownMenu, DropdownMenuItem, dropdownMenuItemClasses, DropdownMenuSeparator } from '@/Components/ui';

export interface ContentAction {
  label: string;
  icon: ReactNode;
  onSelect: () => void;
}

export interface ContentMenuProps {
  /**
   * The name of the button: "More actions", or with the item when the page shows several ("More actions for the comment by
   * Ana")
   */
  label?: string;
  /**
   * What the reader can do, in the order of the menu: "Copy the link", "See who reacted", "Edit", "Pin". False: not for this
   * reader, or not now
   */
  actions?: (ContentAction | false)[];
  /**
   * What the reader reports. The entry shows only when the reader can report it (`canReport`)
   */
  report?: ReportTarget | undefined;
  /**
   * "Delete", the last entry, after a line. Absent: the reader cannot delete the item
   */
  onDelete?: (() => void) | undefined;
  className?: string | undefined;
}

/**
 * The button of the menu of an item: the focus goes there when the form that the menu opened goes away
 */
export const contentMenuButton = (item: HTMLElement | null) =>
  item?.querySelector<HTMLButtonElement>('[data-slot="content-menu"] button') ?? null;

/**
 * The one menu "..." of a post, a comment, a message or a resource (#1584, #1394): what the reader does less often than to
 * read and to answer. The actions, then "Report this <kind>", then a line and "Delete". It shows nothing when it has no entry.
 *
 * Accessibility: the button has a name that says which item it is about; the focus comes back to it after the menu and after
 * a dialog that the menu opened.
 */
export function ContentMenu({ label = REPORT_WORDS.menuLabel, actions = [], report: target, onDelete, className }: ContentMenuProps) {
  const { canReport, report } = useReport();
  const containerRef = useRef<HTMLSpanElement>(null);
  const shown = actions.filter((action) => action !== false);
  const reported = target && canReport(target) ? target : null;

  if (shown.length === 0 && !reported && !onDelete) {
    return null;
  }

  return (
    <span ref={containerRef} data-slot="content-menu" className={cn('flex shrink-0', className)}>
      <DropdownMenu
        label={label}
        trigger={<FaEllipsis aria-hidden="true" className="size-4" />}
        triggerClassName="size-11 justify-center rounded-lg text-muted hover:bg-overlay/10 hover:text-primary focus-visible:outline-2 focus-visible:outline-primary md:size-8"
      >
        {shown.map((action) => (
          <DropdownMenuItem key={action.label}>
            <button type="button" className={dropdownMenuItemClasses} onClick={action.onSelect}>
              <span aria-hidden="true" className="text-muted">
                {action.icon}
              </span>
              {action.label}
            </button>
          </DropdownMenuItem>
        ))}
        {reported && (
          <DropdownMenuItem>
            <button
              type="button"
              className={dropdownMenuItemClasses}
              onClick={() => report(reported, containerRef.current?.querySelector('button') ?? null)}
            >
              <FaFlag aria-hidden="true" className="text-muted" />
              {reportThis(reported.kind)}
            </button>
          </DropdownMenuItem>
        )}
        {onDelete && (shown.length > 0 || reported) && <DropdownMenuSeparator className="mx-1 my-1 h-px bg-border" />}
        {onDelete && (
          <DropdownMenuItem>
            <button type="button" className={cn(dropdownMenuItemClasses, 'text-danger-text')} onClick={onDelete}>
              <FaTrash aria-hidden="true" />
              Delete
            </button>
          </DropdownMenuItem>
        )}
      </DropdownMenu>
    </span>
  );
}

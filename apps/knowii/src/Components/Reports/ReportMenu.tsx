import { useRef } from 'react';
import { FaEllipsis, FaFlag } from 'react-icons/fa6';
import { DropdownMenu, DropdownMenuItem, dropdownMenuItemClasses } from '@/Components/ui';
import type { ReportTarget } from './report-context';
import { useReport } from './report-context';
import { REPORT_WORDS, reportThis } from './report-words';

export interface ReportMenuProps {
  target: ReportTarget;
  /**
   * The name of the button: "More actions", or with the item when the page shows several ("More actions for the comment by
   * Ana")
   */
  label?: string;
}

/**
 * The menu "More actions" of an item, with "Report this <kind>" (#1394, reports design 6.1). It shows nothing when the
 * reader cannot report the item: a person who is not a member, their own item, a personal community.
 *
 * Accessibility: the button has a name that says which item it is about; the focus comes back to it after the dialog.
 */
export function ReportMenu({ target, label = REPORT_WORDS.menuLabel }: ReportMenuProps) {
  const { canReport, report } = useReport();
  const containerRef = useRef<HTMLSpanElement>(null);

  if (!canReport(target)) {
    return null;
  }

  return (
    <span ref={containerRef} data-slot="report-menu" className="flex shrink-0">
      <DropdownMenu
        label={label}
        trigger={<FaEllipsis aria-hidden="true" className="size-4" />}
        triggerClassName="size-11 justify-center rounded-lg text-muted hover:bg-overlay/10 hover:text-primary focus-visible:outline-2 focus-visible:outline-primary md:size-9"
      >
        <DropdownMenuItem>
          <button
            type="button"
            className={dropdownMenuItemClasses}
            onClick={() => report(target, containerRef.current?.querySelector('button') ?? null)}
          >
            <FaFlag aria-hidden="true" className="text-muted" />
            {reportThis(target.kind)}
          </button>
        </DropdownMenuItem>
      </DropdownMenu>
    </span>
  );
}

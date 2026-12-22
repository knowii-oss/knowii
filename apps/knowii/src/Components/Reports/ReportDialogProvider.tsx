import type { ReactNode } from 'react';
import { useCallback, useMemo, useRef, useState } from 'react';
import type { Community } from '@knowii/common';
import { USER_REPORTS_URL, useAppData, useTypedPage } from '@knowii/common';
import { focusInView } from '@/Components/ui';
import type { ReportTarget } from './report-context';
import { ReportContext } from './report-context';
import { ReportDialog } from './ReportDialog';
import { REPORT_WORDS } from './report-words';

export interface ReportDialogProviderProps {
  community: Community;
  children: ReactNode;
}

/**
 * The one report dialog of a community page (#1394, reports design 6.2). It lives above the items, so that it stays open
 * with what the person typed when a live update takes the item away or makes it a marker.
 *
 * Focus (section 12 of the design): after the dialog, the focus goes back to the button that opened it. When the button is
 * gone, it goes to the item that stays (the marker of a comment), else to the title of the page.
 */
export function ReportDialogProvider({ community, children }: ReportDialogProviderProps) {
  const { showToast } = useAppData();
  const { auth, instance } = useTypedPage().props;
  const username = auth.user?.username;
  const [target, setTarget] = useState<ReportTarget | null>(null);
  const [open, setOpen] = useState(false);
  const opener = useRef<{ button: HTMLElement | null; itemId: string | null }>({ button: null, itemId: null });

  const canReport = useCallback(
    (item: ReportTarget) =>
      community.is_member === true && community.visibility !== 'personal' && username !== undefined && item.author?.username !== username,
    [community.is_member, community.visibility, username],
  );
  const report = useCallback((item: ReportTarget, button: HTMLElement | null) => {
    opener.current = { button, itemId: button?.closest('article[id]')?.id ?? null };
    setTarget(item);
    setOpen(true);
  }, []);
  const actions = useMemo(() => ({ canReport, report }), [canReport, report]);

  const afterClose = () => {
    setTarget(null);
    const { button, itemId } = opener.current;
    opener.current = { button: null, itemId: null };
    // After the unmount of the dialog: Headless UI then gives the focus to the last element it knew, in a microtask
    window.setTimeout(() => {
      const active = document.activeElement;
      if (active !== null && active !== document.body) {
        return;
      }
      const element = button?.isConnected ? button : (itemId && document.getElementById(itemId)) || document.querySelector('h1');
      if (element instanceof HTMLElement) {
        if (element.tagName === 'H1' && !element.hasAttribute('tabindex')) {
          element.tabIndex = -1;
        }
        focusInView(element);
      }
    }, 0);
  };

  return (
    <ReportContext.Provider value={actions}>
      {children}
      {target !== null && (
        <ReportDialog
          key={target.cuid}
          open={open}
          community={community}
          target={target}
          operator={{ name: instance?.operator ?? '', contact: instance?.contactEmail ?? '' }}
          onClose={() => setOpen(false)}
          onAfterClose={afterClose}
          onSent={(message) => {
            setOpen(false);
            showToast({
              severity: 'success',
              summary: message,
              action: { label: REPORT_WORDS.yourReports, href: route(USER_REPORTS_URL) },
            });
          }}
        />
      )}
    </ReportContext.Provider>
  );
}

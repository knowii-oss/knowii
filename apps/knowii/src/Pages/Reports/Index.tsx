import { useEffect, useRef, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import type { ModerationDecision, Paginated, Report } from '@knowii/common';
import {
  knowiiApiClient,
  REPORT_ITEM_KIND_LABELS,
  REPORT_REASON_LABELS,
  useAppData,
  USER_REPORTS_DECISION_QUERY_PARAM,
  USER_REPORTS_PAGE_SIZE,
  USER_REPORTS_REPORT_QUERY_PARAM,
  USER_REPORTS_URL,
  USER_REPORTS_VIEW_QUERY_PARAM,
} from '@knowii/common';
import { FaFlag } from 'react-icons/fa6';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import { caseDate } from '@/Components/Moderation/moderation-words';
import { decisionAnchor, reportAnchor } from '@/Components/Reports/anchors';
import { kindInCommunity, REPORT_WORDS } from '@/Components/Reports/report-words';
import {
  Button,
  ConfirmDialog,
  EmptyState,
  focusInView,
  LinkTabs,
  LoadMoreButton,
  PageHeading,
  useAccountTimeZone,
  useFocusAfterRender,
} from '@/Components/ui';

interface Props {
  // WARNING: aligned with UserReportsPageController::index
  view: 'sent' | 'decisions';
  // The first page of the open view; the other list is empty
  reports: Report[];
  decisions: ModerationDecision[];
  // The offset of "Load more", null at the end of the list
  nextOffset: number | null;
}

const linkClasses =
  'touch-target w-fit rounded text-secondary-text underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary';
const rowClasses =
  'flex scroll-mt-24 scroll-mb-4 flex-col gap-2 rounded-lg border border-border p-4 outline-none focus:outline-2 focus:outline-offset-2 focus:outline-solid focus:outline-primary';

/**
 * "Your reports" (#1394, reports design 6.3): the reports that the person sent, with the result in the words of the server
 * and "Withdraw" while a report is open; and the decisions about their content or their membership, each with its statement
 * of reasons (section 11.3) and the copy of the content. In every community, also one that they left.
 */
export default function UserReportsPage({ view, reports, decisions, nextOffset }: Props) {
  const showsDecisions = view === 'decisions';
  return (
    <AppLayout
      browserPageTitle={REPORT_WORDS.yourReports}
      breadcrumbItems={[{ label: REPORT_WORDS.yourReports }]}
      breadcrumbHome={breadcrumbHome()}
      titleInContent
      contentWidth="form"
    >
      <div className="flex flex-col gap-6">
        <PageHeading id="your-reports-title" tabIndex={-1} className="w-fit rounded-sm focus-visible:outline-primary">
          {REPORT_WORDS.yourReports}
        </PageHeading>
        <LinkTabs
          ariaLabel={REPORT_WORDS.viewsLabel}
          items={[
            { label: REPORT_WORDS.sent, href: route(USER_REPORTS_URL), current: !showsDecisions },
            {
              label: REPORT_WORDS.decisions,
              href: route(USER_REPORTS_URL, { [USER_REPORTS_VIEW_QUERY_PARAM]: 'decisions' }),
              current: showsDecisions,
            },
          ]}
        />
        {showsDecisions ? (
          <DecisionList key="decisions" decisions={decisions} nextOffset={nextOffset} />
        ) : (
          <SentList key="sent" reports={reports} nextOffset={nextOffset} />
        )}
      </div>
    </AppLayout>
  );
}

/**
 * The rows of a list with "Load more": the focus goes to the first new row
 */
function useRows<T extends { cuid: string }>(
  first: T[],
  firstNextOffset: number | null,
  load: (limit: number, offset: number) => Promise<{ ok: true; data: Paginated<T> } | { ok: false; message: string }>,
  anchor: (cuid: string) => string,
) {
  const [items, setItems] = useState(first);
  const [nextOffset, setNextOffset] = useState(firstNextOffset);
  const [loaded, setLoaded] = useState<number | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(false);
  const focusAfterRender = useFocusAfterRender();

  // The server sent the page again (another visit): the list starts again
  const [shown, setShown] = useState(first);
  if (shown !== first) {
    setShown(first);
    setItems(first);
    setNextOffset(firstNextOffset);
    setLoaded(null);
    setError(null);
  }

  const loadMore = async () => {
    if (loading || nextOffset === null) {
      return;
    }
    setLoading(true);
    const result = await load(USER_REPORTS_PAGE_SIZE, nextOffset);
    setLoading(false);
    if (!result.ok) {
      setError(result.message);
      return;
    }
    const known = new Set(items.map((item) => item.cuid));
    const added = result.data.items.filter((item) => !known.has(item.cuid));
    setItems([...items, ...added]);
    setNextOffset(result.data.pagination.nextOffset);
    setLoaded(added.length);
    setError(null);
    const target = added[0];
    if (target) {
      focusAfterRender(() => document.getElementById(anchor(target.cuid)));
    }
  };

  /**
   * Takes a row away. The next pages move up by one row
   */
  const remove = (cuid: string) => {
    setItems((current) => current.filter((item) => item.cuid !== cuid));
    setNextOffset((offset) => (offset === null ? null : offset - 1));
  };

  /**
   * Reads the part of the list around a row again, and shows what the server gives. Answers the row of now, null when that
   * part no longer holds it, or undefined when the server did not answer
   */
  const refresh = async (cuid: string): Promise<T | null | undefined> => {
    const index = items.findIndex((item) => item.cuid === cuid);
    // The row in the middle: it moved when rows came or went since the page loaded
    const result = await load(USER_REPORTS_PAGE_SIZE, Math.max(0, index - USER_REPORTS_PAGE_SIZE / 2));
    if (!result.ok) {
      return undefined;
    }
    const fresh = new Map(result.data.items.map((item) => [item.cuid, item]));
    setItems((current) => current.map((item) => fresh.get(item.cuid) ?? item));
    return fresh.get(cuid) ?? null;
  };

  return { items, nextOffset, loaded, error, loading, loadMore, remove, refresh };
}

/**
 * The row that the address of the page names gets the focus: by its hash, else by its query, because the hash is lost when
 * the sign-in page comes first
 */
function useLinkedRow(anchor: (cuid: string) => string, parameter: string) {
  useEffect(() => {
    const { hash, search } = window.location;
    const cuid = new URLSearchParams(search).get(parameter);
    const id = hash.startsWith(`#${anchor('')}`) ? hash.slice(1) : cuid !== null ? anchor(cuid) : null;
    const target = id !== null ? document.getElementById(id) : null;
    if (!target) {
      return;
    }
    focusInView(target);
    // After Back, Forward or a reload, Inertia restores the old scroll position in the frame that follows its event
    // `navigate`. The row that has the focus comes into view after that, in the same frame
    let frame = 0;
    const stop = router.on('navigate', () => {
      stop();
      frame = window.requestAnimationFrame(() => {
        if (document.activeElement === target) {
          // The scroll of the page is smooth: the one of the router is stopped first, else it goes on after this one
          window.scrollTo({ top: window.scrollY, behavior: 'instant' });
          target.scrollIntoView({ block: 'nearest', behavior: 'instant' });
        }
      });
    });
    return () => {
      stop();
      window.cancelAnimationFrame(frame);
    };
  }, [anchor, parameter]);
}

function MoreRows({ rows }: { rows: Pick<ReturnType<typeof useRows>, 'loaded' | 'error' | 'loading' | 'loadMore' | 'nextOffset'> }) {
  return (
    <>
      <p role="status" aria-live="polite" className="sr-only">
        {rows.loaded !== null ? `${rows.loaded} more loaded` : ''}
      </p>
      {rows.error !== null && (
        <p role="alert" className="text-center text-sm text-danger-text">
          {rows.error}
        </p>
      )}
      {rows.nextOffset !== null && (
        <LoadMoreButton onClick={() => void rows.loadMore()} loading={rows.loading}>
          {REPORT_WORDS.loadMore}
        </LoadMoreButton>
      )}
    </>
  );
}

function SentList({ reports, nextOffset }: { reports: Report[]; nextOffset: number | null }) {
  const zone = useAccountTimeZone();
  const { showToast } = useAppData();
  const rows = useRows(reports, nextOffset, knowiiApiClient.users.reports.list, reportAnchor);
  // The line and the email about a result open one report (#1480)
  useLinkedRow(reportAnchor, USER_REPORTS_REPORT_QUERY_PARAM);
  const [asking, setAsking] = useState<Report | null>(null);
  // The row that gets the focus once the question is closed after a withdraw: the button that opened it is gone
  const focusAfterClose = useRef<string | null>(null);

  const withdraw = async () => {
    if (asking === null) {
      return undefined;
    }
    const result = await knowiiApiClient.communities.reports.withdraw(asking.community.cuid, asking.cuid);
    // The server refused: the report may have changed since the page loaded (its case was decided). The row shows its state of now
    const refused = !result.ok && result.status >= 400 && result.status < 500;
    const current = refused ? await rows.refresh(asking.cuid) : undefined;
    const decided = !!current && current.result !== 'open';
    const goes = result.ok || (result.status === 404 && current === null);
    if (!result.ok && !decided && !goes) {
      return result.message;
    }
    if (goes) {
      const index = rows.items.findIndex((item) => item.cuid === asking.cuid);
      const neighbour = rows.items[index + 1] ?? rows.items[index - 1];
      focusAfterClose.current = neighbour ? reportAnchor(neighbour.cuid) : 'your-reports-title';
      rows.remove(asking.cuid);
    } else {
      focusAfterClose.current = reportAnchor(asking.cuid);
    }
    // Nothing is left to ask about this report: the question closes, and the message says why
    showToast(result.ok ? { severity: 'success', summary: REPORT_WORDS.withdrawn } : { severity: 'error', summary: result.message });
    setAsking(null);
    return undefined;
  };

  return (
    <>
      {rows.items.length === 0 && rows.nextOffset === null ? (
        <EmptyState icon={<FaFlag />} title={REPORT_WORDS.noReport} />
      ) : (
        <ul aria-label={REPORT_WORDS.sent} className="flex flex-col gap-3">
          {rows.items.map((report) => (
            <li key={report.cuid} id={reportAnchor(report.cuid)} tabIndex={-1} className={rowClasses}>
              <h2 className="text-lg font-bold wrap-anywhere">{kindInCommunity(report)}</h2>
              <p className="flex flex-wrap gap-x-3 text-sm">
                <span className="font-semibold">{report.result_label}</span>
                <span className="text-muted">{caseDate(report.created_at, zone)}</span>
              </p>
              <p className="text-sm">{`${REPORT_WORDS.reason}: ${REPORT_REASON_LABELS[report.reason]}`}</p>
              {report.text && (
                <p className="text-sm whitespace-pre-wrap wrap-anywhere">
                  {REPORT_WORDS.yourText}: <span dir="auto">{report.text}</span>
                </p>
              )}
              {/* Who decided, or why nobody did, and how to contest: the words of the server (#1480) */}
              {report.result_text !== null && <p className="text-sm wrap-anywhere">{report.result_text}</p>}
              {(report.item_url !== null || report.result === 'open') && (
                <div className="flex flex-wrap items-center gap-x-4 gap-y-1">
                  {report.item_url !== null && (
                    <Link href={report.item_url} className={linkClasses}>
                      {`Open the ${REPORT_ITEM_KIND_LABELS[report.item_kind]}`}
                    </Link>
                  )}
                  {report.result === 'open' && (
                    <Button
                      size="sm"
                      variant="secondary"
                      aria-label={`Withdraw your report: ${kindInCommunity(report)}`}
                      onClick={() => setAsking(report)}
                    >
                      {REPORT_WORDS.withdraw}
                    </Button>
                  )}
                </div>
              )}
            </li>
          ))}
        </ul>
      )}
      <MoreRows rows={rows} />
      <ConfirmDialog
        open={asking !== null}
        onClose={() => setAsking(null)}
        onAfterClose={() => {
          const target = focusAfterClose.current;
          focusAfterClose.current = null;
          if (target !== null) {
            // After the unmount of the dialog: Headless UI then gives the focus to the last element it knew, in a microtask
            window.setTimeout(() => document.getElementById(target)?.focus(), 0);
          }
        }}
        title={REPORT_WORDS.withdrawQuestion}
        description={REPORT_WORDS.withdrawText}
        cancelLabel={REPORT_WORDS.cancel}
        confirmLabel={REPORT_WORDS.withdraw}
        onConfirm={withdraw}
      />
    </>
  );
}

function DecisionList({ decisions, nextOffset }: { decisions: ModerationDecision[]; nextOffset: number | null }) {
  const rows = useRows(decisions, nextOffset, knowiiApiClient.users.moderationDecisions.list, decisionAnchor);
  // "See why" of a marker, and the line and the email about a decision (#1480), open one decision
  useLinkedRow(decisionAnchor, USER_REPORTS_DECISION_QUERY_PARAM);

  return (
    <>
      {rows.items.length === 0 && rows.nextOffset === null ? (
        <EmptyState icon={<FaFlag />} title={REPORT_WORDS.noDecision} />
      ) : (
        <ul aria-label={REPORT_WORDS.decisions} className="flex flex-col gap-4">
          {rows.items.map((decision) => (
            <li key={decision.cuid} id={decisionAnchor(decision.cuid)} tabIndex={-1} className={rowClasses}>
              {/* The statement of reasons: the words of the server, as they come */}
              <h2 className="text-lg font-bold wrap-anywhere">{decision.statement.decision}</h2>
              {decision.statement.about !== null && <p>{decision.statement.about}</p>}
              {decision.statement.rule !== null && <p>{decision.statement.rule}</p>}
              {decision.note && (
                <p className="whitespace-pre-wrap wrap-anywhere">
                  {`${REPORT_WORDS.note}: `}
                  <span dir="auto">{decision.note}</span>
                </p>
              )}
              <p>{decision.statement.origin}</p>
              <p>{decision.statement.effect}</p>
              <p className="wrap-anywhere">{decision.statement.contest}</p>
              {(decision.content_title || decision.content_copy) && (
                <div className="flex flex-col gap-2">
                  {/* Kept content is not "What was removed": the decision removed the member only */}
                  <h3 className="text-sm font-semibold">
                    {decision.content_action === 'kept' ? REPORT_WORDS.aboutHeading : REPORT_WORDS.removedHeading}
                  </h3>
                  {decision.content_title && (
                    <p dir="auto" className="font-semibold wrap-anywhere">
                      {decision.content_title}
                    </p>
                  )}
                  {decision.content_copy && (
                    <p dir="auto" className="rounded-lg border border-border bg-well p-3 whitespace-pre-wrap wrap-anywhere">
                      {decision.content_copy}
                    </p>
                  )}
                </div>
              )}
            </li>
          ))}
        </ul>
      )}
      <MoreRows rows={rows} />
    </>
  );
}

import { useRef, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import type { Community, ModerationCase, NavigationSpaceGroup } from '@knowii/common';
import {
  COMMUNITY_URL,
  formatShortStart,
  MEMBER_URL,
  MODERATION_CASE_URL,
  MODERATION_CASES_URL,
  REPORT_REASON_LABELS,
  useTypedPage,
} from '@knowii/common';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import CommunityIcon from '@/Components/Communities/CommunityIcon';
import { CommunityShell } from '@/Components/Spaces/CommunityShell';
import { DecisionReasons } from '@/Components/Moderation/DecisionReasons';
import { MessageWindow } from '@/Components/Moderation/MessageWindow';
import { ModerationDecisionForm } from '@/Components/Moderation/ModerationDecisionForm';
import { caseDate, caseTitle, copiedOn, goneText, MODERATION_WORDS, stateLine } from '@/Components/Moderation/moderation-words';
import type { BreadcrumbItem } from '@/Components/ui';
import { PageHeading, sentence, useAccountTimeZone, useFocusAfterRender } from '@/Components/ui';

interface Props {
  // WARNING: aligned with ModerationCasePageController::show
  community: Community;
  spaceGroups: NavigationSpaceGroup[];
  // With its large fields: the copy, the item as it is now, the reports, the earlier decisions, `held`,
  // `can_remove_member` and `next_case_cuid`
  moderationCase: ModerationCase;
}

const linkClasses =
  'touch-target rounded text-secondary-text underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary';

/**
 * The page of one report for the team (#1394, reports design 6.4 points 5 to 9): the content as it was reported, the
 * reports with who sent them, the earlier decisions on the item, and the form of the decision while the case is open. A
 * decided case shows its rule and its note under the state line.
 * After the save, the state line gets the focus, with "Next open report" when there is one. When another person decided
 * first, the answer of the server gets it: it is above the state line, so both are in view.
 */
export default function ModerationShowPage({ community, spaceGroups, moderationCase: initialCase }: Props) {
  const zone = useAccountTimeZone();
  const contactEmail = useTypedPage().props.instance?.contactEmail ?? '';
  const [moderationCase, setModerationCase] = useState(initialCase);
  const stateRef = useRef<HTMLParagraphElement>(null);
  const noticeRef = useRef<HTMLParagraphElement>(null);
  const focusAfterRender = useFocusAfterRender();
  // The answer of the server when the case changed under the form: "Ana decided already: Kept."
  const [notice, setNotice] = useState<string | null>(null);

  // The server sent the case again (a reload after a decision of another person)
  const [shownCase, setShownCase] = useState(initialCase);
  if (shownCase !== initialCase) {
    setShownCase(initialCase);
    setModerationCase(initialCase);
  }

  const kind = moderationCase.item_kind;
  const isOpen = moderationCase.status === 'open';
  // The item went or became a marker: the case closes at night. The profile of a person who left can still be kept
  const profileOfAPerson = kind === 'profile' && moderationCase.author !== null;
  const gone = isOpen && (!moderationCase.current || moderationCase.current.is_marker) && !profileOfAPerson;
  const reports = moderationCase.reports ?? [];
  const earlier = moderationCase.earlier_decisions ?? [];
  const title = caseTitle(moderationCase);
  const date = (value: Date | string | null) => (value === null ? '' : caseDate(value, zone));

  const breadcrumbItems: BreadcrumbItem[] = [
    {
      label: community.name,
      href: route(COMMUNITY_URL, { communitySlug: community.slug }),
      icon: <CommunityIcon visibility={community.visibility} />,
    },
    { label: MODERATION_WORDS.queueTitle, href: route(MODERATION_CASES_URL, { communitySlug: community.slug }) },
    { label: title },
  ];

  return (
    <AppLayout
      browserPageTitle={`${title}, ${formatShortStart(moderationCase.created_at, zone)} - ${community.name}`}
      breadcrumbItems={breadcrumbItems}
      breadcrumbHome={breadcrumbHome()}
      titleInContent
    >
      <CommunityShell community={community} spaceGroups={spaceGroups} contentWidth="readable">
        <div className="flex flex-col gap-8">
          <div className="flex flex-col gap-2">
            <PageHeading>{title}</PageHeading>
            {/* The form says it next to "Save decision" while it is there */}
            {notice !== null && (!isOpen || gone) && (
              <p
                ref={noticeRef}
                tabIndex={-1}
                role="alert"
                className="wrap-anywhere text-danger-text focus-visible:outline-2 focus-visible:outline-primary"
              >
                {notice}
              </p>
            )}
            {!isOpen && (
              <p ref={stateRef} tabIndex={-1} className="font-semibold wrap-anywhere focus-visible:outline-2 focus-visible:outline-primary">
                {stateLine(moderationCase, date(moderationCase.decided_at ?? moderationCase.closed_at))}
              </p>
            )}
            {!isOpen && <DecisionReasons decision={moderationCase} />}
            {!isOpen && moderationCase.next_case_cuid && (
              <p>
                <Link
                  href={route(MODERATION_CASE_URL, { communitySlug: community.slug, moderationCase: moderationCase.next_case_cuid })}
                  className={linkClasses}
                >
                  {MODERATION_WORDS.nextCase}
                </Link>
              </p>
            )}
          </div>

          <section aria-labelledby="case-content" className="flex flex-col gap-2">
            <h2 id="case-content" className="text-lg font-bold">
              {MODERATION_WORDS.contentHeading}
            </h2>
            {moderationCase.content_copied_at && (
              <p className="text-sm text-muted">{copiedOn(moderationCase.source, date(moderationCase.content_copied_at))}</p>
            )}
            {kind === 'direct_message' && <p className="text-sm font-semibold">{MODERATION_WORDS.reportedMessage}</p>}
            {moderationCase.content_title && (
              <p dir="auto" className="font-semibold wrap-anywhere">
                {moderationCase.content_title}
              </p>
            )}
            {moderationCase.content_copy && (
              <p dir="auto" className="rounded-lg border border-border bg-well p-3 whitespace-pre-wrap wrap-anywhere">
                {moderationCase.content_copy}
              </p>
            )}
            {/* The window of a direct message (5.3): only while the case is open */}
            {isOpen && <MessageWindow lines={moderationCase.context ?? []} date={date} />}
            {moderationCase.current?.changed && (
              <p className="text-sm">
                <span className="font-semibold">{MODERATION_WORDS.changedSince}</span>
                {/* A direct message has no address: only its participants open a conversation */}
                {moderationCase.current.url !== null && (
                  <>
                    {' '}
                    <Link href={moderationCase.current.url} className={linkClasses}>
                      {MODERATION_WORDS.openCurrent}
                    </Link>
                  </>
                )}
              </p>
            )}
            {/* The copy of an event leaves out its meeting link and its place: they are on its page */}
            {kind === 'event' && isOpen && moderationCase.current?.url && !moderationCase.current.changed && (
              <p className="text-sm">
                <Link href={moderationCase.current.url} className={linkClasses}>
                  {MODERATION_WORDS.openEvent}
                </Link>
              </p>
            )}
            {gone && <p className="font-semibold">{goneText(kind)}</p>}
          </section>

          <section aria-labelledby="case-reports" className="flex flex-col gap-2">
            <h2 id="case-reports" className="text-lg font-bold">
              {MODERATION_WORDS.reportsHeading}
            </h2>
            {moderationCase.source === 'team' ? (
              <p>{`${MODERATION_WORDS.foundByTeam}.`}</p>
            ) : reports.length === 0 ? (
              moderationCase.held && <p>{MODERATION_WORDS.heldNoReport}</p>
            ) : (
              <ul className="flex flex-col gap-3">
                {reports.map((report) => (
                  <li key={report.cuid} className="flex flex-col gap-1 rounded-lg border border-border p-3">
                    <p className="flex flex-wrap items-center gap-x-2">
                      {report.reporter ? (
                        <Link
                          dir="auto"
                          href={route(MEMBER_URL, { communitySlug: community.slug, username: report.reporter.username })}
                          className={`${linkClasses} min-w-0 wrap-anywhere`}
                        >
                          {report.reporter.name}
                        </Link>
                      ) : (
                        <span>{MODERATION_WORDS.deletedMember}</span>
                      )}
                      <span className="font-semibold">{REPORT_REASON_LABELS[report.reason]}</span>
                      <span className="text-muted">{date(report.created_at)}</span>
                    </p>
                    {report.is_mine && <p className="text-sm font-semibold">{MODERATION_WORDS.youReported}</p>}
                    {report.text && (
                      <p dir="auto" className="whitespace-pre-wrap wrap-anywhere">
                        {report.text}
                      </p>
                    )}
                  </li>
                ))}
              </ul>
            )}
          </section>

          {earlier.length > 0 && (
            <section aria-labelledby="case-earlier" className="flex flex-col gap-2">
              <h2 id="case-earlier" className="text-lg font-bold">
                {MODERATION_WORDS.earlierHeading}
              </h2>
              <ul className="flex flex-col gap-3">
                {earlier.map((decision) => (
                  <li key={decision.cuid} className="flex flex-col gap-1">
                    <p className="wrap-anywhere">{sentence`${decision.result}. Decided by ${decision.decided_by?.name ?? MODERATION_WORDS.deletedMember} on ${date(decision.decided_at)}.`}</p>
                    <DecisionReasons decision={decision} />
                  </li>
                ))}
              </ul>
            </section>
          )}

          {isOpen && !gone && (
            <section aria-labelledby="case-decision" className="flex flex-col gap-3">
              <h2 id="case-decision" className="text-lg font-bold">
                {MODERATION_WORDS.decisionHeading}
              </h2>
              <ModerationDecisionForm
                moderationCase={moderationCase}
                communityCuid={community.cuid}
                communityName={community.name}
                contactEmail={contactEmail}
                onDecided={(decided) => {
                  setNotice(null);
                  setModerationCase(decided);
                  focusAfterRender(() => stateRef.current);
                  router.reload({ only: ['community'] });
                }}
                onStale={(message) => {
                  setNotice(message);
                  router.reload({
                    only: ['moderationCase', 'community'],
                    onSuccess: () => focusAfterRender(() => noticeRef.current),
                  });
                }}
              />
            </section>
          )}
        </div>
      </CommunityShell>
    </AppLayout>
  );
}

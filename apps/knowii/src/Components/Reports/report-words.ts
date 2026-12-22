import type { Report, ReportItemKind, ReportReason } from '@knowii/common';
import { REPORT_ITEM_KIND_LABELS } from '@knowii/common';

/**
 * The words of a report on the screens of a member (#1394, reports design 6.2 and 6.3). The words of a result, of the
 * status after a send, of a limit and of the statement of reasons come from the server: no screen builds them.
 */
export const REPORT_WORDS = {
  menuLabel: 'More actions',
  report: 'Report',
  whyLegend: 'Why are you reporting this?',
  textOptional: 'What should the team know?',
  textRequired: 'What is wrong? (required)',
  goodFaith: 'I believe that this report is correct and complete.',
  send: 'Send report',
  cancel: 'Cancel',
  close: 'Close',
  yourReports: 'Your reports',
  sent: 'Reports you sent',
  decisions: 'Decisions about your content',
  viewsLabel: 'Your reports by kind',
  noReport: 'You have not reported anything.',
  noDecision: 'No decision about your content.',
  loadMore: 'Load more',
  withdraw: 'Withdraw',
  withdrawQuestion: 'Withdraw your report?',
  withdrawText: 'The team no longer sees it. You cannot undo this.',
  withdrawn: 'Report withdrawn',
  reason: 'Reason',
  yourText: 'What you wrote',
  note: 'Note of the team',
  removedHeading: 'What was removed',
  aboutHeading: 'What the decision was about',
} as const;

/**
 * One line of help under each reason that needs one
 */
export const REPORT_REASON_HELP: Partial<Record<ReportReason, string>> = {
  spam: 'Advertising, repeated messages, links nobody asked for',
  harassment: 'It attacks or threatens a person or a group',
};

export function reportThis(kind: ReportItemKind): string {
  return `Report this ${REPORT_ITEM_KIND_LABELS[kind]}`;
}

export function whoSees(community: string, author: string | null): string {
  return `Only the team of ${community} sees your report, with your name. ${author ?? 'The author'} is not told who reported.`;
}

export function operatorAlsoGetsIt(operator: string): string {
  return `${operator}, who runs this platform, also gets your report, without your name.`;
}

export function messageWindow(author: string | null): string {
  return `The team will see this message and up to 5 earlier messages that ${author ?? 'the author'}, you or another person who reported it wrote in this conversation. A message of another participant in between shows without its text or name. They will not see the rest.`;
}

export function onlyTwoPeople(author: string): string {
  return `You and ${author} are the only people in this conversation. If the team removes the message, ${author} is told that a report started it, so they can tell that you sent it.`;
}

export function ownerRunsCommunity(owner: string, operator: string, contact: string): string {
  return `${owner} runs this community, so its team cannot decide on what they write. To report it, write to ${operator}, who runs this platform: ${contact}.`;
}

export const OWNER_RUNS_PLATFORM = 'The owner of this community also runs this platform. Your email goes to them.';

export function noLongerThere(kind: ReportItemKind): string {
  return `This ${REPORT_ITEM_KIND_LABELS[kind]} is no longer there.`;
}

/**
 * "Post in Example community"; a direct message and a profile too: the community is where the report was sent
 */
export function kindInCommunity(report: Pick<Report, 'item_kind' | 'community'>): string {
  const kind = REPORT_ITEM_KIND_LABELS[report.item_kind];
  return `${kind.charAt(0).toUpperCase()}${kind.slice(1)} in ${report.community.name}`;
}

export function notDecidedText(operator: string, contact: string): string {
  return `The team did not decide. You can write to ${operator}, who runs this platform: ${contact}.`;
}

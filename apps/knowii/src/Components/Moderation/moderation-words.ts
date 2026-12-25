import type { ReactNode } from 'react';
import type { ModerationCase, ReportItemKind } from '@knowii/common';
import { isolate, REPORT_ITEM_KIND_LABELS } from '@knowii/common';
import { sentence } from '@/Components/ui';

/**
 * The words of the queue of the team and of the page of a case (#1394, reports design 6.4). The words of a result
 * ("Kept", "Removed", "No longer there") come from the server, in `result`: no screen builds them.
 */
export const MODERATION_WORDS = {
  queueTitle: 'Reports',
  menuLabel: 'Reports',
  menuCountLabel: 'open',
  tabsLabel: 'Reports by state',
  open: 'Open',
  closed: 'Closed',
  emptyOpenTitle: 'No open reports.',
  emptyOpenText: 'When a member reports something you can act on, it shows here.',
  emptyClosedTitle: 'No decision yet.',
  listLabel: 'Open reports',
  closedListLabel: 'Closed reports',
  loadMore: 'Load more',
  loadOlder: 'Load older',
  loadFailed: 'Failed to load the reports.',
  deletedMember: 'Deleted member',
  directMessage: 'Direct message',
  profile: 'Profile',
  contentHeading: 'The content',
  reportedMessage: 'Reported message',
  windowHeading: 'Earlier messages in this conversation',
  windowOther: 'A message of another participant',
  windowDeleted: 'This message was deleted.',
  changedSince: 'Changed since the report',
  openCurrent: 'Open the current version',
  openEvent: 'Open the event',
  reportsHeading: 'Reports',
  youReported: 'You reported this',
  heldNoReport: 'No report is left. The operator holds this case.',
  earlierHeading: 'Earlier decisions on this item',
  decisionHeading: 'Your decision',
  whatDoYouDo: 'What do you do?',
  memberLegend: 'The member',
  removalLegend: 'The removal',
  keep: 'Keep it',
  whichRule: 'Which rule does it break?',
  chooseRule: 'Choose a rule',
  noteHint: 'Name the law or the rule, and say why',
  save: 'Save decision',
  saved: 'Decision saved',
  nextCase: 'Next open report',
  lostRight: 'You can no longer decide on this report.',
  cancel: 'Cancel',
  ruleLabel: 'Rule',
  noteLabel: 'Note to the author',
  textLabel: 'What they wrote',
  foundByTeam: 'The team found it',
} as const;

/**
 * "Report on a post by Ana", "Report on an event by Ana", or "Decision on a post by Ana" when the team removed it without a
 * report. A plain string: the title of the browser and the breadcrumb have it too
 */
export function caseTitle(moderationCase: Pick<ModerationCase, 'item_kind' | 'author' | 'source'>): string {
  const kind = REPORT_ITEM_KIND_LABELS[moderationCase.item_kind];
  return `${moderationCase.source === 'team' ? 'Decision' : 'Report'} on ${/^[aeiou]/.test(kind) ? 'an' : 'a'} ${kind} by ${isolate(authorName(moderationCase))}`;
}

export function authorName(moderationCase: Pick<ModerationCase, 'author'>): string {
  return moderationCase.author?.name ?? MODERATION_WORDS.deletedMember;
}

/**
 * The title of a case in the queue, with the kind and the place of the item and its author: "Post in General by Ana", "Direct
 * message by Ana", "Profile by Ana"
 */
export function caseLine(moderationCase: Pick<ModerationCase, 'item_kind' | 'space' | 'author'>): ReactNode {
  const { item_kind: kind, space } = moderationCase;
  const author = authorName(moderationCase);
  if (kind === 'direct_message' || kind === 'profile') {
    return sentence`${kind === 'profile' ? MODERATION_WORDS.profile : MODERATION_WORDS.directMessage} by ${author}`;
  }
  const label = capitalized(REPORT_ITEM_KIND_LABELS[kind]);
  return space ? sentence`${label} in ${space.name} by ${author}` : sentence`${label} by ${author}`;
}

/**
 * "1 person reported", "3 people reported"
 */
export function peopleReported(count: number): string {
  return count === 1 ? '1 person reported' : `${count} people reported`;
}

/**
 * "Remove the post"; for a profile, the action is the removal of the member
 */
export function removeLabel(kind: ReportItemKind, name: string): string {
  return kind === 'profile' ? `Remove ${isolate(name)} from the community` : `Remove the ${REPORT_ITEM_KIND_LABELS[kind]}`;
}

/**
 * "Also delete the comments (3)" for a post, "Also delete the replies (2)" for a comment
 */
export function repliesLabel(kind: ReportItemKind, count: number): string {
  return kind === 'post' ? `Also delete the comments (${count})` : `Also delete the replies (${count})`;
}

export function removeMemberLabel(name: string): string {
  return `Also remove ${isolate(name)} from the community`;
}

export function noteLabel(name: string, required: boolean): string {
  return `Note to ${isolate(name)} (they see it)${required ? ' (required)' : ''}`;
}

/**
 * Under the chosen rule: the sentence that the author gets in the statement, in the words of the server (#1480)
 */
export function ruleText(name: string, text: string): ReactNode {
  return sentence`What ${name} reads: ${text}`;
}

export function removeMemberQuestion(name: string, community: string): { title: ReactNode; text: string; confirm: ReactNode } {
  return {
    title: sentence`Remove ${name} from ${community}?`,
    text: 'They lose access to it and cannot join again by themselves. What they wrote stays.',
    confirm: sentence`Remove ${name}`,
  };
}

export function goneText(kind: ReportItemKind): string {
  return `This ${REPORT_ITEM_KIND_LABELS[kind]} is no longer there. The report closes by itself.`;
}

export function formerMemberText(name: string): string {
  return `${isolate(name)} is no longer a member of this community.`;
}

export function threatLine(contact: string): string {
  return `A threat to the life or safety of a person: write to ${contact} at once.`;
}

/**
 * The state line of a closed case: "Decided by Ana on Dec 20, 2026: Kept." or "Closed on Dec 20, 2026: No longer there."
 */
export function stateLine(moderationCase: Pick<ModerationCase, 'status' | 'decided_by' | 'result'>, date: string): ReactNode {
  if (moderationCase.status === 'decided') {
    return sentence`Decided by ${moderationCase.decided_by?.name ?? MODERATION_WORDS.deletedMember} on ${date}: ${moderationCase.result}.`;
  }
  return `Closed on ${date}: ${moderationCase.result}.`;
}

/**
 * The day of the copy: "As reported on Dec 20, 2026", or "As it was on Dec 20, 2026" when the team found it
 */
export function copiedOn(source: ModerationCase['source'], date: string): string {
  return source === 'team' ? `As it was on ${date}` : `As reported on ${date}`;
}

/**
 * Said before the send of a removal: the person reads the rule and the note
 */
export function readsNote(name: string): string {
  return `${isolate(name)} will read the rule and your note in their account. They will not read your name.`;
}

/**
 * A date in words, in the zone of the account when it has one: "Dec 20, 2026"
 */
export function caseDate(value: Date | string, zone: string | null): string {
  const date = value instanceof Date ? value : new Date(value);
  if (Number.isNaN(date.getTime())) {
    return '';
  }
  try {
    return new Intl.DateTimeFormat('en-US', { dateStyle: 'medium', ...(zone ? { timeZone: zone } : {}) }).format(date);
  } catch {
    return new Intl.DateTimeFormat('en-US', { dateStyle: 'medium' }).format(date);
  }
}

function capitalized(text: string): string {
  return text.charAt(0).toUpperCase() + text.slice(1);
}

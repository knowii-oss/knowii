import type { NotificationEmailGroup } from '@knowii/common';

/**
 * The words of the stop page of a notification email (#1478, ADR 0054), in one place: the owner approved them word for word
 * (points 1 to 16 of "The words" of the brief), but for the undone state (#1393). A word changes here, and nowhere else. The specs read these values. The page
 * names no person, no address and no community: the link of an email can be forwarded. One email can hold several groups
 * (#1393, ADR 0084): the page names each one.
 */

// What each group holds, as it shows in a sentence and on a button
const EMAIL_GROUP_PARTS = {
  replies_and_mentions: ['replies', 'mentions'],
  direct_messages: ['direct messages'],
  important_news: ['important news'],
  weekly_summary: ['the weekly summary'],
  events: ['events'],
  // The managers of a community that is nearly full or full (#1910)
  member_places: ['places for members'],
  // The people of a cohort, and the ones with a kept place (#2064)
  cohorts: ['cohorts'],
} as const satisfies Record<NotificationEmailGroup, readonly string[]>;

/**
 * The groups in a sentence: "replies, mentions and direct messages"
 */
export const emailGroupNames = (groups: readonly NotificationEmailGroup[]): string => {
  const parts: string[] = groups.flatMap((group) => [...EMAIL_GROUP_PARTS[group]]);
  const last = parts.pop() ?? '';

  return parts.length === 0 ? last : `${parts.join(', ')} and ${last}`;
};

const isSummary = (groups: readonly NotificationEmailGroup[]): boolean => groups.length === 1 && groups[0] === 'weekly_summary';

// The answers of the API for a person who is not in the community any more, or for a community that is gone (`noCommunity`)
export const NO_COMMUNITY_STATUSES: readonly number[] = [403, 404];

export const MAIL_STOP_WORDS = {
  // The confirm state: the browser title and the heading
  confirmTitle: (groups: readonly NotificationEmailGroup[]): string =>
    isSummary(groups) ? 'Stop the weekly summary?' : `Stop emails about ${emailGroupNames(groups)}?`,
  confirmText: 'Press the button to stop these emails. Nothing changes before you press it.',
  confirmButton: (groups: readonly NotificationEmailGroup[]): string =>
    isSummary(groups) ? 'Stop the weekly summary' : `Stop emails about ${emailGroupNames(groups)}`,

  // The done state
  doneTitle: (groups: readonly NotificationEmailGroup[]): string =>
    isSummary(groups)
      ? 'You will not get the weekly summary any more.'
      : `You will not get emails about ${emailGroupNames(groups)} any more.`,
  // Only the people who manage a community get the emails about places for members
  doneEveryCommunity: (groups: readonly NotificationEmailGroup[]): string =>
    groups.every((group) => group === 'member_places')
      ? 'This counts for every community that you manage.'
      : 'This counts for every community that you are in.',
  doneStillArrives: 'You still get sign-in links and the emails about your account. You still get the other emails that you chose.',
  undo: 'Undo',

  // The done state, for the reader who is signed in to the account of the link (#1393)
  moreTitle: 'Do you want less email?',
  pauseTwoWeeks: 'Pause all email for 2 weeks',
  pauseOneMonth: 'Pause all email for 1 month',
  stopCommunity: 'Stop all email from this community',
  communityStopped: 'You will not get notification emails from this community any more.',
  changeInSettings: 'You can change this in your notification settings.',
  noCommunity: 'You are not in this community any more, so it sends you no email.',

  // The undone state. The page does not know what the member chose before, so it never says that the emails are on
  undoneTitle: (groups: readonly NotificationEmailGroup[]): string =>
    isSummary(groups) ? 'The stop of the weekly summary is undone.' : `The stop of emails about ${emailGroupNames(groups)} is undone.`,
  undoneText:
    'If you stopped these emails another time too, or turned them off in your settings, they can still be off. Your notification settings show what is on.',
  // "Undo" more than 24 hours after the stop
  undoTooLate: '"Undo" worked for 24 hours. Open your notification settings to turn these emails on again.',

  // A link that is not valid
  invalidTitle: 'This link is not valid.',
  invalidText: 'Sign in and open your notification settings.',

  // A failed POST of the page
  failed: 'We could not save this. Try again.',
} as const;

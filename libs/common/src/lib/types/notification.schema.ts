import { accessEndInWords } from '../utils/access-end.fn';
import { z } from 'zod';
import { isolate } from '../utils/isolate.fn';
import type { DateInput } from '../utils/time-zone.fn';
import { formatEventRange, formatEventSoon, formatEventStart } from '../utils/time-zone.fn';
import { followReasonSchema } from './notification-follow.schema';
import { authorSchema } from './post.schema';
import { spaceTypeSchema } from './space.schema';

/**
 * The kinds of notifications (#1474, #1497, ADR 0042): level 0 ("Account"), level 1 ("Needs you") and level 2 ("Following").
 * WARNING: aligned with KnowiiNotificationKind.php
 */
export const notificationKindSchema = z.enum([
  'post_comment',
  'comment_reply',
  'mention',
  'thread_comment',
  'thread_reply',
  'space_post',
  'space_chat',
  'lesson_new',
  // A new event in an events space (#1513)
  'event_new',
  // A first-level comment on an event that the member hosts (#1516)
  'event_comment',
  // A first-level comment on a lesson or a page (#1440)
  'lesson_comment',
  // An event that the member answered Yes or Replay only changed (#1482, kind 26)
  'event_changed',
  // An event that the member answered Yes starts in 24 hours, in 1 hour (#1482, kinds 27 and 28)
  'event_reminder_24h',
  'event_reminder_1h',
  // The replay of an event that the member answered: Replay only (level 1), Yes (level 2) (#1482, kind 29)
  'event_replay',
  'event_replay_yes',
  // The team of a community removed content of the person, or the person from the community (#1480, level 0)
  'moderation_decision',
  // The result of a report that the person sent (#1480, level 0)
  'report_result',
  // A new report on a case that the person may decide on (#1480, level 1)
  'report_new',
  // The storage of a community that the person manages is nearly full or full (#1909, level 0)
  'storage',
  // The access of the person to a group ends in some days, or ended (#1452, level 1)
  'access_ends_soon',
  'access_ended',
  // A community that the person manages is nearly full or full: the members of its plan (#1910, level 1)
  'member_places',
  // The question of the owner about a new owner ended without an answer (#1910, level 1)
  'ownership_unanswered',
  // The person said yes, and is the owner of the community now (#1910, level 1)
  'ownership_received',
  // The film of a recorded session is ready to check, or there is none: for the people who run the event (#1940, level 1)
  'event_recording',
  // The replay that the person went out of is deleted (#1941, level 0)
  'replay_gone',
  // The people who run the event, or the site, took the person out of its replay (#1941, level 0)
  'replay_out',
  // A place in a cohort is kept for the person, a host came after their entry, and the person was taken out (#2064, level 1)
  'cohort_place',
  'cohort_host',
  'cohort_taken_out',
]);
export type NotificationKind = z.infer<typeof notificationKindSchema>;

/**
 * The code of "Why did I get this?". WARNING: aligned with KnowiiNotificationReason.php
 */
export const notificationReasonSchema = z.enum([
  'wrote_post',
  'wrote_comment',
  'mentioned',
  'follows_thread',
  'space_everything',
  'started_course',
  // The member hosts the event (#1516)
  'hosts_event',
  // The member wrote the lesson or the page, or manages the lessons in the place of its author (#1440)
  'wrote_lesson',
  'manages_lessons',
  // The answer of the member to the event (#1482): Yes or Replay only, Yes, Replay only
  'answered_event',
  'said_yes',
  'asked_replay',
  // The two reasons of a line about a decision on a report (#1480)
  'decision_about_you',
  'sent_report',
  // The person may decide on the reports of the community (#1480)
  'moderates_community',
  // The person is the owner or an admin of the community (#1909, #1910)
  'manages_community',
  // The person has an access with an end, or had it (#1452)
  'has_access',
  // The person runs the event: its host, who recorded it, or the owner and the admins without a host (#1940)
  'runs_event',
  // The person went out of the replay (#1941)
  'went_out',
  // A place in the cohort is kept for the person, they are in it, or they were (#2064)
  'has_place',
  'in_cohort',
  'was_in_cohort',
]);
export type NotificationReason = z.infer<typeof notificationReasonSchema>;

/**
 * What a line `event_changed` says (#1482). WARNING: aligned with KnowiiEventChange.php
 */
export const eventChangeSchema = z.enum(['moved', 'details', 'cancelled', 'restored']);
export type EventChange = z.infer<typeof eventChangeSchema>;

const namedSchema = z.object({ cuid: z.string(), slug: z.string(), name: z.string() });

/**
 * The group and the end of a line about the end of an access (#1452). WARNING: aligned with NotificationResource::accessOf
 */
export const endingAccessSchema = z.object({ group: z.object({ cuid: z.string(), name: z.string() }), ends_at: z.string().nullable() });
export type EndingAccess = z.infer<typeof endingAccessSchema>;

/**
 * What the client needs to open the exact item of a notification or of a line of the "Catch up" card.
 * WARNING: aligned with NotificationResource::targetOf
 */
export const notificationTargetSchema = z.object({
  post_slug: z.string().nullable(),
  // The thread to follow or to mute (a post). A chat thread is `thread_cuid`, or the message itself
  post_cuid: z.string().nullable(),
  comment_cuid: z.string().nullable(),
  chat_message_cuid: z.string().nullable(),
  thread_cuid: z.string().nullable(),
  resource_cuid: z.string().nullable(),
  resource_slug: z.string().nullable(),
  // A new lesson of a course
  page_slug: z.string().nullable(),
  // A new event (#1513), or the event of a comment (#1516, then with `comment_cuid`): the line opens the event page
  event_cuid: z.string().nullable(),
  event_slug: z.string().nullable(),
  // A line about a decision on a report (#1480): the report of the reader, or the decision about the reader
  report_cuid: z.string().nullable().optional(),
  decision_cuid: z.string().nullable().optional(),
  // A line about a new report (#1480): the case, for a person who may decide on it
  moderation_case_cuid: z.string().nullable().optional(),
  // A line about the storage of the community (#1909): the page "Storage" opens it
  storage_alert_cuid: z.string().nullable().optional(),
  // A line about the end of an access (#1452): the group, which "Your access" names
  access_group_cuid: z.string().nullable().optional(),
  // A line about the members of the community (#1910): its page "Plan" opens it. Only such a line has the key
  member_alert_cuid: z.string().optional(),
  // A line about a question to a new owner (#1910): the settings open it. Only such a line has the key
  ownership_offer_cuid: z.string().optional(),
  // A line about a cohort (#2064): its page opens it, or the page of its program without `cohort_slug`. Only such a line has the keys
  program_slug: z.string().optional(),
  cohort_slug: z.string().optional(),
});
export type NotificationTarget = z.infer<typeof notificationTargetSchema>;

/**
 * A notification of the current member. WARNING: aligned with NotificationResource.php. The row holds no text: the title
 * and the excerpt come from the live content.
 */
export const notificationSchema = z.object({
  cuid: z.string(),
  kind: notificationKindSchema,
  // 0 "Account" (in "Needs you"), 1 "Needs you", 2 "Following"
  level: z.number().int(),
  // The code of "Why did I get this?"
  reason: notificationReasonSchema,
  // For a thread that the member follows: why (wrote, replied, manual)
  follow_reason: followReasonSchema.nullable().optional(),
  community: namedSchema,
  // `type` says "lesson" or "page" in a line about a comment of one (#1440)
  space: namedSchema.extend({ type: spaceTypeSchema.optional() }).nullable(),
  // The last author, null when the account was deleted ("Deleted member")
  actor: authorSchema.nullable(),
  // Up to 3 authors of the bundle, newest first
  actors: z.array(authorSchema),
  // The authors of the bundle that are not named
  others_count: z.coerce.number().int(),
  // The live posts, comments, replies or lessons that a bundled row holds
  items_count: z.coerce.number().int(),
  // The whole line in the words of the server, for a line about a report or a decision on it (#1480), a full storage (#1909) or
  // a full community (#1910); null for the other kinds
  message: z.string().nullable().optional(),
  title: z.string().nullable(),
  excerpt: z.string(),
  // What the client needs to open the exact item
  target: notificationTargetSchema,
  // The start of the event of a line about an event (#1513, #1482); null for the other kinds
  event_starts_at: z.coerce.date().nullable(),
  // The end of the event of a line about an event (#1482): a move shows the new range; null for the other kinds
  event_ends_at: z.coerce.date().nullable().optional(),
  // What a line `event_changed` says (#1482); null for the other kinds
  event_change: eventChangeSchema.nullable().optional(),
  // The day of a line `event_recording` (#1941): its film is deleted then, or, without an answer to somebody who did not agree, the replay
  // goes offline; null for the other kinds
  goes_at: z.coerce.date().nullable().optional(),
  // The 1-hour reminder of an event with a meeting address says "Join" (#1482); false for the other kinds
  can_join: z.boolean().optional(),
  // Whether the reader is in the replay of a line that says that it is ready (#1941); null when our server does not know it, and for the
  // other kinds
  in_the_replay: z.boolean().nullable().optional(),
  // The group and the end of a line about the end of an access (#1452); null for the other kinds
  access: endingAccessSchema.nullable().optional(),
  seen_at: z.coerce.date().nullable(),
  read_at: z.coerce.date().nullable(),
  created_at: z.coerce.date(),
  updated_at: z.coerce.date(),
});
export type Notification = z.infer<typeof notificationSchema>;

/**
 * The payload of the event `notifications.changed` of the channel `user.{cuid}`: identifiers only.
 * WARNING: aligned with NotificationsChanged.php
 */
export interface NotificationsChangedPayload {
  // Null when more than one row changed
  notification_cuid: string | null;
  community_cuid: string;
}

/**
 * The accessible name of the bell: the badge is hidden from assistive technology, so the name holds the number
 */
export function notificationBellName(count: number): string {
  if (count <= 0) {
    return 'Notifications';
  }
  return count > 9 ? 'Notifications, 9 or more new' : `Notifications, ${count} new`;
}

/**
 * The names of the authors of a notification, as words: "Anna", "Anna and Ben", "Anna, Ben and Carl", "Anna, Ben, Carl and
 * 2 others". A deleted author shows as "Deleted member".
 */
export function notificationActorNames(notification: Pick<Notification, 'actor' | 'actors' | 'others_count'>): string {
  const authors = notification.actors.length > 0 ? notification.actors : notification.actor ? [notification.actor] : [];
  const names = authors.map((author) => isolate(author.name));
  if (names.length === 0) {
    return 'Deleted member';
  }
  const others = notification.others_count;
  if (others > 0) {
    return `${names.join(', ')} and ${others === 1 ? '1 other' : `${others} others`}`;
  }
  if (names.length === 1) {
    return names[0] ?? 'Deleted member';
  }
  return `${names.slice(0, -1).join(', ')} and ${names[names.length - 1] ?? ''}`;
}

/**
 * The kinds of level 2, "Following": never counted by the bell, never announced (design 2.1, 9.3)
 */
export const FOLLOWING_KINDS: readonly NotificationKind[] = [
  'thread_comment',
  'thread_reply',
  'space_post',
  'space_chat',
  'lesson_new',
  'event_new',
  // The replay of an event that the member answered Yes (#1482)
  'event_replay_yes',
];

/**
 * The lines about an event that the member answered (#1482): they name nobody (no author), and the line shows a calendar
 * mark in place of a picture
 */
export const EVENT_ANSWER_KINDS: readonly NotificationKind[] = [
  'event_changed',
  'event_reminder_24h',
  'event_reminder_1h',
  'event_replay',
  'event_replay_yes',
];

/**
 * The lines about the own voice and picture of the reader in a replay (#1941): no mute and no setting turns them off
 */
export const OWN_REPLAY_KINDS: readonly NotificationKind[] = ['replay_gone', 'replay_out'];

/**
 * The lines about a report or a decision on it (#1480): the server gives their words, they name nobody, and no mute and no
 * setting turns them off
 */
export const MODERATION_KINDS: readonly NotificationKind[] = ['moderation_decision', 'report_result', 'report_new'];

/**
 * The lines about the end of an access (#1452): they name nobody, and the line shows a key in place of a picture
 */
export const ACCESS_KINDS: readonly NotificationKind[] = ['access_ends_soon', 'access_ended'];

/**
 * The lines about a cohort (#2064): the server gives their words
 */
export const COHORT_KINDS: readonly NotificationKind[] = ['cohort_place', 'cohort_host', 'cohort_taken_out'];

/**
 * The word of the marker of an unread line, shown before its sentence: no sentence starts with it (#1799)
 */
export const NOTIFICATION_NEW_MARKER = 'New';

/**
 * A page of a course is a lesson (#1440)
 */
const lessonWord = (notification: Pick<Notification, 'space'>): string => (notification.space?.type === 'course' ? 'lesson' : 'page');

/**
 * One sentence from the kind, the authors and the live counts (#1484, #1497, design 2.5):
 *
 * 1. "Anna replied to your post", "Marc mentioned you in Open discussion", "Anna commented on your event" (#1516)
 * 2. "3 new replies in <title>", "Ben posted in <space>: <title>", "4 new posts in <space>", "Messages in <space>",
 *    "Lesson <title> of <course> is out"
 * 3. "Tue 18 Nov, 17:00 Central European Standard Time: <title>" for a new event (#1513), in the zone of the account (else
 *    of the browser)
 * 4. For an event that the member answered (#1482): "Moved: <title>. New time: <start>", "Place or meeting address changed:
 *    <title>", "Cancelled: <title>", "Back on: <title>, <start>"; "Tomorrow, 17:00 Central European Standard Time: <title>"
 *    for a reminder (the day in words when it is today or tomorrow); "The replay of <title> is ready". No name, no count.
 * 5. For a report or a decision on it (#1480), and for the film of an event (#1940): the words of the server, as they come
 * 6. For the end of an access (#1452): "Your access to <group> ends on 28 January", "Your access to <group> ended on 28 January"
 *
 * No sentence starts with the word of the marker of an unread line (`NOTIFICATION_NEW_MARKER`, #1799). A name and a title
 * keep the direction of their own letters (isolate()).
 */
export function notificationSentence(notification: Notification, zone?: string | null): string {
  const who = notificationActorNames(notification);
  const space = isolate(notification.space?.name ?? notification.community.name);
  const count = Math.max(1, notification.items_count);
  const title = notification.title === null ? null : isolate(notification.title);
  switch (notification.kind) {
    case 'post_comment':
      return `${who} replied to your post`;
    case 'event_comment':
      // [W] #1516
      return `${who} commented on your event`;
    case 'lesson_comment':
      // [W] #1440
      return `${who} commented on ${notification.reason === 'wrote_lesson' ? 'your' : 'a'} ${lessonWord(notification)}`;
    case 'comment_reply':
      return `${who} replied to your comment`;
    case 'mention':
      return `${who} mentioned you in ${space}`;
    case 'thread_comment':
      return count > 1 ? `${count} new replies in ${title ?? 'a post you follow'}` : `${who} replied in ${title ?? 'a post you follow'}`;
    case 'thread_reply':
      return count > 1 ? `${count} new replies in a thread of ${space}` : `${who} replied in a thread of ${space}`;
    case 'space_post':
      if (count > 1) {
        return `${count} new posts in ${space}`;
      }
      return title ? `${who} posted in ${space}: ${title}` : `${who} posted in ${space}`;
    case 'space_chat':
      return `Messages in ${space}`;
    case 'lesson_new':
      if (count > 1) {
        return `${count} new lessons in ${space}`;
      }
      return title ? `Lesson ${title} of ${space} is out` : `A new lesson of ${space} is out`;
    case 'event_new':
      if (notification.event_starts_at && title) {
        return `${formatEventStart(notification.event_starts_at, zone)}: ${title}`;
      }
      return `An event in ${space}`;
    case 'event_changed':
    case 'event_reminder_24h':
    case 'event_reminder_1h':
    case 'event_replay':
    case 'event_replay_yes':
      return eventAnswerSentence({ ...notification, kind: notification.kind }, zone) ?? '';
    case 'moderation_decision':
    case 'report_result':
      return notification.message ?? 'A decision about a report';
    case 'report_new':
      return notification.message ?? 'A new report';
    case 'storage':
      return notification.message ?? 'The storage of a community is nearly full';
    case 'member_places':
      return notification.message ?? 'A community is nearly full';
    case 'ownership_unanswered':
      return notification.message ?? 'Your question about a new owner ended without an answer';
    case 'ownership_received':
      return notification.message ?? 'You are the owner of a community now';
    case 'event_recording':
      // [W] "The replay of <event> will be deleted on 7 January, 10:12" (#1941)
      return `${notification.message ?? 'The film of an event'}${notification.goes_at ? ` on ${accessEndInWords(notification.goes_at, zone)}` : ''}`;
    case 'replay_gone':
      return notification.message ?? 'A replay that you were in is deleted';
    case 'replay_out':
      return notification.message ?? 'You were taken out of a replay';
    case 'cohort_place':
      return notification.message ?? 'A place in a cohort is kept for you';
    case 'cohort_host':
      return notification.message ?? 'Your cohort has a new host';
    case 'cohort_taken_out':
      return notification.message ?? 'You are not in a cohort any more';
    case 'access_ends_soon':
    case 'access_ended':
      return accessEndSentence(notification, zone);
  }
}

/**
 * The sentence of a line about the end of an access (#1452), in the zone of the reader: a line of the list, or of the
 * "Catch up" card [W]
 */
export function accessEndSentence(
  line: { kind: NotificationKind; access?: EndingAccess | null | undefined },
  zone?: string | null,
): string {
  const verb = line.kind === 'access_ended' ? 'ended' : 'ends';
  if (!line.access?.ends_at) {
    return verb === 'ended' ? 'Your access to a group ended' : 'Your access to a group ends soon';
  }
  return `Your access to ${isolate(line.access.group.name)} ${verb} on ${accessEndInWords(line.access.ends_at, zone)}`;
}

/**
 * What the sentence of a line about an event that the member answered needs (#1482): a notification, or a line of the
 * "Catch up" card
 */
export interface EventAnswerLine {
  kind: NotificationKind;
  title: string | null;
  event_change?: EventChange | null | undefined;
  event_starts_at?: DateInput | null | undefined;
  event_ends_at?: DateInput | null | undefined;
  can_join?: boolean | undefined;
  in_the_replay?: boolean | null | undefined;
}

/**
 * The sentence of a line about an event that the member answered (#1482), in the zone of the reader, or null for another
 * kind [W]:
 *
 * - a change: "Moved: <title>. New time: <start> to <end>", "Place or meeting address changed: <title>", "Cancelled: <title>",
 *   "Back on: <title>, <start> to <end>" (the range, so that a new end alone never shows the old start as the new time);
 * - a reminder: "Tomorrow, 17:00 Central European Standard Time: <title>" (an absolute time: "In 1 hour" goes stale in a
 *   list), and ". Join" after the 1-hour reminder of an event with a meeting address that the member sees;
 * - the replay: "The replay of <title> is ready", and ". You are in it" or ". You are not in it" when our server knows it (#1941).
 */
export function eventAnswerSentence(line: EventAnswerLine, zone?: string | null): string | null {
  const title = line.title === null ? null : isolate(line.title);
  const when = () => {
    if (!line.event_starts_at) {
      return null;
    }
    return line.event_ends_at
      ? formatEventRange(line.event_starts_at, line.event_ends_at, zone)
      : formatEventStart(line.event_starts_at, zone);
  };
  switch (line.kind) {
    case 'event_changed': {
      if (!title) {
        return 'An event that you answered changed';
      }
      const time = when();
      switch (line.event_change) {
        case 'moved':
          return time ? `Moved: ${title}. New time: ${time}` : `Moved: ${title}`;
        case 'details':
          return `Place or meeting address changed: ${title}`;
        case 'cancelled':
          return `Cancelled: ${title}`;
        case 'restored':
          return time ? `Back on: ${title}, ${time}` : `Back on: ${title}`;
        default:
          return `Changed: ${title}`;
      }
    }
    case 'event_reminder_24h':
    case 'event_reminder_1h': {
      if (!line.event_starts_at || !title) {
        return 'An event that you answered starts soon';
      }
      const join = line.kind === 'event_reminder_1h' && line.can_join === true ? '. Join' : '';
      return `${formatEventSoon(line.event_starts_at, zone)}: ${title}${join}`;
    }
    case 'event_replay':
    case 'event_replay_yes':
      if (!title) {
        return 'The replay of an event that you answered is ready';
      }
      return `The replay of ${title} is ready${line.in_the_replay == null ? '' : `. You are ${line.in_the_replay ? '' : 'not '}in it`}`;
    default:
      return null;
  }
}

/**
 * Whether the sentence of the line already holds the title: the line shows no second title under it
 */
export function notificationSentenceHasTitle(notification: Notification): boolean {
  if (notification.title === null) {
    return false;
  }
  const single = notification.items_count <= 1;
  return (
    notification.kind === 'thread_comment' ||
    (notification.kind === 'event_new' && notification.event_starts_at !== null) ||
    EVENT_ANSWER_KINDS.includes(notification.kind) ||
    ((notification.kind === 'space_post' || notification.kind === 'lesson_new') && single)
  );
}

/**
 * Whether the line shows the title and the excerpt of an item under its sentence (#1509). A line that bundles several new
 * posts or lessons of a space ("3 new posts in <space>") shows none: they belong to one item only. The one about a film (#1940) names
 * its event, and the text of the event says nothing about it.
 */
export function notificationShowsItem(notification: Pick<Notification, 'kind' | 'items_count'>): boolean {
  if (notification.kind === 'event_recording' || OWN_REPLAY_KINDS.includes(notification.kind)) {
    return false;
  }
  return !((notification.kind === 'space_post' || notification.kind === 'lesson_new') && notification.items_count > 1);
}

/**
 * The sentence of "Why did I get this?", from the code of the reason (design 8.1)
 */
export function notificationReasonSentence(notification: Pick<Notification, 'reason' | 'follow_reason' | 'space' | 'community'>): string {
  const space = notification.space ? isolate(notification.space.name) : undefined;
  switch (notification.reason) {
    case 'wrote_post':
      return 'You wrote this post, and someone replied to it.';
    case 'wrote_comment':
      return 'You wrote this comment, and someone replied to it.';
    case 'mentioned':
      return 'Someone mentioned you.';
    case 'follows_thread':
      if (notification.follow_reason === 'wrote') {
        return 'You follow this thread because you wrote it.';
      }
      return notification.follow_reason === 'replied'
        ? 'You follow this thread because you replied in it.'
        : 'You follow this thread because you chose to follow it.';
    case 'space_everything':
      return `Your level for ${space ?? 'this space'} is Everything, so you get every new item.`;
    case 'started_course':
      return `You started ${space ?? 'this course'}, so you are told about its new lessons.`;
    case 'hosts_event':
      // [W] #1516
      return 'You host this event, and someone commented on it.';
    // [W] #1440
    case 'wrote_lesson':
      return `You wrote this ${lessonWord(notification)}, and someone commented on it.`;
    case 'manages_lessons':
      return `You manage the ${lessonWord(notification)}s of ${space ?? 'this space'}, and someone commented on one of them.`;
    // [W] #1482
    case 'answered_event':
      return 'You said Yes or Replay only to this event.';
    case 'said_yes':
      return 'You said Yes to this event.';
    case 'asked_replay':
      return 'You said Replay only to this event, so you are told when its replay is ready.';
    // [W] #1480
    case 'decision_about_you':
      return `The team of ${isolate(notification.community.name)} decided about your content or your membership.`;
    case 'sent_report':
      return 'You sent a report.';
    case 'moderates_community':
      return `You moderate ${isolate(notification.community.name)}.`;
    // [W] #1909
    case 'manages_community':
      return `You are the owner or an admin of ${isolate(notification.community.name)}.`;
    // [W] #1452
    case 'has_access':
      return `The team of ${isolate(notification.community.name)} gave you an access with an end.`;
    // [W] #1940
    case 'runs_event':
      return 'You are one of the people who run this event, so you are told about its film.';
    case 'went_out':
      return 'You were in this replay.';
    // [W] #2064
    case 'has_place':
      return 'A host keeps a place for you in this cohort.';
    case 'in_cohort':
      return 'You are in this cohort, so you are told who sees what you do. This message cannot be turned off.';
    case 'was_in_cohort':
      return 'You were in this cohort, and a host took you out of it.';
  }
}

/**
 * The name of the link to the setting behind a notification: never a bare "settings"
 */
export function notificationSettingsLinkName(notification: Pick<Notification, 'space' | 'community'>): string {
  return `Notification settings for ${isolate(notification.space?.name ?? notification.community.name)}`;
}

/**
 * The kinds of lines of the "Catch up" card (#1476, ADR 0048). WARNING: aligned with BuildsCatchUp.php
 */
export const catchUpLineKindSchema = z.enum(['needs_you', 'announcement', 'thread']);
export type CatchUpLineKind = z.infer<typeof catchUpLineKindSchema>;

/**
 * One line of the "Catch up" card: no count, no stored text. WARNING: aligned with BuildsCatchUp.php
 */
export const catchUpLineSchema = z.object({
  kind: catchUpLineKindSchema,
  // The whole line in the words of the server, as `message` of a notification; null for the other lines
  message: z.string().nullable().optional(),
  title: z.string().nullable(),
  excerpt: z.string(),
  space: namedSchema.nullable(),
  author: authorSchema.nullable(),
  date: z.coerce.date(),
  target: notificationTargetSchema,
  // A line about an event that the member answered (#1482) or about the end of an access (#1452): what happened. Also for a new
  // owner (#1910) and a replay that is gone (#1941): where the line leads to. Null for the other lines
  notification_kind: notificationKindSchema.nullable().optional(),
  event_change: eventChangeSchema.nullable().optional(),
  event_starts_at: z.coerce.date().nullable().optional(),
  event_ends_at: z.coerce.date().nullable().optional(),
  // As `in_the_replay` of a notification (#1941)
  in_the_replay: z.boolean().nullable().optional(),
  // A line about the end of an access (#1452). Null for the other lines
  access: endingAccessSchema.nullable().optional(),
});
export type CatchUpLine = z.infer<typeof catchUpLineSchema>;

/**
 * The answer of the catch-up route: at most 5 lines, and whether more exists
 */
export const catchUpSchema = z.object({ lines: z.array(catchUpLineSchema), has_more: z.boolean() });
export type CatchUp = z.infer<typeof catchUpSchema>;

/**
 * The shared Inertia prop `catchUp`: the date of the last visit when it was 7 days old or more, else null
 */
export const catchUpPropSchema = z.object({ since: z.string() }).nullable();
export type CatchUpProp = z.infer<typeof catchUpPropSchema>;

/**
 * In the place of an excerpt that is empty, where a line shows nothing else of the text ("Catch up", the reports of the team)
 */
export const NO_TEXT_TO_PREVIEW = 'No text to preview';

/**
 * The first line of a line of the card: the title, else the excerpt, else the words for a text that shows nothing,
 * so that the link always has a text. A line about an event that the member answered gives
 * the sentence of what happened, in the zone of the reader (#1482), and a line about a decision on a report its words (#1480)
 */
export function catchUpLineHeadline(
  line: Pick<CatchUpLine, 'title' | 'excerpt'> &
    Partial<
      Pick<CatchUpLine, 'message' | 'notification_kind' | 'event_change' | 'event_starts_at' | 'event_ends_at' | 'in_the_replay' | 'access'>
    >,
  zone?: string | null,
): string {
  // A line about an event that the member answered says what happened (#1482): "Cancelled: <title>"
  const kind = line.notification_kind;
  if (kind && EVENT_ANSWER_KINDS.includes(kind)) {
    const sentence = eventAnswerSentence({ ...line, kind }, zone);
    if (sentence) {
      return sentence;
    }
  }
  if (kind && ACCESS_KINDS.includes(kind)) {
    return accessEndSentence({ kind, access: line.access }, zone);
  }
  return line.message || line.title || line.excerpt || NO_TEXT_TO_PREVIEW;
}

/**
 * The text under the headline: the excerpt, when the headline is the title and there is an excerpt. Else null (the card then
 * shows the space and the date).
 */
export function catchUpLineDetail(line: Pick<CatchUpLine, 'title' | 'excerpt'>): string | null {
  return line.title !== null && line.title !== '' && line.excerpt !== '' ? line.excerpt : null;
}

/**
 * The number of the tab title: the bell number plus the number of "Messages" (design 5.4). "9+" above 9, nothing at zero.
 */
export function tabTitleBadge(count: number, messages: number): string | null {
  const total = Math.max(0, count) + Math.max(0, messages);
  if (total <= 0) {
    return null;
  }
  return total > 9 ? '9+' : String(total);
}

/**
 * The title of the browser tab: "(3) Title". No number at zero.
 */
export function tabTitle(title: string, count: number, messages: number): string {
  const badge = tabTitleBadge(count, messages);
  return badge === null ? title : `(${badge}) ${title}`;
}

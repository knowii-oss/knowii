import type { NotificationEmailPause, NotificationEmailRhythm, NotificationEmailSettings } from '@knowii/common';
import { formatEventRange, isolate, timeZonePlace } from '@knowii/common';

/**
 * The words of the settings of the notification email (#1393, ADR 0084, design 5.9 and 9.6), in one place: the section
 * "Email" of the notification settings, and the actions of the stop page of an email. The specs read these values.
 */
export const EMAIL_SETTINGS_WORDS = {
  title: 'Email',
  description: 'When Knowii sends you an email about what needs you, and when it stays quiet. These choices count for every community.',
  loading: 'Loading your email settings.',
  loadFailed: 'We could not load your email settings. Reload the page to try again.',
  saved: 'Saved',
  notSaved: 'Not saved. Retry.',

  // Why nothing goes
  suppressed:
    'No notification email goes to your address now. The box at the top of this page says why, and what you can do. Until then, you cannot change these choices.',
  notVerified: 'Your email address is not verified, so no notification email goes to it. Verify your address first, then come back here.',

  rhythmLegend: 'Email me when I am away',
  rhythms: {
    soon: {
      name: 'Soon, then together',
      description: 'The first email of the day comes after 10 minutes. What comes later waits for one email at 17:00 or 08:00.',
    },
    twice_a_day: { name: 'Twice a day', description: 'At 08:00 and 17:00, when something waits for you.' },
    never: { name: 'Never', description: 'No email about replies, mentions and direct messages. You find them in Knowii.' },
  } satisfies Record<NotificationEmailRhythm, { name: string; description: string }>,

  groupsLegend: 'What the emails are about',
  groups: {
    replies_and_mentions: {
      name: 'Replies and mentions',
      description: 'A member answers you or names you, and you did not see it in Knowii.',
    },
    direct_messages: { name: 'Direct messages', description: 'A member writes to you, and you did not read it in Knowii.' },
    // Only for a person who manages a community, on an instance with plans (#1910)
    member_places: { name: 'Places for members', description: 'A community that you manage has few places left for new members, or none.' },
    // Only for a person who is in a cohort, or has a kept place (#2064) [W]
    cohorts: {
      name: 'Cohorts',
      description: 'A place is kept for you, or your cohort has a new host. You always find these messages in Knowii.',
    },
  } satisfies Record<keyof NotificationEmailSettings['groups'], { name: string; description: string }>,
  // It has no switch: the pause, the quiet hours and the stop of a community apply to it (ADR 0081, point 39)
  reports: 'If you decide on reports in a community, you also get an email about new reports.',
  // The same, for the reminder before the end of an access (#1452)
  access: 'If your access to a group has an end, you also get an email some days before it.',

  quietLegend: 'Quiet hours',
  quietFrom: 'Quiet hours start',
  quietUntil: 'Quiet hours end',
  quietNoTime: 'Not saved. Choose a time.',
  // "No email from 22:00 to 08:00, Paris time."
  quietHours: ({ from, until }: NotificationEmailSettings['quiet_hours'], zone: string): string =>
    from === until ? 'No quiet hours: an email can come at any time.' : `No email from ${from} to ${until}, ${timeZonePlace(zone)}.`,

  pauseTitle: 'Pause all email',
  pauseText: 'No notification email until the end of the pause. It ends by itself.',
  pauses: { two_weeks: 'Pause for 2 weeks', one_month: 'Pause for 1 month' } satisfies Record<NotificationEmailPause, string>,
  pausedUntil: (until: string, zone: string): string => `All notification email is paused until ${pauseEnd(until, zone)}.`,
  endPause: 'End the pause',
  pauseEnded: 'The pause is over',

  communitiesTitle: 'Communities without email',
  communitiesNone: 'You did not stop the email of a community.',
  communitiesText: 'You stopped all notification email from these communities.',
  turnOn: 'Turn on again',
  turnedOn: (name: string): string => `The email from ${isolate(name)} is on again`,

  accountTitle: 'Emails about your account',
  accountText:
    'You cannot turn off sign-in links, password resets, the emails about your account, the emails about a decision on your content or your membership, and the emails about the result of your reports. They keep your account safe and tell you your rights.',
} as const;

/**
 * "Friday 8 January 2027, 11:00 Central European Standard Time"
 */
function pauseEnd(until: string, zone: string): string {
  return formatEventRange(until, null, zone, { year: 'always' });
}

import type { Notification } from './notification.schema';
import {
  catchUpLineDetail,
  catchUpLineHeadline,
  catchUpSchema,
  eventChangeSchema,
  FOLLOWING_KINDS,
  MODERATION_KINDS,
  NOTIFICATION_NEW_MARKER,
  notificationKindSchema,
  notificationActorNames,
  notificationBellName,
  notificationReasonSentence,
  notificationSchema,
  notificationSentence,
  notificationSentenceHasTitle,
  notificationShowsItem,
  notificationSettingsLinkName,
  tabTitle,
  tabTitleBadge,
} from './notification.schema';
import {
  SPACE_NOTIFICATION_LEVEL_LABELS,
  spaceNotificationLevelDescription,
  spaceNotificationLevelsFor,
} from './notification-follow.schema';
import { isolate } from '../utils/isolate.fn';
import { formatEventRange, formatEventSoon, formatEventStart } from '../utils/time-zone.fn';

const person = (name: string) => ({ cuid: name.toLowerCase(), name, username: name.toLowerCase(), avatar_url: null });

const resource = {
  cuid: 'n1',
  kind: 'post_comment',
  level: 1,
  reason: 'wrote_post',
  community: { cuid: 'c1', slug: 'knowii', name: 'Knowii' },
  space: { cuid: 's1', slug: 'open', name: 'Open discussion' },
  actor: person('Anna'),
  actors: [person('Anna')],
  others_count: 0,
  items_count: 1,
  title: 'Notes workflow',
  excerpt: 'I use one inbox note per day',
  target: {
    post_slug: 'notes-workflow',
    post_cuid: 'p1',
    comment_cuid: 'k1',
    chat_message_cuid: null,
    thread_cuid: null,
    resource_cuid: null,
    resource_slug: null,
    page_slug: null,
    event_cuid: null,
    event_slug: null,
  },
  event_starts_at: null,
  seen_at: null,
  read_at: null,
  created_at: '2026-11-15T10:00:00.000000Z',
  updated_at: '2026-11-15T10:05:00.000000Z',
};

const notification = (changes: Partial<Notification> = {}): Notification => ({ ...notificationSchema.parse(resource), ...changes });

describe('notificationSchema (#1484)', () => {
  it('parses the resource of the server, with its dates', () => {
    const parsed = notificationSchema.parse(resource);

    expect(parsed.kind).toBe('post_comment');
    expect(parsed.seen_at).toBeNull();
    expect(parsed.created_at).toBeInstanceOf(Date);
    expect(parsed.target.post_slug).toBe('notes-workflow');
  });

  it('accepts a deleted author, a row without a space and a bundle count sent as text', () => {
    const parsed = notificationSchema.parse({
      ...resource,
      actor: null,
      actors: [],
      space: null,
      others_count: '4',
      seen_at: '2026-11-15T10:06:00Z',
    });

    expect(parsed.actor).toBeNull();
    expect(parsed.others_count).toBe(4);
    expect(parsed.seen_at).toBeInstanceOf(Date);
  });

  it('refuses an unknown kind and a missing target', () => {
    expect(notificationSchema.safeParse({ ...resource, kind: 'reaction' }).success).toBe(false);
    expect(notificationSchema.safeParse({ ...resource, target: undefined }).success).toBe(false);
  });
});

describe('the bell (#1484)', () => {
  it('names the bell with the number', () => {
    expect(notificationBellName(0)).toBe('Notifications');
    expect(notificationBellName(3)).toBe('Notifications, 3 new');
    expect(notificationBellName(12)).toBe('Notifications, 9 or more new');
  });
});

describe('notificationSentence (#1484)', () => {
  it('names 1, 2, 3 and 5 authors', () => {
    expect(notificationSentence(notification())).toBe('Anna replied to your post');
    expect(notificationSentence(notification({ kind: 'comment_reply', actors: [person('Anna'), person('Ben')] }))).toBe(
      'Anna and Ben replied to your comment',
    );
    expect(notificationActorNames(notification({ actors: [person('Anna'), person('Ben'), person('Carl')] }))).toBe('Anna, Ben and Carl');
    expect(notificationSentence(notification({ actors: [person('Anna'), person('Ben'), person('Carl')], others_count: 2 }))).toBe(
      'Anna, Ben, Carl and 2 others replied to your post',
    );
    expect(notificationActorNames(notification({ actors: [person('Anna'), person('Ben'), person('Carl')], others_count: 1 }))).toBe(
      'Anna, Ben, Carl and 1 other',
    );
  });

  it('writes the line of a comment on my event, with its reason, as a level 1 kind (#1516)', () => {
    const parsed = notificationSchema.parse({
      ...resource,
      kind: 'event_comment',
      reason: 'hosts_event',
      title: 'Weekly review office hour',
      target: { ...resource.target, post_slug: null, post_cuid: null, event_cuid: 'e1', event_slug: 'weekly-review' },
    });

    expect(notificationSentence(parsed)).toBe('Anna commented on your event');
    expect(notificationSentence({ ...parsed, actors: [person('Anna'), person('Ben')], items_count: 2 })).toBe(
      'Anna and Ben commented on your event',
    );
    expect(
      notificationReasonSentence({
        reason: 'hosts_event',
        follow_reason: null,
        community: { cuid: 'c1', slug: 'knowii', name: 'Knowii' },
        space: parsed.space,
      }),
    ).toBe('You host this event, and someone commented on it.');
    expect(notificationSentenceHasTitle(parsed)).toBe(false);
    expect(FOLLOWING_KINDS).not.toContain('event_comment');
  });

  it('writes the line of a comment on a lesson or a page, with its reason, as a level 1 kind (#1440)', () => {
    const line = (reason: string, type?: string) =>
      notificationSchema.parse({
        ...resource,
        kind: 'lesson_comment',
        reason,
        space: { cuid: 's1', slug: 'writing', name: 'Writing', type },
      });

    expect(notificationSentence(line('wrote_lesson', 'course'))).toBe('Anna commented on your lesson');
    expect(notificationSentence(line('wrote_lesson', 'pages'))).toBe('Anna commented on your page');
    expect(notificationSentence(line('manages_lessons', 'course'))).toBe('Anna commented on a lesson');
    expect(notificationReasonSentence(line('wrote_lesson', 'course'))).toBe('You wrote this lesson, and someone commented on it.');
    expect(notificationReasonSentence(line('manages_lessons', 'course'))).toBe(
      `You manage the lessons of ${isolate('Writing')}, and someone commented on one of them.`,
    );
    expect(notificationReasonSentence(line('manages_lessons', 'pages'))).toBe(
      `You manage the pages of ${isolate('Writing')}, and someone commented on one of them.`,
    );
    expect(FOLLOWING_KINDS).not.toContain('lesson_comment');
  });

  it('never starts a sentence with the word of the "New" marker, for every kind and every state of a line (#1799)', () => {
    const marker = NOTIFICATION_NEW_MARKER.toLowerCase();
    const variants: Partial<Notification>[] = [
      {},
      { items_count: 1, title: null },
      { items_count: 5 },
      { items_count: 5, title: null },
      { actor: null, actors: [] },
      { space: null },
      { event_starts_at: new Date('2026-11-18T16:00:00Z') },
      { event_starts_at: new Date('2026-11-18T16:00:00Z'), title: null },
      { event_starts_at: null, title: null },
      { can_join: true, event_starts_at: new Date('2026-11-18T16:00:00Z') },
      ...eventChangeSchema.options.map((change) => ({ event_change: change, event_starts_at: new Date('2026-11-18T16:00:00Z') })),
      { event_change: null },
    ];
    let checked = 0;
    for (const kind of notificationKindSchema.options) {
      for (const variant of variants) {
        const sentence = notificationSentence(notification({ kind, ...variant }), 'Europe/Brussels');
        expect(sentence, `${kind} ${JSON.stringify(variant)}`).not.toBe('');
        expect(sentence.split(/\s+/)[0]?.toLowerCase(), `${kind}: ${sentence}`).not.toBe(marker);
        checked += 1;
      }
    }
    expect(checked).toBe(notificationKindSchema.options.length * variants.length);
  });

  it('gives each name and each title its own direction, for every kind that the client writes', () => {
    const [space, title, author] = ['الحديقة', 'סיור בגן', 'דוד בן'];
    const isolated = [space, title, author].map((text) => `\u2068${text}\u2069`);
    const at = new Date('2026-11-18T16:00:00Z');
    const line = { title, space: { cuid: 's1', slug: 'garden', name: space }, actor: person(author), actors: [person(author)] };
    let checked = 0;
    for (const kind of notificationKindSchema.options.filter((option) => !MODERATION_KINDS.includes(option))) {
      for (const variant of [
        {},
        { items_count: 5 },
        { others_count: 2 },
        { title: null },
        ...eventChangeSchema.options.map((event_change) => ({ event_change })),
      ]) {
        const sentence = notificationSentence(notification({ kind, ...line, event_starts_at: at, ...variant }), 'Europe/Brussels');
        const rest = isolated.reduce((text, name) => text.replaceAll(name, ''), sentence);
        expect(rest, `${kind}: ${sentence}`).not.toMatch(/[\p{Script=Hebrew}\p{Script=Arabic}\u2068\u2069]/u);
        checked += rest === sentence ? 0 : 1;
      }
    }
    expect(checked).toBeGreaterThan(50);
    expect(notificationReasonSentence(notification({ reason: 'space_everything', space: line.space }))).toContain(isolated[0]);
    expect(notificationSettingsLinkName(notification({ space: line.space }))).toBe(`Notification settings for ${isolated[0]}`);
  });

  it('shows the words of the server for a report or a decision on it, whatever else the line holds (#1480)', () => {
    for (const kind of MODERATION_KINDS) {
      const line = notification({
        kind,
        level: 0,
        message: 'Your post in Knowii was removed',
        title: null,
        actor: null,
        actors: [],
        space: null,
      });
      expect(notificationSentence(line)).toBe('Your post in Knowii was removed');
    }
    expect(MODERATION_KINDS).toEqual(['moderation_decision', 'report_result', 'report_new']);
  });

  it('has words for a new report, its reason and its case, also when the server gives no words (#1480)', () => {
    const line = notificationSchema.parse({
      ...resource,
      kind: 'report_new',
      level: 1,
      reason: 'moderates_community',
      message: 'Report: Spam, Harassment or hate in Open discussion',
      actor: null,
      actors: [],
      title: null,
      excerpt: '',
      space: null,
      target: { ...resource.target, moderation_case_cuid: 'm1' },
    });

    expect(notificationSentence(line)).toBe('Report: Spam, Harassment or hate in Open discussion');
    expect(notificationSentence({ ...line, message: null })).toBe('A new report');
    expect(notificationReasonSentence(line)).toBe('You moderate Knowii.');
    // The name keeps the direction of its own letters
    expect(notificationReasonSentence({ ...line, community: { ...line.community, name: 'الحديقة' } })).toBe(
      'You moderate \u2068الحديقة\u2069.',
    );
    expect(line.target.moderation_case_cuid).toBe('m1');
  });

  it('has words for a full storage, its reason and its message, also when the server gives no words (#1909)', () => {
    const line = notificationSchema.parse({
      ...resource,
      kind: 'storage',
      level: 0,
      reason: 'manages_community',
      message: 'Knowii uses 8.1 of 10 GB of its storage',
      actor: null,
      actors: [],
      title: null,
      excerpt: '',
      space: null,
      target: { ...resource.target, storage_alert_cuid: 's1' },
    });

    expect(notificationSentence(line)).toBe('Knowii uses 8.1 of 10 GB of its storage');
    expect(notificationSentence({ ...line, message: null })).toBe('The storage of a community is nearly full');
    expect(notificationReasonSentence(line)).toBe('You are the owner or an admin of Knowii.');
    expect(line.target.storage_alert_cuid).toBe('s1');
  });

  it('says the words of the server about a film, and nothing of the text of its event (#1940)', () => {
    const message = 'There is no film of \u2068Harbour walk\u2069';
    const line = notificationSchema.parse({
      ...resource,
      kind: 'event_recording',
      level: 1,
      reason: 'runs_event',
      message,
      actor: null,
      actors: [],
      title: 'Harbour walk',
      excerpt: 'We walk along the harbour.',
    });

    expect(notificationSentence(line)).toBe(message);
    expect(notificationSentence({ ...line, message: null })).toBe('The film of an event');
    expect(notificationSentence({ ...line, kind: 'replay_gone', message: null })).toBe('A replay that you were in is deleted');
    expect(notificationSentence({ ...line, kind: 'replay_out', message: null })).toBe('You were taken out of a replay');
    // The last day (#1941), in the zone of the reader
    expect(
      notificationSentence(
        { ...line, message: 'The replay of X will be deleted', goes_at: new Date('2030-01-07T23:30:00Z') },
        'Europe/Brussels',
      ),
    ).toBe('The replay of X will be deleted on 8 January 2030, 00:30');
    expect(notificationShowsItem(line)).toBe(false);
    expect(notificationReasonSentence(line)).toBe('You are one of the people who run this event, so you are told about its film.');
  });

  it('has words for a full community, and only such a line has its message (#1910)', () => {
    const line = notificationSchema.parse({
      ...resource,
      kind: 'member_places',
      level: 1,
      reason: 'manages_community',
      message: 'Knowii has 400 of 500 members. Nothing changes until the last place is taken.',
      actor: null,
      actors: [],
      title: null,
      excerpt: '',
      space: null,
      target: { ...resource.target, member_alert_cuid: 'p1' },
    });

    expect(notificationSentence(line)).toBe('Knowii has 400 of 500 members. Nothing changes until the last place is taken.');
    expect(notificationSentence({ ...line, message: null })).toBe('A community is nearly full');
    expect(notificationReasonSentence(line)).toBe('You are the owner or an admin of Knowii.');
    expect(line.target.member_alert_cuid).toBe('p1');
    expect(notificationSchema.parse(resource).target).not.toHaveProperty('member_alert_cuid');
  });

  it.each([
    ['cohort_place', 'has_place', 'A place in a cohort is kept for you', 'A host keeps a place for you in this cohort.'],
    ['cohort_host', 'in_cohort', 'Your cohort has a new host', 'You are in this cohort, so you are told who sees what you do.'],
    ['cohort_taken_out', 'was_in_cohort', 'You are not in a cohort any more', 'You were in this cohort, and a host took you out of it.'],
  ])('has the words of the server for %s, and only such a line has its program (#2064)', (kind, reason, words, why) => {
    const target = { ...resource.target, program_slug: 'basics', cohort_slug: 'january' };
    const line = notificationSchema.parse({
      ...resource,
      kind,
      level: 1,
      reason,
      message: 'The words',
      actor: null,
      actors: [],
      space: null,
      target,
    });

    expect(notificationSentence(line)).toBe('The words');
    expect(notificationSentence({ ...line, message: null })).toBe(words);
    expect(notificationReasonSentence(line)).toContain(why);
    expect(line.target).toMatchObject({ program_slug: 'basics', cohort_slug: 'january' });
    expect(notificationSchema.parse(resource).target).not.toHaveProperty('program_slug');
  });

  it('has the words of the server for a question about a new owner without an answer (#1910)', () => {
    const line = notificationSchema.parse({
      ...resource,
      kind: 'ownership_unanswered',
      level: 1,
      reason: 'manages_community',
      message: 'Your question to Ada ended without an answer.',
      space: null,
      target: { ...resource.target, ownership_offer_cuid: 'q1' },
    });

    expect(notificationSentence(line)).toBe('Your question to Ada ended without an answer.');
    expect(notificationSentence({ ...line, message: null })).toBe('Your question about a new owner ended without an answer');
    expect(line.target.ownership_offer_cuid).toBe('q1');
  });

  it('says the end of an access in the zone of the reader (#1452)', () => {
    vi.useFakeTimers({ now: new Date('2027-01-21T10:00:00Z') });
    const line = notificationSchema.parse({
      ...resource,
      kind: 'access_ends_soon',
      level: 1,
      reason: 'has_access',
      actor: null,
      actors: [],
      title: null,
      excerpt: '',
      space: null,
      access: { group: { cuid: 'g1', name: 'Club' }, ends_at: '2027-01-28T22:59:59+00:00' },
      target: { ...resource.target, access_group_cuid: 'g1' },
    });

    expect(notificationSentence(line, 'Europe/Brussels')).toBe('Your access to Club ends on 28 January');
    expect(notificationSentence(line, 'Asia/Tokyo')).toBe('Your access to Club ends on 29 January, 07:59');
    expect(notificationSentence({ ...line, kind: 'access_ended' }, 'Europe/Brussels')).toBe('Your access to Club ended on 28 January');
    expect(notificationSentence({ ...line, access: null })).toBe('Your access to a group ends soon');
    expect(notificationReasonSentence(line)).toBe('The team of Knowii gave you an access with an end.');
    const card = { title: null, excerpt: '', notification_kind: line.kind, access: line.access };
    expect(catchUpLineHeadline(card, 'Europe/Brussels')).toBe('Your access to Club ends on 28 January');
    vi.useRealTimers();
  });

  it('uses the last author when the bundle has no list, and "Deleted member" without an author', () => {
    expect(notificationActorNames(notification({ actors: [], actor: person('Zoe') }))).toBe('Zoe');
    expect(notificationSentence(notification({ actors: [], actor: null }))).toBe('Deleted member replied to your post');
  });

  it('says where a mention happened', () => {
    expect(notificationSentence(notification({ kind: 'mention', actor: person('Marc'), actors: [person('Marc')] }))).toBe(
      'Marc mentioned you in Open discussion',
    );
    expect(notificationSentence(notification({ kind: 'mention', space: null, actors: [person('Marc')] }))).toBe(
      'Marc mentioned you in Knowii',
    );
  });
});

describe('the "Following" kinds (#1497)', () => {
  // A date of another year has its year: these events are in November 2026
  beforeEach(() => {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-11-15T12:00:00Z') });
  });
  afterEach(() => {
    vi.useRealTimers();
  });

  const level2 = (changes: Partial<Notification>) =>
    notification({ level: 2, reason: 'follows_thread', actors: [person('Anna')], actor: person('Anna'), ...changes });

  it('parses the five level 2 kinds, the reason, the follow reason and the new target fields', () => {
    const parsed = notificationSchema.parse({
      ...resource,
      kind: 'lesson_new',
      level: 2,
      reason: 'started_course',
      follow_reason: null,
      items_count: '3',
      target: { ...resource.target, page_slug: 'lesson-2' },
    });

    expect(parsed.kind).toBe('lesson_new');
    expect(parsed.level).toBe(2);
    expect(parsed.reason).toBe('started_course');
    expect(parsed.items_count).toBe(3);
    expect(parsed.target.page_slug).toBe('lesson-2');
    for (const kind of ['thread_comment', 'thread_reply', 'space_post', 'space_chat']) {
      expect(notificationSchema.safeParse({ ...resource, kind, level: 2 }).success).toBe(true);
    }
    expect(notificationSchema.safeParse({ ...resource, reason: 'because' }).success).toBe(false);
  });

  it('builds one sentence per kind from the live counts', () => {
    expect(notificationSentence(level2({ kind: 'thread_comment', items_count: 3 }))).toBe('3 new replies in Notes workflow');
    expect(notificationSentence(level2({ kind: 'thread_comment', items_count: 1 }))).toBe('Anna replied in Notes workflow');
    expect(notificationSentence(level2({ kind: 'thread_reply', items_count: 2, title: null }))).toBe(
      '2 new replies in a thread of Open discussion',
    );
    expect(notificationSentence(level2({ kind: 'space_post', items_count: 1 }))).toBe('Anna posted in Open discussion: Notes workflow');
    expect(notificationSentence(level2({ kind: 'space_post', items_count: 4 }))).toBe('4 new posts in Open discussion');
    expect(notificationSentence(level2({ kind: 'space_chat', items_count: 9, title: null }))).toBe('Messages in Open discussion');
    expect(
      notificationSentence(
        level2({ kind: 'lesson_new', items_count: 1, title: 'Lesson one', space: { cuid: 's2', slug: 'c', name: 'Course' } }),
      ),
    ).toBe('Lesson Lesson one of Course is out');
    expect(notificationSentence(level2({ kind: 'lesson_new', items_count: 2, space: { cuid: 's2', slug: 'c', name: 'Course' } }))).toBe(
      '2 new lessons in Course',
    );
  });

  it('writes the line of a new event with its start in the zone of the reader, and the title (#1513)', () => {
    const event = level2({
      kind: 'event_new',
      reason: 'space_everything',
      title: 'Weekly review office hour',
      event_starts_at: new Date('2026-11-18T16:00:00Z'),
      space: { cuid: 's3', slug: 'office-hours', name: 'Office hours' },
    });

    expect(notificationSentence(event, 'Europe/Brussels')).toBe(
      `${formatEventStart(new Date('2026-11-18T16:00:00Z'), 'Europe/Brussels')}: Weekly review office hour`,
    );
    expect(notificationSentence(event, 'Europe/Brussels')).toContain('18 Nov, 17:00');
    expect(notificationSentence(event, 'Asia/Singapore')).toContain('19 Nov, 00:00');
    expect(notificationSentenceHasTitle(event)).toBe(true);
    expect(notificationShowsItem(event)).toBe(true);
    expect(FOLLOWING_KINDS).toContain('event_new');
    expect(notificationSentence({ ...event, event_starts_at: null })).toBe('An event in Office hours');
    expect(
      notificationSchema
        .parse({
          ...resource,
          kind: 'event_new',
          level: 2,
          reason: 'space_everything',
          event_starts_at: '2026-11-18T16:00:00.000000Z',
          target: { ...resource.target, comment_cuid: null, event_cuid: 'e1', event_slug: 'weekly-review' },
        })
        .event_starts_at?.toISOString(),
    ).toBe('2026-11-18T16:00:00.000Z');
  });

  describe('the lines of an event that the member answered (#1482)', () => {
    const start = new Date('2026-11-18T16:00:00Z');
    const end = new Date('2026-11-18T17:00:00Z');
    const eventLine = (changes: Partial<Notification>) =>
      notification({
        level: 1,
        reason: 'answered_event',
        actor: null,
        actors: [],
        title: 'Weekly review office hour',
        excerpt: 'Bring your questions',
        event_starts_at: start,
        event_ends_at: end,
        space: { cuid: 's3', slug: 'office-hours', name: 'Office hours' },
        target: { ...resource.target, post_slug: null, post_cuid: null, comment_cuid: null, event_cuid: 'e1', event_slug: 'weekly-review' },
        ...changes,
      });

    it('parses the five kinds, the three reasons and the change', () => {
      for (const kind of ['event_changed', 'event_reminder_24h', 'event_reminder_1h', 'event_replay', 'event_replay_yes'] as const) {
        expect(notificationSchema.parse({ ...resource, kind, reason: 'said_yes', actor: null, actors: [] }).kind).toBe(kind);
      }
      for (const reason of ['answered_event', 'said_yes', 'asked_replay'] as const) {
        expect(notificationSchema.parse({ ...resource, reason }).reason).toBe(reason);
      }
      for (const change of ['moved', 'details', 'cancelled', 'restored'] as const) {
        expect(notificationSchema.parse({ ...resource, kind: 'event_changed', event_change: change }).event_change).toBe(change);
      }
      expect(notificationSchema.parse({ ...resource, event_change: null }).event_change).toBeNull();
      expect(() => notificationSchema.parse({ ...resource, event_change: 'renamed' })).toThrow();
    });

    it('writes the change with the new time in the zone of the reader, start and end', () => {
      const zone = 'Europe/Brussels';
      const at = formatEventRange(start, end, zone);
      expect(at).toContain('17:00 to 18:00');

      expect(notificationSentence(eventLine({ kind: 'event_changed', event_change: 'moved' }), zone)).toBe(
        `Moved: Weekly review office hour. New time: ${at}`,
      );
      expect(notificationSentence(eventLine({ kind: 'event_changed', event_change: 'details' }), zone)).toBe(
        'Place or meeting address changed: Weekly review office hour',
      );
      expect(notificationSentence(eventLine({ kind: 'event_changed', event_change: 'cancelled' }), zone)).toBe(
        'Cancelled: Weekly review office hour',
      );
      expect(notificationSentence(eventLine({ kind: 'event_changed', event_change: 'restored' }), zone)).toBe(
        `Back on: Weekly review office hour, ${at}`,
      );
      expect(notificationSentence(eventLine({ kind: 'event_changed', event_change: 'moved' }), 'Asia/Singapore')).toContain(
        '19 November, 00:00',
      );
      // A new end alone: the line shows the new range, not only the start that did not change
      expect(
        notificationSentence(
          eventLine({ kind: 'event_changed', event_change: 'moved', event_ends_at: new Date('2026-11-18T17:30:00Z') }),
          zone,
        ),
      ).toContain('17:00 to 18:30');
      // Without the end (an older answer of the server): the start alone
      expect(notificationSentence(eventLine({ kind: 'event_changed', event_change: 'moved', event_ends_at: null }), zone)).toBe(
        `Moved: Weekly review office hour. New time: ${formatEventStart(start, zone)}`,
      );
    });

    it('writes a reminder with the day in words, and the replay', () => {
      const zone = 'Asia/Singapore';

      expect(notificationSentence(eventLine({ kind: 'event_reminder_24h', reason: 'said_yes' }), zone)).toBe(
        `${formatEventSoon(start, zone)}: Weekly review office hour`,
      );
      expect(notificationSentence(eventLine({ kind: 'event_reminder_1h', reason: 'said_yes' }), zone)).toBe(
        `${formatEventSoon(start, zone)}: Weekly review office hour`,
      );
      // The 1-hour line of an event with a meeting address says "Join"
      expect(notificationSentence(eventLine({ kind: 'event_reminder_1h', reason: 'said_yes', can_join: true }), zone)).toBe(
        `${formatEventSoon(start, zone)}: Weekly review office hour. Join`,
      );
      expect(notificationSentence(eventLine({ kind: 'event_reminder_24h', reason: 'said_yes', can_join: true }), zone)).not.toContain(
        'Join',
      );
      expect(notificationSentence(eventLine({ kind: 'event_replay', reason: 'asked_replay' }), zone)).toBe(
        'The replay of Weekly review office hour is ready',
      );
      expect(notificationSentence(eventLine({ kind: 'event_replay_yes', level: 2, reason: 'said_yes' }), zone)).toBe(
        'The replay of Weekly review office hour is ready',
      );
      // Only when our server knows it (#1941)
      for (const [isIn, words] of [
        [true, '. You are in it'],
        [false, '. You are not in it'],
        [null, ''],
      ] as const) {
        expect(notificationSentence(eventLine({ kind: 'event_replay', in_the_replay: isIn }), zone)).toBe(
          `The replay of Weekly review office hour is ready${words}`,
        );
      }
    });

    it('names nobody, counts nobody, and holds the title in the sentence', () => {
      const kinds = ['event_changed', 'event_reminder_24h', 'event_reminder_1h', 'event_replay', 'event_replay_yes'] as const;
      for (const kind of kinds) {
        const line = eventLine({ kind, event_change: kind === 'event_changed' ? 'cancelled' : null });
        const sentence = notificationSentence(line, 'Europe/Brussels');
        expect(sentence).not.toContain('Deleted member');
        expect(sentence).not.toMatch(/members?\b|people|going/);
        expect(notificationSentenceHasTitle(line)).toBe(true);
      }
    });

    it('writes a sentence without the title when the event is gone', () => {
      const gone = { title: null, event_starts_at: null };
      expect(notificationSentence(eventLine({ kind: 'event_changed', event_change: 'moved', ...gone }))).toBe(
        'An event that you answered changed',
      );
      expect(notificationSentence(eventLine({ kind: 'event_reminder_1h', ...gone }))).toBe('An event that you answered starts soon');
      expect(notificationSentence(eventLine({ kind: 'event_replay', ...gone }))).toBe('The replay of an event that you answered is ready');
      expect(notificationSentenceHasTitle(eventLine({ kind: 'event_replay', ...gone }))).toBe(false);
    });

    it('puts the replay of a Yes in "Following", the other lines in "Needs you"', () => {
      expect(FOLLOWING_KINDS).toContain('event_replay_yes');
      for (const kind of ['event_changed', 'event_reminder_24h', 'event_reminder_1h', 'event_replay'] as const) {
        expect(FOLLOWING_KINDS).not.toContain(kind);
      }
    });

    it('says why: the answer of the member', () => {
      const community = { cuid: 'c1', slug: 'knowii', name: 'Knowii' };
      const space = { cuid: 's3', slug: 'office-hours', name: 'Office hours' };
      expect(notificationReasonSentence({ reason: 'answered_event', follow_reason: null, space, community })).toBe(
        'You said Yes or Replay only to this event.',
      );
      expect(notificationReasonSentence({ reason: 'said_yes', follow_reason: null, space, community })).toBe('You said Yes to this event.');
      expect(notificationReasonSentence({ reason: 'asked_replay', follow_reason: null, space, community })).toBe(
        'You said Replay only to this event, so you are told when its replay is ready.',
      );
    });
  });

  it('shows the title once: in the sentence, or under it', () => {
    expect(notificationSentenceHasTitle(level2({ kind: 'thread_comment' }))).toBe(true);
    expect(notificationSentenceHasTitle(level2({ kind: 'space_post', items_count: 1 }))).toBe(true);
    expect(notificationSentenceHasTitle(level2({ kind: 'space_post', items_count: 3 }))).toBe(false);
    expect(notificationSentenceHasTitle(notification())).toBe(false);
  });

  it('shows no title and no excerpt for a line of several new posts or lessons (#1509)', () => {
    expect(notificationShowsItem(level2({ kind: 'space_post', items_count: 3 }))).toBe(false);
    expect(notificationShowsItem(level2({ kind: 'lesson_new', items_count: 2 }))).toBe(false);
    expect(notificationShowsItem(level2({ kind: 'space_post', items_count: 1 }))).toBe(true);
    expect(notificationShowsItem(level2({ kind: 'lesson_new', items_count: 1 }))).toBe(true);
    expect(notificationShowsItem(level2({ kind: 'thread_comment', items_count: 3 }))).toBe(true);
    expect(notificationShowsItem(notification())).toBe(true);
  });

  it('says why in a sentence for each reason, and names the link after its setting', () => {
    const space = { cuid: 's1', slug: 'open', name: 'Open discussion' };
    const community = { cuid: 'c1', slug: 'knowii', name: 'Knowii' };
    // A decision on a report (#1480)
    expect(notificationReasonSentence({ reason: 'sent_report', follow_reason: null, space: null, community })).toBe('You sent a report.');
    expect(notificationReasonSentence({ reason: 'decision_about_you', follow_reason: null, space: null, community })).toBe(
      'The team of Knowii decided about your content or your membership.',
    );
    expect(notificationReasonSentence({ reason: 'wrote_post', follow_reason: null, space, community })).toBe(
      'You wrote this post, and someone replied to it.',
    );
    expect(notificationReasonSentence({ reason: 'mentioned', follow_reason: null, space, community })).toBe('Someone mentioned you.');
    expect(notificationReasonSentence({ reason: 'follows_thread', follow_reason: 'wrote', space, community })).toBe(
      'You follow this thread because you wrote it.',
    );
    expect(notificationReasonSentence({ reason: 'follows_thread', follow_reason: 'replied', space, community })).toBe(
      'You follow this thread because you replied in it.',
    );
    expect(notificationReasonSentence({ reason: 'follows_thread', follow_reason: 'manual', space, community })).toBe(
      'You follow this thread because you chose to follow it.',
    );
    expect(notificationReasonSentence({ reason: 'space_everything', follow_reason: null, space, community })).toContain('Open discussion');
    expect(notificationSettingsLinkName({ space, community: { cuid: 'c1', slug: 'knowii', name: 'Knowii' } })).toBe(
      'Notification settings for Open discussion',
    );
  });
});

describe('the words of a space level (#1497)', () => {
  it('offers Everything to a discussion space and a chat space only, and nothing to a link space', () => {
    expect(spaceNotificationLevelsFor('discussion')).toEqual(['all', 'mine', 'none']);
    expect(spaceNotificationLevelsFor('chat')).toEqual(['all', 'mine', 'none']);
    // An events space has Everything (#1513)
    expect(spaceNotificationLevelsFor('events')).toEqual(['all', 'mine', 'none']);
    expect(spaceNotificationLevelsFor('course')).toEqual(['mine', 'none']);
    expect(spaceNotificationLevelsFor('link')).toEqual([]);
    expect(SPACE_NOTIFICATION_LEVEL_LABELS.none.description).toBe('You will get nothing from this space, even when someone mentions you.');
    expect(SPACE_NOTIFICATION_LEVEL_LABELS.mine.description).toBe(
      'You are told when someone replies to you, mentions you, or writes in a thread that you follow.',
    );
    // An events space names the events that the member answered (#1482); the other spaces keep their words
    expect(spaceNotificationLevelDescription('mine', 'events')).toBe(
      'You are told when someone replies to you, mentions you, or writes in a thread that you follow, and about the events that you answered.',
    );
    expect(spaceNotificationLevelDescription('none', 'events')).toBe(
      'You will get nothing from this space, even when someone mentions you or an event that you answered is cancelled.',
    );
    expect(spaceNotificationLevelDescription('all', 'events')).toBe(SPACE_NOTIFICATION_LEVEL_LABELS.all.description);
    for (const type of ['discussion', 'chat', 'course', 'pages', 'resources']) {
      expect(spaceNotificationLevelDescription('mine', type)).toBe(
        'You are told when someone replies to you, mentions you, or writes in a thread that you follow.',
      );
      expect(spaceNotificationLevelDescription('none', type)).toBe('You will get nothing from this space, even when someone mentions you.');
    }
    expect(SPACE_NOTIFICATION_LEVEL_LABELS.all.name).toBe('Everything');
    expect(SPACE_NOTIFICATION_LEVEL_LABELS.mine.name).toBe('Only what is for me');
  });
});

describe('the catch-up and the tab title (#1476)', () => {
  const line = { title: 'A title', excerpt: 'An excerpt' };

  it('shows the title first and the excerpt under it, else the excerpt first', () => {
    expect(catchUpLineHeadline(line)).toBe('A title');
    expect(catchUpLineDetail(line)).toBe('An excerpt');
    expect(catchUpLineHeadline({ title: null, excerpt: 'Only text' })).toBe('Only text');
    expect(catchUpLineDetail({ title: null, excerpt: 'Only text' })).toBeNull();
    // A text that shows nothing, for example a line only
    expect(catchUpLineHeadline({ title: null, excerpt: '' })).toBe('No text to preview');
    expect(catchUpLineDetail({ title: 'A title', excerpt: '' })).toBeNull();
  });

  it('shows the words of the server for a line about a decision on a report (#1480)', () => {
    const message = 'Your report on a post in Knowii was handled: removed';
    expect(catchUpLineHeadline({ message, title: null, excerpt: '' })).toBe(message);
    expect(catchUpLineHeadline({ message: null, title: 'A title', excerpt: '' })).toBe('A title');
  });

  it('says what happened on a line of an event that the member answered (#1482)', () => {
    const event = {
      title: 'Weekly review office hour',
      excerpt: 'Bring your questions',
      notification_kind: 'event_changed' as const,
      event_change: 'cancelled' as const,
      event_starts_at: new Date('2026-11-18T16:00:00Z'),
      event_ends_at: new Date('2026-11-18T17:00:00Z'),
    };
    expect(catchUpLineHeadline(event, 'Europe/Brussels')).toBe('Cancelled: Weekly review office hour');
    expect(catchUpLineHeadline({ ...event, notification_kind: 'event_replay', event_change: null })).toBe(
      'The replay of Weekly review office hour is ready',
    );
    expect(catchUpLineHeadline({ ...event, notification_kind: 'event_replay', event_change: null, in_the_replay: true })).toBe(
      'The replay of Weekly review office hour is ready. You are in it',
    );
    // The other lines keep the title
    expect(catchUpLineHeadline({ ...event, notification_kind: null, event_change: null })).toBe('Weekly review office hour');
    expect(
      catchUpSchema.parse({
        lines: [
          {
            ...resource,
            author: null,
            kind: 'needs_you',
            date: '2026-11-15T10:00:00Z',
            ...event,
            event_starts_at: '2026-11-18T16:00:00Z',
            event_ends_at: null,
          },
        ],
        has_more: false,
      }).lines[0]?.event_change,
    ).toBe('cancelled');
  });

  it('the line that a replay is ready keeps the own part that the server says (#1941)', () => {
    const line = { ...resource, title: 'Weekly review', excerpt: '', event_change: null, in_the_replay: false };
    const says = 'The replay of Weekly review is ready. You are not in it';
    expect(notificationSentence(notificationSchema.parse({ ...line, kind: 'event_replay' }))).toBe(says);
    const parsed = catchUpSchema.parse({
      lines: [{ ...line, author: null, kind: 'needs_you', notification_kind: 'event_replay', date: '2026-11-15T10:00:00Z' }],
      has_more: false,
    });
    expect(parsed.lines.map((one) => catchUpLineHeadline(one))).toEqual([says]);
  });

  it('adds the bell number and the messages in the tab title, with "9+" above 9 and nothing at zero', () => {
    expect(tabTitle('Home', 0, 0)).toBe('Home');
    expect(tabTitle('Home', 2, 1)).toBe('(3) Home');
    expect(tabTitle('Home', 0, 4)).toBe('(4) Home');
    expect(tabTitle('Home', 9, 0)).toBe('(9) Home');
    expect(tabTitle('Home', 6, 4)).toBe('(9+) Home');
    expect(tabTitleBadge(-1, 0)).toBeNull();
  });

  it('knows the three kinds of lines and no count', () => {
    const parsed = catchUpSchema.safeParse({
      lines: [{ ...resource, author: null, kind: 'needs_you', date: '2026-11-15T10:00:00Z' }],
      has_more: false,
    });
    expect(parsed.success).toBe(true);
    expect(
      catchUpSchema.safeParse({ lines: [{ ...resource, author: null, kind: 'other', date: '2026-11-15T10:00:00Z' }], has_more: false })
        .success,
    ).toBe(false);
  });
});

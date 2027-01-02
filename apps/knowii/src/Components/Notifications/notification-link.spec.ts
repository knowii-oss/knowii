import { afterEach, describe, expect, it } from 'vitest';
import type { NotificationTarget } from '@knowii/common';
import { commentAnchor } from '@/Components/Comments/CommentSection';
import { makeNotification } from '@/test-utils/notifications';
import addresses from '../../../../../tests/Fixtures/item-addresses.json';
import { commentHash, commentInAddress, messageAnchor, messageInAddress, notificationHref } from './notification-link';
import { threadOf } from './notification-thread';

const route = (name: string, params: Record<string, string>) => `/${name}/${Object.values(params).join('/')}`;

describe('notificationHref (#1484)', () => {
  it('uses the anchor of the comment permalinks (#1205)', () => {
    expect(commentHash('abc')).toBe(commentAnchor('abc'));
  });

  it('opens the post page at the comment', () => {
    expect(notificationHref(makeNotification('a'), route)).toBe('/posts.show/knowii/open/post-a#comment-comment-a');
  });

  it('opens the post page for a mention in the post itself', () => {
    const mention = makeNotification('a', {
      kind: 'mention',
      target: {
        post_slug: 'my-post',
        post_cuid: 'p1',
        comment_cuid: null,
        chat_message_cuid: null,
        thread_cuid: null,
        resource_cuid: null,
        resource_slug: null,
        page_slug: null,
        event_cuid: null,
        event_slug: null,
      },
    });

    expect(notificationHref(mention, route)).toBe('/posts.show/knowii/open/my-post');
  });

  it('has no thread to mute for a message of a session of an event (#1935)', () => {
    const line = makeNotification('a', { kind: 'mention' });
    const target = { ...line.target, post_slug: null, post_cuid: null, comment_cuid: null, chat_message_cuid: 'm1' };

    expect(threadOf({ ...line, target })).toEqual({ kind: 'message', messageCuid: 'm1' });
    expect(threadOf({ ...line, target: { ...target, event_cuid: 'e1', event_slug: 'weekly-review' } })).toBeNull();
  });

  it('opens the chat space at the message, and at its thread for a reply', () => {
    const target: NotificationTarget = {
      post_slug: null,
      post_cuid: null,
      comment_cuid: null,
      chat_message_cuid: 'm1',
      thread_cuid: null,
      resource_cuid: null,
      resource_slug: null,
      page_slug: null,
      event_cuid: null,
      event_slug: null,
    };

    expect(notificationHref(makeNotification('a', { kind: 'mention', target }), route)).toBe(
      `/spaces.show/knowii/open#${messageAnchor('m1')}`,
    );
    expect(notificationHref(makeNotification('a', { kind: 'mention', target: { ...target, thread_cuid: 'root' } }), route)).toBe(
      '/spaces.show/knowii/open?thread=root#message-m1',
    );
  });

  it('opens the resource page at the comment', () => {
    const target: NotificationTarget = {
      post_slug: null,
      post_cuid: null,
      comment_cuid: 'k1',
      chat_message_cuid: null,
      thread_cuid: null,
      resource_cuid: 'r1',
      resource_slug: 'a-resource',
      page_slug: null,
      event_cuid: null,
      event_slug: null,
    };

    expect(notificationHref(makeNotification('a', { target }), route)).toBe('/resources.show/knowii/open/a-resource#comment-k1');
  });

  it('opens the page of a new event, and the page of its space when the target has no slug of the event (#1514)', () => {
    const target: NotificationTarget = {
      post_slug: null,
      post_cuid: null,
      comment_cuid: null,
      chat_message_cuid: null,
      thread_cuid: null,
      resource_cuid: null,
      resource_slug: null,
      page_slug: null,
      event_cuid: 'e1',
      event_slug: 'weekly-review',
    };

    expect(notificationHref(makeNotification('a', { kind: 'event_new', level: 2, target }), route)).toBe(
      '/events.show/knowii/open/weekly-review',
    );
    // A row of an older server names the event by its cuid only
    expect(notificationHref(makeNotification('a', { kind: 'event_new', level: 2, target: { ...target, event_slug: null } }), route)).toBe(
      '/spaces.show/knowii/open',
    );
    expect(threadOf(makeNotification('a', { kind: 'event_new', level: 2, target }))).toBeNull();
  });

  it('opens the page of the event at the comment for a comment, a reply or a mention on an event (#1516)', () => {
    const target: NotificationTarget = {
      post_slug: null,
      post_cuid: null,
      comment_cuid: 'k1',
      chat_message_cuid: null,
      thread_cuid: null,
      resource_cuid: null,
      resource_slug: null,
      page_slug: null,
      event_cuid: 'e1',
      event_slug: 'weekly-review',
    };

    for (const kind of ['event_comment', 'comment_reply', 'mention'] as const) {
      expect(notificationHref(makeNotification('a', { kind, level: 1, target }), route)).toBe(
        '/events.show/knowii/open/weekly-review#comment-k1',
      );
    }
    expect(threadOf(makeNotification('a', { kind: 'event_comment', level: 1, target }))).toBeNull();
  });

  it('opens the page of the lesson at the comment for a comment, a reply or a mention on a lesson (#1440)', () => {
    const target = { ...makeNotification('a').target, post_slug: null, post_cuid: null, page_slug: 'first-lesson', comment_cuid: 'k1' };

    for (const kind of ['lesson_comment', 'comment_reply', 'mention'] as const) {
      expect(notificationHref(makeNotification('a', { kind, level: 1, target }), route)).toBe(
        '/pages.show/knowii/open/first-lesson#comment-k1',
      );
      expect(threadOf(makeNotification('a', { kind, level: 1, target }))).toBeNull();
    }
  });

  it('opens the report or the decision on "Your reports", without a space (#1480)', () => {
    const none: NotificationTarget = {
      post_slug: null,
      post_cuid: null,
      comment_cuid: null,
      chat_message_cuid: null,
      thread_cuid: null,
      resource_cuid: null,
      resource_slug: null,
      page_slug: null,
      event_cuid: null,
      event_slug: null,
      report_cuid: null,
      decision_cuid: null,
    };
    const withQuery = (name: string, params: Record<string, string>) => `/${name}?${new URLSearchParams(params).toString()}`;

    expect(
      notificationHref(makeNotification('a', { kind: 'report_result', space: null, target: { ...none, report_cuid: 'r1' } }), withQuery),
    ).toBe('/user-reports.index?report=r1#report-r1');
    // The query in alphabetical order: the router keeps the fragment
    expect(
      notificationHref(
        makeNotification('a', { kind: 'moderation_decision', space: null, target: { ...none, decision_cuid: 'd1' } }),
        withQuery,
      ),
    ).toBe('/user-reports.index?decision=d1&view=decisions#decision-d1');
    expect(threadOf(makeNotification('a', { kind: 'report_result', space: null, target: { ...none, report_cuid: 'r1' } }))).toBeNull();
  });

  it('opens the page of the case for a new report, without a space (#1480)', () => {
    const target: NotificationTarget = { ...NO_TARGET, moderation_case_cuid: 'm1' };
    const line = makeNotification('a', { kind: 'report_new', space: null, target });

    expect(notificationHref(line, route)).toBe('/moderation-cases.show/knowii/m1');
    expect(threadOf(line)).toBeNull();
  });

  it('opens the page "Storage" of the community for a full storage, without a space (#1909)', () => {
    const line = makeNotification('a', { kind: 'storage', space: null, target: { ...NO_TARGET, storage_alert_cuid: 's1' } });

    expect(notificationHref(line, route)).toBe('/communities.storage/knowii');
    expect(threadOf(line)).toBeNull();
  });

  it('opens the page "Plan" of the community that is nearly full or full, without a space (#1910)', () => {
    const line = makeNotification('a', { kind: 'member_places', space: null, target: { ...NO_TARGET, member_alert_cuid: 'p1' } });

    expect(notificationHref(line, route)).toBe('/communities.plan/knowii');
    expect(threadOf(line)).toBeNull();
  });

  it('opens the page of a cohort, and the program for a person who was taken out, without a space (#2064)', () => {
    const place = makeNotification('a', {
      kind: 'cohort_place',
      space: null,
      target: { ...NO_TARGET, program_slug: 'basics', cohort_slug: 'january' },
    });
    const out = makeNotification('a', { kind: 'cohort_taken_out', space: null, target: { ...NO_TARGET, program_slug: 'basics' } });

    expect(notificationHref(place, route)).toBe('/programs.cohort/knowii/basics/january');
    expect(notificationHref(out, route)).toBe('/programs.show/knowii/basics');
    expect(threadOf(place)).toBeNull();
  });

  it('opens "Transfer the ownership" of the settings for a question without an answer, without a space (#1910)', () => {
    const line = makeNotification('a', { kind: 'ownership_unanswered', space: null, target: { ...NO_TARGET, ownership_offer_cuid: 'q1' } });

    expect(notificationHref(line, route)).toBe('/communities.settings/knowii#owner');
    expect(threadOf(line)).toBeNull();
  });

  it('opens the settings for the new owner of a community, without a space (#1910)', () => {
    const line = makeNotification('a', { kind: 'ownership_received', space: null, target: { ...NO_TARGET, ownership_offer_cuid: 'q1' } });

    expect(notificationHref(line, route)).toBe('/communities.settings/knowii');
  });

  it('opens "Your access" for the end of an access, without a space (#1452)', () => {
    const line = makeNotification('a', { kind: 'access_ends_soon', space: null, target: { ...NO_TARGET, access_group_cuid: 'g1' } });

    expect(notificationHref(line, route)).toBe('/communities.about/knowii#your-access-title');
    expect(threadOf(line)).toBeNull();
  });

  it('has no address without a space, or without a target', () => {
    expect(notificationHref(makeNotification('a', { space: null }), route)).toBeNull();
    const empty: NotificationTarget = {
      post_slug: null,
      post_cuid: null,
      comment_cuid: null,
      chat_message_cuid: null,
      thread_cuid: null,
      resource_cuid: null,
      resource_slug: null,
      page_slug: null,
      event_cuid: null,
      event_slug: null,
    };
    expect(notificationHref(makeNotification('a', { target: empty }), route)).toBeNull();
  });

  it('opens a new lesson, and the course for several new lessons in one line (#1475)', () => {
    const target = { ...makeNotification('a').target, post_slug: null, post_cuid: null, comment_cuid: null, page_slug: 'first-lesson' };
    const line = (items_count: number) => makeNotification('a', { kind: 'lesson_new', level: 2, target, items_count });

    expect(notificationHref(line(1), route)).toBe('/pages.show/knowii/open/first-lesson');
    expect(notificationHref(line(2), route)).toBe('/spaces.show/knowii/open');
    expect(threadOf(line(1))).toBeNull();
  });
});

const NO_TARGET: NotificationTarget = {
  post_slug: null,
  post_cuid: null,
  comment_cuid: null,
  chat_message_cuid: null,
  thread_cuid: null,
  resource_cuid: null,
  resource_slug: null,
  page_slug: null,
  event_cuid: null,
  event_slug: null,
};

// The same table as ItemAddressTest.php
describe('the addresses of the items, here and in the emails (#1393)', () => {
  afterEach(() => window.history.replaceState(null, '', '/'));

  it.each(Object.entries(addresses))('%s', (_name, item) => {
    const page = `/${[item.page.route, 'knowii', 'open', item.page.slug].filter(Boolean).join('/')}`;
    const target: NotificationTarget = { ...NO_TARGET, ...item.target };
    const named = [target.comment_cuid, target.chat_message_cuid];

    expect(notificationHref(makeNotification('a', { kind: 'mention', target }), route)).toBe(`${page}${item.app}`);
    window.history.replaceState(null, '', `${page}${item.mail}`);
    expect([commentInAddress(), messageInAddress()]).toEqual(named);
    // The sign-in page loses the part after the "#"
    window.history.replaceState(null, '', `${page}${item.mail.split('#')[0]}`);
    expect([commentInAddress(), messageInAddress()]).toEqual(named);
  });

  it('reads the hash first: a link in the page names another item than the email', () => {
    window.history.replaceState(null, '', '/x?comment=k1&message=m1#comment-k2');
    expect([commentInAddress(), messageInAddress()]).toEqual(['k2', 'm1']);
  });
});

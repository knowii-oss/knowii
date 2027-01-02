import type { Notification } from '@knowii/common';
import {
  COMMUNITY_ABOUT_URL,
  COMMUNITY_PLAN_URL,
  COMMUNITY_SETTINGS_URL,
  COMMUNITY_STORAGE_URL,
  EVENT_URL,
  MODERATION_CASE_URL,
  PAGE_URL,
  POST_URL,
  PROGRAM_COHORT_URL,
  PROGRAM_URL,
  RESOURCE_URL,
  SPACE_URL,
  USER_PROFILE_URL,
  USER_REPORTS_DECISION_QUERY_PARAM,
  USER_REPORTS_REPORT_QUERY_PARAM,
  USER_REPORTS_URL,
  USER_REPORTS_VIEW_QUERY_PARAM,
} from '@knowii/common';
import { OWNER_SECTION_ID } from '@/Components/Communities/ownership-words';
import { decisionAnchor, reportAnchor } from '@/Components/Reports/anchors';

type RouteFn = (name: string, params: Record<string, string>) => string;

/**
 * The anchor of a comment (#1205). WARNING: the same as `commentAnchor` in CommentSection (not imported: the layout would
 * load the whole comment section). A test keeps them equal.
 */
export const commentHash = (cuid: string) => `comment-${cuid}`;

/**
 * The anchor of a chat message in the page: `#message-{cuid}`, like `#comment-{cuid}` for the comments (#1205)
 */
export const messageAnchor = (cuid: string) => `message-${cuid}`;

/**
 * The part "Your access" of the page about a community (#1452). WARNING: aligned with ItemAddress::ofOwnAccess()
 */
export const YOUR_ACCESS_ANCHOR = 'your-access-title';

/**
 * "Recordings" in the profile (#1941). WARNING: aligned with ReplayNotice.php
 */
export const RECORDINGS_ANCHOR = 'recordings';

/**
 * The query parameter of a chat space that opens the thread of a message: `?thread={cuid}`
 */
export const THREAD_QUERY_PARAM = 'thread';

/**
 * The query parameters that name a comment or a message: `?comment={cuid}`, `?message={cuid}` (#1393). The address of an
 * email has one next to its hash, because the hash is lost when the sign-in page comes first. WARNING: aligned with
 * ItemAddress.php
 */
export const COMMENT_QUERY_PARAM = 'comment';
export const MESSAGE_QUERY_PARAM = 'message';

/**
 * The item that the address of the page names: by its hash, else by its query
 */
function itemInAddress(anchor: string, parameter: string): string | null {
  const { hash, search } = window.location;
  const prefix = `#${anchor}`;
  return hash.startsWith(prefix) ? decodeURIComponent(hash.slice(prefix.length)) : new URLSearchParams(search).get(parameter) || null;
}

export const commentInAddress = (): string | null => itemInAddress(commentHash(''), COMMENT_QUERY_PARAM);

export const messageInAddress = (): string | null => itemInAddress(messageAnchor(''), MESSAGE_QUERY_PARAM);

/**
 * The address of the exact item that a notification is about (#1484):
 *
 * 1. a comment of a post: the post page with `#comment-{cuid}` (the form of the permalinks, #1205)
 * 2. a comment of a resource: the resource page with `#comment-{cuid}`
 * 3. a chat message: the chat space with `#message-{cuid}`, and `?thread={parent}` when the message is a reply
 * 4. a mention in a post: the post page
 * 5. a new event: the page of the event (#1514), or the page of its space when the target has no slug of the event
 * 6. a comment of an event (#1516): the event page with `#comment-{cuid}`
 * 7. a decision on a report (#1480): the report or the decision on "Your reports", which needs no space and no community. The
 *    query is in alphabetical order, so that the router keeps the fragment
 * 8. a new report (#1480): the page of its case, which needs no space
 * 9. a full storage (#1909): the page "Storage" of the community, which needs no space
 * 10. the end of an access (#1452): "Your access" on the page about the community, which needs no space
 * 11. a community that is nearly full or full (#1910): its page "Plan", which needs no space
 * 12. a question about a new owner without an answer (#1910): the section of the settings, which needs no space. For the new owner after a
 *    yes: the settings
 * 13. a comment of a lesson or a page (#1440): its page with `#comment-{cuid}`
 * 14. a message of a session of an event (#1935): the event page with `#message-{cuid}`, also for a reply
 * 15. a replay that the person went out of (#1941): "Recordings" in their profile, which needs no space. Whoever was taken out reads it on
 *     the page of the event, when they can open it
 * 16. a cohort (#2064): its page, or the page of its program for a person who was taken out. It needs no space
 *
 * A new lesson (#1475) opens its page. A line that bundles several new lessons opens the course.
 *
 * The server builds the same addresses for its emails (ItemAddress.php): one table of cases tests both. The ones of point 7
 * are in ModerationMessages.php.
 *
 * Null when the notification has no space (it cannot be opened). A line of the "Catch up" card (#1476) has the same target.
 */
export function notificationHref(
  notification: Pick<Notification, 'community' | 'space' | 'target'> & Partial<Pick<Notification, 'items_count' | 'kind'>>,
  route: RouteFn,
): string | null {
  const { community, space, target } = notification;
  if (notification.kind === 'replay_gone' || (notification.kind === 'replay_out' && !space)) {
    return `${route(USER_PROFILE_URL, {})}#${RECORDINGS_ANCHOR}`;
  }
  if (target.decision_cuid) {
    const query = { [USER_REPORTS_DECISION_QUERY_PARAM]: target.decision_cuid, [USER_REPORTS_VIEW_QUERY_PARAM]: 'decisions' };
    return `${route(USER_REPORTS_URL, query)}#${decisionAnchor(target.decision_cuid)}`;
  }
  if (target.report_cuid) {
    return `${route(USER_REPORTS_URL, { [USER_REPORTS_REPORT_QUERY_PARAM]: target.report_cuid })}#${reportAnchor(target.report_cuid)}`;
  }
  if (target.moderation_case_cuid) {
    return route(MODERATION_CASE_URL, { communitySlug: community.slug, moderationCase: target.moderation_case_cuid });
  }
  if (target.storage_alert_cuid) {
    return route(COMMUNITY_STORAGE_URL, { communitySlug: community.slug });
  }
  if (target.member_alert_cuid) {
    return route(COMMUNITY_PLAN_URL, { communitySlug: community.slug });
  }
  if (target.ownership_offer_cuid) {
    const settings = route(COMMUNITY_SETTINGS_URL, { communitySlug: community.slug });
    return notification.kind === 'ownership_received' ? settings : `${settings}#${OWNER_SECTION_ID}`;
  }
  if (target.program_slug) {
    const program = { communitySlug: community.slug, programSlug: target.program_slug };
    return target.cohort_slug ? route(PROGRAM_COHORT_URL, { ...program, cohortSlug: target.cohort_slug }) : route(PROGRAM_URL, program);
  }
  if (target.access_group_cuid) {
    return `${route(COMMUNITY_ABOUT_URL, { communitySlug: community.slug })}#${YOUR_ACCESS_ANCHOR}`;
  }
  if (!space) {
    return null;
  }
  const base = { communitySlug: community.slug, spaceSlug: space.slug };

  if (target.chat_message_cuid && target.event_slug) {
    return `${route(EVENT_URL, { ...base, eventSlug: target.event_slug })}#${messageAnchor(target.chat_message_cuid)}`;
  }
  if (target.chat_message_cuid) {
    const thread = target.thread_cuid ? `?${THREAD_QUERY_PARAM}=${encodeURIComponent(target.thread_cuid)}` : '';
    return `${route(SPACE_URL, base)}${thread}#${messageAnchor(target.chat_message_cuid)}`;
  }
  if (target.resource_slug) {
    const anchor = target.comment_cuid ? `#${commentHash(target.comment_cuid)}` : '';
    return `${route(RESOURCE_URL, { ...base, resourceSlug: target.resource_slug })}${anchor}`;
  }
  if (target.event_slug) {
    const anchor = target.comment_cuid ? `#${commentHash(target.comment_cuid)}` : '';
    return `${route(EVENT_URL, { ...base, eventSlug: target.event_slug })}${anchor}`;
  }
  if (target.event_cuid) {
    return route(SPACE_URL, base);
  }
  if (target.page_slug && target.comment_cuid) {
    return `${route(PAGE_URL, { ...base, pageSlug: target.page_slug })}#${commentHash(target.comment_cuid)}`;
  }
  if (target.post_slug) {
    const anchor = target.comment_cuid ? `#${commentHash(target.comment_cuid)}` : '';
    return `${route(POST_URL, { ...base, postSlug: target.post_slug })}${anchor}`;
  }
  if (target.page_slug) {
    const isOneLesson = (notification.items_count ?? 1) <= 1;
    return isOneLesson ? route(PAGE_URL, { ...base, pageSlug: target.page_slug }) : route(SPACE_URL, base);
  }
  return null;
}

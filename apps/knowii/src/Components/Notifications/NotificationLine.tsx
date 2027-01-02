import type { MouseEvent } from 'react';
import { useEffect, useRef, useState } from 'react';
import { Link } from '@inertiajs/react';
import { FaEllipsis, FaFlag, FaHardDrive, FaKey, FaRegCalendar, FaUserGroup } from 'react-icons/fa6';
import type { Notification } from '@knowii/common';
import {
  ACCESS_KINDS,
  COHORT_KINDS,
  EVENT_ANSWER_KINDS,
  formatFullDateTime,
  isolate,
  MODERATION_KINDS,
  NOTIFICATION_NEW_MARKER,
  notificationReasonSentence,
  notificationSentence,
  notificationSentenceHasTitle,
  notificationShowsItem,
  OWN_REPLAY_KINDS,
  notificationSettingsLinkName,
} from '@knowii/common';
import {
  Badge,
  Avatar,
  Button,
  cn,
  DropdownMenu,
  DropdownMenuItem,
  dropdownMenuItemClasses,
  RelativeTime,
  useAccountTimeZone,
} from '@/Components/ui';
import { canStopFollowing, threadOf } from './notification-thread';

// The menu of a line closes with a short transition and then gives the focus back to its button
const WHY_FOCUS_DELAY_MS = 150;

export interface NotificationLineProps {
  notification: Notification;
  // The address of the exact item, null when it cannot be opened
  href: string | null;
  // The line was new when the list loaded: bold, with the word "New" (never by color alone)
  isNew: boolean;
  // The name of the community is shown when the member is in more than one
  showCommunity: boolean;
  // A button of the line was pressed and the server did not answer yet
  busy: boolean;
  // Another device marked it as done while the focus was on it: it stays until the focus leaves it
  doneElsewhere: boolean;
  // The setting behind the line: the notification settings page, at the space of the line
  settingsHref: string;
  onOpen: (event: MouseEvent, notification: Notification, href: string) => void;
  onDone: (notification: Notification) => void;
  onStopFollowing: (notification: Notification) => void;
  onMuteThread: (notification: Notification) => void;
  onMuteSpace: (notification: Notification) => void;
  onLeave: (notification: Notification) => void;
  // Callback refs: the panel finds the line and its link to move the focus and to see what is on screen
  registerLine: (element: HTMLLIElement | null) => void;
  registerLink: (element: HTMLAnchorElement | null) => void;
}

/**
 * A line of the Notifications panel (design 5.1): the avatar of the last author (a calendar mark for the lines of an event
 * that the member answered and of its film, a flag for a report or a decision on it, a disk for a full storage, a key for the end of an
 * access, two people for a full community: they name nobody, #1482, #1940, #1480, #1909, #1452, #1910), one sentence, the title, a 2-line excerpt, the space and the time.
 * One link (the sentence, stretched over the line) and real buttons: "Done" on a "Needs you" line,
 * "Stop following" on a thread line of "Following", and a small menu on each line (#1497).
 */
export function NotificationLine(props: NotificationLineProps) {
  const { notification, href, isNew, showCommunity, busy, doneElsewhere, registerLine, registerLink } = props;
  const zone = useAccountTimeZone();
  // The time of a new event is written in the zone of the account, else of the browser (#1513)
  const sentence = notificationSentence(notification, zone);
  const where = [notification.space?.name, showCommunity ? notification.community.name : null]
    .filter((name) => name != null && name !== '')
    .map((name) => isolate(name ?? ''))
    .join(' · ');
  // A line for several new posts or lessons shows no title and no excerpt, and none is in its names (#1509)
  const showsItem = notificationShowsItem(notification);
  const showsTitle = showsItem && !!notification.title && !notificationSentenceHasTitle(notification);
  const label = `${sentence}${showsTitle ? `: ${isolate(notification.title ?? '')}` : ''}`;
  const avatar = notification.actor;
  const isFollowing = notification.level === 2;
  const isAboutReport = MODERATION_KINDS.includes(notification.kind);
  const isAboutStorage = notification.kind === 'storage';
  const isAboutAccess = ACCESS_KINDS.includes(notification.kind);
  const isAboutOwnReplay = OWN_REPLAY_KINDS.includes(notification.kind);
  const isAboutEvent = EVENT_ANSWER_KINDS.includes(notification.kind) || notification.kind === 'event_recording' || isAboutOwnReplay;
  const isAboutMembers = notification.kind === 'member_places';
  const isAboutOwner = notification.kind === 'ownership_unanswered' || notification.kind === 'ownership_received';
  // With the person who keeps the place, the line shows their picture (#2064)
  const isAboutCohort = COHORT_KINDS.includes(notification.kind) && avatar === null;
  const mark = isAboutReport
    ? 'report'
    : isAboutStorage
      ? 'storage'
      : isAboutAccess || isAboutOwner
        ? 'access'
        : isAboutEvent
          ? 'event'
          : isAboutMembers || isAboutCohort
            ? 'members'
            : null;
  const thread = threadOf(notification);

  // "Why did I get this?": the reason, shown under the line, with the focus on it so that it is read
  const [whyOpen, setWhyOpen] = useState(false);
  const why = useRef<HTMLDivElement>(null);
  useEffect(() => {
    if (!whyOpen) {
      return;
    }
    why.current?.focus();
    // The menu gives the focus back to its button when it closes, after this effect: the reason takes it again, unless the
    // member moved the focus to another place in the meantime
    const timer = setTimeout(() => {
      const active = document.activeElement;
      if (active === document.body || (active instanceof HTMLElement && active.getAttribute('aria-haspopup') === 'menu')) {
        why.current?.focus();
      }
    }, WHY_FOCUS_DELAY_MS);
    return () => clearTimeout(timer);
  }, [whyOpen]);

  const sentenceClasses = cn('text-sm wrap-anywhere', isNew ? 'font-bold' : 'font-medium');
  // The space after the word keeps "New" and the name apart in the accessible name of the link
  const newWord = isNew && (
    <>
      <span className="mr-1 inline-block align-middle">
        <Badge variant="accent">{NOTIFICATION_NEW_MARKER}</Badge>
      </span>{' '}
    </>
  );

  return (
    <li
      ref={registerLine}
      data-notification-cuid={notification.cuid}
      onBlur={(event) => {
        if (doneElsewhere && !event.currentTarget.contains(event.relatedTarget)) {
          props.onLeave(notification);
        }
      }}
      className="@container relative rounded-lg px-2 py-3 focus-within:bg-overlay/5 hover:bg-overlay/5"
    >
      {/* With large text on a phone, the buttons go under the words, which then have the whole width beside the avatar */}
      <div data-line-row className="flex flex-wrap gap-3 @3xs:flex-nowrap">
        {mark !== null ? (
          // A line about an event that the member answered (#1482), a report (#1480), a storage (#1909), the end of an
          // access (#1452) or a full community (#1910) names nobody: a mark, never "Deleted member"
          <span
            aria-hidden="true"
            data-line-icon={mark}
            className="inline-flex size-8 shrink-0 items-center justify-center rounded-full border border-border bg-well text-primary"
          >
            {mark === 'report' && <FaFlag className="size-4" />}
            {mark === 'storage' && <FaHardDrive className="size-4" />}
            {mark === 'access' && <FaKey className="size-4" />}
            {mark === 'event' && <FaRegCalendar className="size-4" />}
            {mark === 'members' && <FaUserGroup className="size-4" />}
          </span>
        ) : (
          <Avatar name={avatar?.name} imageUrl={avatar?.avatar_url ?? null} size="sm" />
        )}
        <div className="flex min-w-0 flex-1 flex-col gap-1">
          {href ? (
            <Link
              ref={registerLink}
              href={href}
              onClick={(event) => props.onOpen(event, notification, href)}
              className={cn(
                sentenceClasses,
                'rounded text-primary after:absolute after:inset-0 after:content-[""] focus-visible:outline-2 focus-visible:outline-primary',
              )}
            >
              {newWord}
              {sentence}
            </Link>
          ) : (
            <p className={sentenceClasses}>
              {newWord}
              {sentence}
            </p>
          )}
          {showsTitle && (
            <p dir="auto" className="truncate text-sm text-primary">
              {notification.title}
            </p>
          )}
          {showsItem && notification.excerpt && (
            <p dir="auto" className="line-clamp-2 text-sm break-words text-muted">
              {notification.excerpt}
            </p>
          )}
          <p className="flex flex-wrap gap-x-2 text-xs text-muted">
            {where && <span className="min-w-0 wrap-anywhere">{where}</span>}
            <span>
              <RelativeTime date={notification.updated_at} />
              <span className="sr-only">, {formatFullDateTime(notification.updated_at, zone)}</span>
            </span>
          </p>
          {doneElsewhere && <p className="text-xs font-bold text-primary">Done on another device</p>}
          {whyOpen && (
            <div
              ref={why}
              id={`notification-why-${notification.cuid}`}
              tabIndex={-1}
              className="relative z-10 flex flex-col gap-1 rounded-lg border border-border bg-well px-3 py-2 text-sm outline-none focus:outline-2 focus:outline-solid focus:outline-primary"
            >
              <p>{notificationReasonSentence(notification)}</p>
              {/* No setting turns off a line about a report (#1480), a storage (#1909), a question about a new owner (#1910) or an own replay (#1941) */}
              {!isAboutReport && !isAboutStorage && !isAboutOwner && !isAboutOwnReplay && (
                <Link
                  href={props.settingsHref}
                  className="w-fit rounded font-bold underline focus-visible:outline-2 focus-visible:outline-primary"
                >
                  {notificationSettingsLinkName(notification)}
                </Link>
              )}
            </div>
          )}
        </div>
        {/* Above the stretched link. aria-disabled and a guard, not `loading`: `busy` is true for the whole line (also for
          an action of the menu), and `loading` would show a spinner on a button that was not pressed */}
        <div className="relative z-10 flex w-full flex-wrap items-center justify-end gap-1 self-start @3xs:w-auto @3xs:shrink-0 @3xs:flex-col @3xs:items-end">
          {!isFollowing && (
            <Button
              variant="secondary"
              size="sm"
              aria-label={`Done: ${label}`}
              aria-disabled={busy || doneElsewhere || undefined}
              aria-busy={busy || undefined}
              onClick={() => {
                if (!busy && !doneElsewhere) {
                  props.onDone(notification);
                }
              }}
            >
              Done
            </Button>
          )}
          {canStopFollowing(notification) && (
            <Button
              variant="secondary"
              size="sm"
              wraps
              aria-label={`Stop following: ${label}`}
              aria-disabled={busy || undefined}
              aria-busy={busy || undefined}
              onClick={() => {
                if (!busy) {
                  props.onStopFollowing(notification);
                }
              }}
            >
              Stop following
            </Button>
          )}
          <DropdownMenu
            label={`More for: ${label}`}
            trigger={<FaEllipsis aria-hidden="true" className="size-4" />}
            triggerClassName="size-8 justify-center bg-overlay/10 hover:bg-overlay/15 focus-visible:outline-2 focus-visible:outline-primary"
          >
            {thread && notification.space && (
              <DropdownMenuItem>
                <button type="button" className={dropdownMenuItemClasses} onClick={() => props.onMuteThread(notification)}>
                  Mute this thread
                </button>
              </DropdownMenuItem>
            )}
            {notification.space && (
              <DropdownMenuItem>
                <button type="button" className={dropdownMenuItemClasses} onClick={() => props.onMuteSpace(notification)}>
                  Mute <span dir="auto">{notification.space.name}</span>
                </button>
              </DropdownMenuItem>
            )}
            <DropdownMenuItem>
              <button
                type="button"
                aria-expanded={whyOpen}
                aria-controls={`notification-why-${notification.cuid}`}
                className={dropdownMenuItemClasses}
                onClick={() => setWhyOpen((open) => !open)}
              >
                Why did I get this?
              </button>
            </DropdownMenuItem>
          </DropdownMenu>
        </div>
      </div>
    </li>
  );
}

import type { ReactNode } from 'react';
import { useMemo, useRef, useState } from 'react';
import { Link } from '@inertiajs/react';
import { FaBell, FaBellSlash, FaCheck, FaChevronDown, FaRegBell, FaRotateLeft } from 'react-icons/fa6';
import type { ApiResult, ThreadFollow } from '@knowii/common';
import { knowiiApiClient, USER_NOTIFICATIONS_URL } from '@knowii/common';
import { buttonClasses, cn, DropdownMenu, DropdownMenuItem, dropdownMenuItemClasses, sentence, useFocusAfterRender } from '@/Components/ui';
import type { ThreadRef } from './notification-thread';
import type { FollowSpace } from './thread-follow-words';
import { threadFollowState, threadFollowWords } from './thread-follow-words';

export interface ThreadFollowControlProps {
  communityCuid: string;
  space: FollowSpace;
  /**
   * What the page shows: a post, or a first-level chat message
   */
  kind: ThreadRef['kind'];
  cuid: string;
  /**
   * The member wrote the post: its comments come to them in any case. A chat thread has no such rule
   */
  isOwn?: boolean;
  /**
   * The state that came with the post or the message. Undefined while it is not known: the control keeps its room
   */
  follow: ThreadFollow | undefined;
  className?: string;
}

type Action = 'follow' | 'stop' | 'mute' | 'unmute';

function call(action: Action, communityCuid: string, spaceCuid: string, thread: ThreadRef): Promise<ApiResult<ThreadFollow>> {
  const threads = knowiiApiClient.threads;
  if (thread.kind === 'post') {
    const request = { follow: threads.followPost, stop: threads.stopPost, mute: threads.mutePost, unmute: threads.unmutePost }[action];
    return request(communityCuid, spaceCuid, thread.postCuid);
  }
  const request = { follow: threads.followMessage, stop: threads.stopMessage, mute: threads.muteMessage, unmute: threads.unmuteMessage }[
    action
  ];
  return request(communityCuid, spaceCuid, thread.messageCuid);
}

const isSame = (one: ThreadFollow | undefined, other: ThreadFollow | undefined) =>
  one?.state === other?.state && one?.reason === other?.reason;

/**
 * The notifications of a post or of a chat thread, in one control (#1584, design 2.2). "Follow", with "Mute" in the arrow
 * beside it, while the member does not follow it. Else one button that says the state, "Following" or "Muted", and opens the
 * other choices. One line beside it says what the member gets now. In a muted space, one line with the link to the level of the
 * space stands in its place. For a member of the community only: the caller does not
 * render it for a visitor or an outsider.
 *
 * The state comes with the post or the message: the control asks nothing. The buttons never use `disabled`: `aria-disabled`
 * and a guard. A change is announced in a status region, and the focus stays in the control; an error is an alert.
 */
export function ThreadFollowControl({
  communityCuid,
  space,
  kind,
  cuid,
  isOwn = false,
  follow: given,
  className,
}: ThreadFollowControlProps) {
  const [follow, setFollow] = useState(given);
  // The page gives a new state: another device changed it, or an own comment did
  const [known, setKnown] = useState(given);
  if (given !== undefined && !isSame(given, known)) {
    setKnown(given);
    setFollow(given);
  }
  const [busy, setBusy] = useState(false);
  const [failed, setFailed] = useState(false);
  const [announcement, setAnnouncement] = useState('');
  const busyRef = useRef(false);
  const root = useRef<HTMLDivElement>(null);
  const focusAfterRender = useFocusAfterRender();
  const thread = useMemo<ThreadRef>(() => (kind === 'post' ? { kind, postCuid: cuid } : { kind, messageCuid: cuid }), [kind, cuid]);
  const words = threadFollowWords(kind, isOwn);

  // A muted space gives nothing, also for a thread that the member follows and for a mention: no choice here changes that
  if (space.muted) {
    return (
      <div role="group" aria-label={words.group} className={cn('flex min-h-11 items-center md:min-h-8', className)}>
        <p className="text-xs text-muted">
          You muted this space, so you get nothing from it.{' '}
          <Link
            href={`${route(USER_NOTIFICATIONS_URL, {})}#notifications-space-${space.cuid}`}
            className="touch-target rounded text-secondary-text underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
          >
            {sentence`Notification settings for ${space.name}`}
          </Link>
        </p>
      </div>
    );
  }

  if (follow === undefined) {
    return <div className={cn('min-h-11 md:min-h-8', className)} />;
  }

  const run = async (action: Action) => {
    if (busyRef.current) {
      return;
    }
    busyRef.current = true;
    setBusy(true);
    setFailed(false);
    const result = await call(action, communityCuid, space.cuid, thread);
    busyRef.current = false;
    setBusy(false);
    if (!result.ok) {
      setFailed(true);
      return;
    }
    setFollow(result.data);
    setAnnouncement(threadFollowState(result.data));
    // The button of the choice can be gone: the focus goes to the first one of the control, unless the person moved on
    const active = document.activeElement;
    if (!active || active === document.body || root.current?.contains(active) || active.closest('[role="menu"]')) {
      focusAfterRender(() => root.current?.querySelector('button'));
    }
  };

  const entry = (action: Action, icon: ReactNode, { name, description }: { name: string; description: string }) => (
    <DropdownMenuItem key={action}>
      <button type="button" className={cn(dropdownMenuItemClasses, 'items-start')} onClick={() => void run(action)}>
        <span aria-hidden="true" className="mt-0.5 text-muted">
          {icon}
        </span>
        <span className="flex flex-col">
          <span className="font-bold">{name}</span>
          <span className="text-xs text-muted">{description}</span>
        </span>
      </button>
    </DropdownMenuItem>
  );
  const isMuted = follow.state === 'muted';
  const mute = entry('mute', <FaBellSlash />, words.mute);
  const busyProps = { 'aria-disabled': busy || undefined, 'aria-busy': busy || undefined };

  return (
    <div ref={root} role="group" aria-label={words.group} className={cn('flex flex-col gap-1', className)}>
      <div className="flex items-center gap-x-3">
        {follow.state === 'following' || isMuted ? (
          <DropdownMenu
            align="start"
            label={`${threadFollowState(follow)}. ${words.change}`}
            trigger={
              <>
                {isMuted ? (
                  <FaBellSlash aria-hidden="true" className="text-muted" />
                ) : (
                  <FaCheck aria-hidden="true" className="text-success" />
                )}
                {threadFollowState(follow)}
                <FaChevronDown aria-hidden="true" className="size-3 text-muted" />
              </>
            }
            triggerClassName="-ms-2 h-11 shrink-0 gap-2 rounded-lg px-2 text-sm font-bold hover:bg-overlay/10 focus-visible:outline-2 focus-visible:outline-primary md:h-8"
          >
            {isMuted ? entry('follow', <FaBell />, words.follow) : entry('stop', <FaRegBell />, words.stop)}
            {isMuted ? entry('unmute', <FaRotateLeft />, words.unmute) : mute}
          </DropdownMenu>
        ) : (
          <span className="flex shrink-0">
            <button
              type="button"
              {...busyProps}
              onClick={() => void run('follow')}
              className={cn(buttonClasses({ variant: 'secondary', size: 'sm' }), 'rounded-e-none max-md:h-11')}
            >
              <FaRegBell aria-hidden="true" />
              Follow
            </button>
            <DropdownMenu
              align="start"
              label={words.more}
              trigger={<FaChevronDown aria-hidden="true" className="size-3" />}
              triggerClassName="ms-px size-11 justify-center rounded-s-none rounded-e-lg bg-overlay/10 hover:bg-overlay/15 focus-visible:outline-2 focus-visible:outline-primary forced-colors:border md:size-8"
            >
              {mute}
            </DropdownMenu>
          </span>
        )}
        <span className="text-xs text-muted">{words.hint(follow)}</span>
      </div>
      <p role="status" aria-live="polite" className="sr-only">
        {announcement}
      </p>
      {failed && (
        <p role="alert" className="text-sm text-danger-text">
          Not saved. Retry.
        </p>
      )}
    </div>
  );
}

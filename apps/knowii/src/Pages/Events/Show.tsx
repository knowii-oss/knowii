import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import type {
  Comment,
  Community,
  EventPermissions,
  Pagination,
  Space,
  SpaceContentPayload,
  SpaceEvent,
  NavigationSpaceGroup,
  Program,
} from '@knowii/common';
import {
  COMMUNITY_URL,
  EVENT_EDIT_URL,
  EVENT_URL,
  formatShortStart,
  SPACE_TYPE_LABELS,
  SPACE_URL,
  toDate,
  useAppData,
  useSocket,
  useSocketHeardAgain,
  useTypedPage,
} from '@knowii/common';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import { CommentSection } from '@/Components/Comments/CommentSection';
import { AddToCalendar } from '@/Components/Events/AddToCalendar';
import { EventActions } from '@/Components/Events/EventActions';
import { EventAfter } from '@/Components/Events/EventAfter';
import { EventAnswer } from '@/Components/Events/EventAnswer';
import { EventHost } from '@/Components/Events/EventHost';
import { EventMeeting } from '@/Components/Events/EventMeeting';
import { EventStateLine } from '@/Components/Events/EventStateLine';
import { SessionChats } from '@/Components/Events/SessionChats';
import { EventWhen } from '@/Components/Events/EventWhen';
import { EVENT_WORDS } from '@/Components/Events/event-words';
import { useNow } from '@/Components/Events/event-state';
import { followSpaceOf } from '@/Components/Notifications/thread-follow-words';
import type { InProgram } from '@/Components/Programs/InProgramLine';
import { InProgramLine } from '@/Components/Programs/InProgramLine';
import { programCrumb } from '@/Components/Programs/program-crumb';
import { StepEnd } from '@/Components/Programs/StepEnd';
import { useProgramBeside } from '@/Components/Programs/use-program-beside';
import { WithProgram } from '@/Components/Programs/WithProgram';
import { isInLiveRoom, isRoomFirst } from '@/Components/Rooms/live-room';
import { LiveRoom } from '@/Components/Rooms/LiveRoom';
import type { RoomNow } from '@/Components/Rooms/EventRoom';
import { CommunityShell } from '@/Components/Spaces/CommunityShell';
import { readersOf } from '@/Components/Spaces/readers';
import { answersOfReload } from '@/Components/Spaces/refused-reload';
import { SHELL_RELOAD_GAP_MS, useSpacedRun } from '@/Components/Spaces/use-spaced-run';
import type { BreadcrumbItem } from '@/Components/ui';
import { CoverImage, ErrorBoundary, MarkdownContent } from '@/Components/ui';

/**
 * A load of the props that runs: of the whole page or of the event alone, with the function that cancels it
 */
interface RunningLoad {
  wholePage: boolean;
  cancel: () => void;
}

interface Props {
  // WARNING: aligned with EventController::show
  community: Community;
  space: Space;
  spaceGroups: NavigationSpaceGroup[];
  // With its description. The server cut the meeting address and the place for a reader who may not see them
  event: SpaceEvent;
  // The comments of the event (#1516), for every reader of the event
  comments: Comment[];
  // The first page of the comments (ADR 0073)
  commentsPagination: Pagination;
  permissions: EventPermissions;
  // The person who reads the rule that a delete names (#1394): another host, or the author of the open case that the delete
  // decides. Null: the delete names no rule, or the reader may not delete the event
  deleteReaderName: string | null;
  // The program that the reader follows from step to step (#1865), when the address has it; null without one
  program: Program | null;
  // The program that the reader follows and that has this event as a step, when the address has no program
  inProgram: InProgram | null;
}

/**
 * The page of an event of an events space (#1514, #1515, ADR 0053, design 6.2). In this order: the title (the only h1),
 * the state as text, the cover, the date in the zone of the reader, "Add to calendar" for a member until the end (#1515), the host,
 * the answer of the reader, where it happens, the description, the replay and the notes after the event (#1516), and
 * after the article the comments (#1516). A published replay and the notes stand directly after the date (#1937). A visitor and
 * a person who is not a member read it in a public space, without the meeting address: the server cuts it. A visitor
 * reads the comments with the prompt to sign in. The live room of the event (#1933) stands where the meeting is, and from one hour
 * before the start directly after the date.
 *
 * Live (never for a visitor): when the space channel says that this event was published, changed or went away, the
 * page loads again, and the server decides what the reader then sees. The changes that the reader makes here load the
 * page themselves. When the places of the event changed (`space.event.answers.changed`), and after each answer of the
 * reader, the page gets the event alone again: the places, the answer and the meeting address are the ones of the server.
 * A change of a replay that is not published comes to the people who run the event only, on their own channel.
 * After a lost connection the page loads again too: the changes of that time did not come.
 *
 * One load at a time: every load of this page brings the event, and two loads can land in the other order. A new load
 * cancels the one that runs, a save of the answer cancels it too, and no load starts while a save runs: the load after
 * the save brings what the server then holds. An older event never lands after a newer one.
 */
export default function EventPage({
  community,
  space,
  spaceGroups,
  event,
  comments,
  commentsPagination,
  permissions,
  deleteReaderName,
  program,
  inProgram,
}: Props) {
  const beside = useProgramBeside(community, program, { type: 'event', cuid: event.cuid });
  const user = useTypedPage().props.auth.user;
  const { showToast } = useAppData();
  const now = useNow();
  const isMember = community.is_member === true;
  const spaceChannel = useMemo(
    () => ({ type: 'space' as const, communityCuid: community.cuid, spaceCuid: space.cuid }),
    [community.cuid, space.cuid],
  );

  // The load that runs, with the function of Inertia that cancels it. Inertia gives the function before `router.reload`
  // returns, and it does nothing once the answer of the server arrived: that answer lands in its turn
  const running = useRef<RunningLoad | null>(null);
  // A load of the whole page was cancelled, or was asked for while a save ran: the next load is of the whole page
  const wholePageOwed = useRef(false);
  // A save of the answer of the reader runs: it loads the event when it ends
  const savingAnswer = useRef(false);

  const cancelLoad = useCallback(() => {
    const load = running.current;
    if (load === null) {
      return;
    }
    running.current = null;
    wholePageOwed.current ||= load.wholePage;
    load.cancel();
  }, []);

  const load = useCallback(
    (wholePage: boolean) => {
      if (savingAnswer.current) {
        // The load after the save is enough: one load, not two
        wholePageOwed.current ||= wholePage;
        return;
      }
      cancelLoad();
      const all = wholePage || wholePageOwed.current;
      const started: RunningLoad = { wholePage: all, cancel: () => undefined };
      running.current = started;
      const answers = answersOfReload(community.slug, showToast);
      router.reload({
        ...(all ? {} : { only: ['event'] }),
        // The event can be gone, or closed to the reader: the page is left with one message, as by the reloads of the shell
        ...answers,
        onCancelToken: (token) => {
          started.cancel = token.cancel;
        },
        onSuccess: () => {
          answers.onSuccess();
          if (all) {
            wholePageOwed.current = false;
          }
        },
        // Also after a cancel: only the load that still runs leaves the place
        onFinish: () => {
          if (running.current === started) {
            running.current = null;
          }
        },
      });
    },
    [cancelLoad, community.slug, showToast],
  );
  // The event alone, without the other props of the page: after an answer, and when the places changed
  const reloadEvent = useCallback(() => load(false), [load]);
  // Every prop: the server decides what the reader then sees
  const reloadPage = useCallback(() => load(true), [load]);

  // At the planned end, the page speaks of the replay: our server says then whether one comes, and an open page is from before (#1939)
  const isOver = toDate(event.ends_at) <= now;
  const wasOver = useRef(isOver);
  useEffect(() => {
    if (isOver && !wasOver.current && user) {
      reloadEvent();
    }
    wasOver.current = isOver;
  }, [isOver, reloadEvent, user]);

  useSocket({
    channel: spaceChannel,
    // A visitor gets a static page: no connection (#1387, ADR 0044 point 13)
    enabled: !!user,
    // `created` too: it says that a draft was published, and an admin can have the page of that draft open.
    // `answers.changed` (#1515): the places of an event with a limit changed. It names no member
    event: ['space.event.created', 'space.event.updated', 'space.event.deleted', 'space.event.answers.changed'],
    callback: (name, payload) => {
      const { event_cuid: eventCuid } = payload as SpaceContentPayload;
      if (eventCuid !== event.cuid) {
        return;
      }
      if (name === 'space.event.answers.changed') {
        // Only the event: the dialog "Answers", the focus, the status and the alert of the answer group stay. While the
        // answer of the reader is saved, the load after that save is enough
        reloadEvent();
        return;
      }
      // The own changes of the reader already load the page, or leave it (a delete): their events do not come back to
      // this page
      reloadPage();
    },
  });

  // A replay that is not published changed: the space hears nothing. The people who run the event hear it on their own channel, and whoever
  // went out of a film that is gone
  const userChannel = useMemo(() => ({ type: 'user' as const, userCuid: user?.cuid ?? '' }), [user?.cuid]);
  useSocket({
    channel: userChannel,
    enabled: !!user,
    event: 'event.replay.changed',
    callback: (_name, payload) => {
      if (payload.event_cuid === event.cuid) {
        reloadPage();
      }
    },
  });

  const reloadAfterDrop = useSpacedRun(
    useCallback(
      (done: () => void) => {
        reloadPage();
        done();
      },
      [reloadPage],
    ),
    SHELL_RELOAD_GAP_MS,
  );
  useSocketHeardAgain(spaceChannel, reloadAfterDrop, !!user);

  const spaceUrl = route(SPACE_URL, { communitySlug: community.slug, spaceSlug: space.slug });
  const breadcrumbItems: BreadcrumbItem[] = [
    {
      label: community.name,
      href: route(COMMUNITY_URL, { communitySlug: community.slug }),
    },
    beside
      ? programCrumb(community, beside.program)
      : {
          label: space.name,
          href: spaceUrl,
          icon: <span aria-hidden="true">{space.emoji || SPACE_TYPE_LABELS[space.type].emoji}</span>,
        },
    { label: event.title },
  ];

  // After the event (#1516): the replay, the notes, and the link of the host to the form. A published replay is what people come for,
  // so it stands before the details of a session that is over (design 6.2 point 2). The key keeps the film and the focus when the
  // section moves
  const isReplayFirst = event.replay?.state === 'published';
  const after = (
    <EventAfter
      key="after"
      communityCuid={community.cuid}
      spaceCuid={space.cuid}
      onChanged={reloadPage}
      event={event}
      canUpdate={permissions.canUpdate}
      editHref={`${route(EVENT_EDIT_URL, { communitySlug: community.slug, spaceSlug: space.slug, eventSlug: event.slug })}#event-after`}
      isFirst={isReplayFirst}
      now={now}
    />
  );

  // The key keeps the session of the reader when the block moves
  const [roomNow, setRoomNow] = useState<RoomNow | null>(null);
  const lastNow = useRef<RoomNow | null>(null);
  const hearRoom = useCallback(
    (next: RoomNow) => {
      const before = lastNow.current;
      lastNow.current = next;
      setRoomNow(next);
      // The session is over, or this person went out: the chat of the page has other messages now
      if ((before?.isIn && !next.isIn) || (before?.isOpen && !next.isOpen)) {
        reloadEvent();
      }
    },
    [reloadEvent],
  );
  const [chatAsks, setChatAsks] = useState(0);
  const chatIds = { communityCuid: community.cuid, spaceCuid: space.cuid, eventCuid: event.cuid, communitySlug: community.slug };
  const room = isMember && (
    <LiveRoom
      key="room"
      event={event}
      ids={[community.cuid, space.cuid, event.cuid]}
      now={now}
      onNow={hearRoom}
      chatCount={event.chat_count ?? 0}
      onReadChat={() => setChatAsks((count) => count + 1)}
    />
  );
  // The block asks for the room again and again, so its answer is newer than the one of the page
  const stated = roomNow?.isHappening === undefined ? event : { ...event, is_happening: roomNow.isHappening };
  const isRoomBeforeDetails = isRoomFirst(event, now);

  return (
    <AppLayout
      browserPageTitle={`${event.title}, ${formatShortStart(event.starts_at, user?.time_zone)} - ${space.name} - ${community.name}`}
      breadcrumbItems={breadcrumbItems}
      breadcrumbHome={breadcrumbHome()}
      titleInContent
    >
      <CommunityShell
        community={community}
        spaceGroups={spaceGroups}
        activeSpaceCuid={space.cuid}
        contentWidth={beside ? 'wide' : 'readable'}
      >
        <WithProgram community={community} beside={beside}>
          {(bar) => (
            <>
              <article aria-labelledby="event-title" className="flex flex-col gap-6 pb-6">
                <header className="flex flex-col gap-3">
                  <h1
                    dir="auto"
                    id="event-title"
                    // It takes the focus when the section of the replay went away with the focus in it (EventAfter)
                    tabIndex={-1}
                    className="scroll-mt-24 rounded-sm focus-visible:outline-2 focus-visible:outline-primary text-2xl leading-7 font-extrabold tracking-tight wrap-anywhere sm:text-3xl sm:leading-9"
                  >
                    {event.title}
                  </h1>
                  <EventStateLine event={stated} now={now} />
                  <EventActions
                    community={community}
                    space={space}
                    event={event}
                    permissions={permissions}
                    deleteReaderName={deleteReaderName}
                    now={now}
                    onChanged={reloadPage}
                  />
                  {!beside && inProgram && (
                    <InProgramLine
                      inProgram={inProgram}
                      href={route(EVENT_URL, {
                        communitySlug: community.slug,
                        spaceSlug: space.slug,
                        eventSlug: event.slug,
                        program: inProgram.slug,
                      })}
                    />
                  )}
                </header>
                {bar}

                {/* An empty description marks a decoration: screen readers skip the picture */}
                {event.cover && <CoverImage src={event.cover.url} alt={event.cover_alt ?? ''} loading="eager" />}

                <EventWhen start={event.starts_at} end={event.ends_at} timeZone={event.time_zone} />

                {isReplayFirst && after}
                {isRoomBeforeDetails && room}

                {/* The calendar file (#1515): for a member, never for a draft nor after the end. Its name is its words: the title is the heading */}
                <AddToCalendar communityCuid={community.cuid} spaceCuid={space.cuid} event={event} isMember={isMember} now={now} />

                <EventHost host={event.host} createdBy={event.created_by} communitySlug={community.slug} />

                <EventAnswer
                  community={community}
                  space={space}
                  isSpaceMuted={followSpaceOf(space, spaceGroups).muted}
                  canManageReplay={permissions.canUpdate}
                  event={event}
                  isMember={isMember}
                  now={now}
                  onSaving={(saving) => {
                    savingAnswer.current = saving;
                    if (saving) {
                      // A load that started before the save holds the answer of before it
                      cancelLoad();
                    }
                  }}
                  onSaved={reloadEvent}
                  onGone={reloadPage}
                />

                {!isRoomBeforeDetails && room}
                <EventMeeting event={event} isMember={isMember} now={now} hasRoomBlock={isMember && isInLiveRoom(event)} />

                {event.body_html && (
                  <section aria-labelledby="event-description-title" className="flex flex-col gap-2">
                    <h2 id="event-description-title" className="sr-only">
                      {EVENT_WORDS.fieldDescription}
                    </h2>
                    <ErrorBoundary variant="block" label="the description of this event">
                      <MarkdownContent html={event.body_html} />
                    </ErrorBoundary>
                  </section>
                )}

                {!isReplayFirst && after}
                {beside && <StepEnd community={community} spaceGroups={spaceGroups} beside={beside} />}
              </article>

              {/* The comments come last, after the article (design 6.2 point 2), with their own live updates. A draft takes
            no comments and never holds one: no section */}
              {event.state !== 'draft' && (
                <CommentSection
                  community={community}
                  subject={{ communityCuid: community.cuid, spaceCuid: space.cuid, eventCuid: event.cuid }}
                  initialComments={comments}
                  initialPagination={commentsPagination}
                  currentUserCuid={user?.cuid ?? null}
                  canComment={permissions.canComment}
                  readers={readersOf(community, space)}
                  canModerate={permissions.canModerate}
                />
              )}
              {user && (
                <SessionChats
                  ids={chatIds}
                  meCuid={user.cuid}
                  count={event.chat_count ?? 0}
                  isInRoom={roomNow?.isIn === true}
                  asks={chatAsks}
                />
              )}
            </>
          )}
        </WithProgram>
      </CommunityShell>
    </AppLayout>
  );
}

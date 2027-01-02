import { useEffect, useRef } from 'react';
import { atNextAnswerForPageAccount, onAccountOfNow } from '../api/page-account';
import { HttpStatus } from '../types/http-status.intf';
import type { NotificationsChangedPayload } from '../types/notification.schema';
import type { Identifiable } from '../types/identifiable.schema';

const COMMUNITY_CHANNEL_PARAM_COMMUNITY_CUID = '{communityCuid}';
const COMMUNITY_CHANNEL = `community.${COMMUNITY_CHANNEL_PARAM_COMMUNITY_CUID}`;
// WARNING: aligned with WS_CHANNEL_COMMUNITY_SPACE (Constants.php)
const SPACE_CHANNEL_PARAM_COMMUNITY_CUID = '{communityCuid}';
const SPACE_CHANNEL_PARAM_SPACE_CUID = '{spaceCuid}';
const SPACE_CHANNEL = `community.${SPACE_CHANNEL_PARAM_COMMUNITY_CUID}.space.${SPACE_CHANNEL_PARAM_SPACE_CUID}`;

// Direct messages (#1186). WARNING: aligned with WS_CHANNEL_CONVERSATION and WS_CHANNEL_USER (Constants.php)
const CONVERSATION_CHANNEL_PARAM = '{conversationCuid}';
const CONVERSATION_CHANNEL = `conversation.${CONVERSATION_CHANNEL_PARAM}`;
const USER_CHANNEL_PARAM = '{userCuid}';
const USER_CHANNEL = `user.${USER_CHANNEL_PARAM}`;

// The chat of one session of a live event (#1935). WARNING: aligned with WS_CHANNEL_SESSION_CHAT (Constants.php)
const SESSION_CHANNEL_PARAM_COMMUNITY_CUID = '{communityCuid}';
const SESSION_CHANNEL_PARAM_EVENT_CUID = '{eventCuid}';
const SESSION_CHANNEL_PARAM_SESSION_CUID = '{sessionCuid}';
const SESSION_CHANNEL = `community.${SESSION_CHANNEL_PARAM_COMMUNITY_CUID}.event.${SESSION_CHANNEL_PARAM_EVENT_CUID}.session.${SESSION_CHANNEL_PARAM_SESSION_CUID}`;
// The live room of an event (#1932). WARNING: aligned with WS_CHANNEL_EVENT_ROOM (Constants.php)
const ROOM_CHANNEL = `community.${SESSION_CHANNEL_PARAM_COMMUNITY_CUID}.event.${SESSION_CHANNEL_PARAM_EVENT_CUID}.room`;

// Define the channel types
type Channel =
  | { type: 'community'; communityCuid: string }
  | { type: 'space'; communityCuid: string; spaceCuid: string }
  // The messages of one conversation (#1186)
  | { type: 'conversation'; conversationCuid: string }
  // The chat of the open session of an event, for the people who have a place in it (#1935)
  | { type: 'session'; communityCuid: string; eventCuid: string; sessionCuid: string }
  // The end of the live room of an event, for the people who may know of it (#1932)
  | { type: 'room'; communityCuid: string; eventCuid: string }
  // The conversations of the current member, in every community (#1186)
  | { type: 'user'; userCuid: string };

// Define the event types
// WARNING: those MUST match the names defined using broadcastAs on the back-end event classes
// A live update carries identifiers only (ADR 0009): the page loads what it shows through the API or Inertia
const CommunityEvents = {
  CREATED: 'community.created',
  UPDATED: 'community.updated',
  DELETED: 'community.deleted',
} as const;

const ResourceEvents = {
  CREATED: 'community.resource.created',
  UPDATED: 'community.resource.updated',
  DELETED: 'community.resource.deleted',
} as const;

// The resources of a resources space: the page loads the resource through the API. WARNING: aligned with CommunityResourceEvent.php
export interface ResourcePayload {
  community_cuid: string;
  space_cuid: string;
  resource_cuid: string;
}

// The navigation of the community changed: reload it (the payload only names the community)
const SpaceTreeEvents = {
  CHANGED: 'community.space_tree.changed',
} as const;

type SpaceTreeEvent = (typeof SpaceTreeEvents)[keyof typeof SpaceTreeEvents];

// The programs that the members see changed (#1862): load them again (the payload only names the community). WARNING: aligned
// with ProgramsChanged.php
type ProgramEvent = 'community.programs.changed';

// The members or the invitations of the community changed (#1242): load them again (the payload only names the community)
type MemberEvent = 'community.members.changed';

// The access groups of the community changed (#1241): load them again (the payload only names the community)
type AccessGroupEvent = 'community.access_groups.changed';

// Posts, comments and reactions of a space changed (#1180): identifiers only, the page loads the item through the API.
// WARNING: aligned with SpaceContentChanged.php
export const SPACE_CONTENT_EVENTS = [
  'space.post.created',
  'space.post.updated',
  'space.post.deleted',
  'space.comment.created',
  'space.comment.updated',
  'space.comment.deleted',
  'space.reactions.changed',
  // Pages of page spaces (#1179)
  'space.page.created',
  'space.page.updated',
  'space.page.deleted',
  'space.pages.reordered',
  // Messages of chat spaces (#1185)
  'space.message.created',
  'space.message.updated',
  'space.message.deleted',
  // Events of events spaces (#1513): a change of state is an update
  'space.event.created',
  'space.event.updated',
  'space.event.deleted',
  // The number of Yes answers of an event with a limit of places changed (#1515): the event only, never a member
  'space.event.answers.changed',
] as const;
export type SpaceContentEvent = (typeof SPACE_CONTENT_EVENTS)[number];

// Direct messages (#1186): identifiers only, the page loads the message through the API. WARNING: aligned with ConversationChanged.php
export const CONVERSATION_EVENTS = [
  'conversation.message.created',
  'conversation.message.updated',
  'conversation.message.deleted',
  'conversation.reactions.changed',
] as const;
export type ConversationEvent = (typeof CONVERSATION_EVENTS)[number];

// The chat of a live session (#1935): identifiers only, the page loads the message through the API. WARNING: aligned with SessionChatChanged.php
export const SESSION_CHAT_EVENTS = [
  'session.message.created',
  'session.message.updated',
  'session.message.deleted',
  'session.reactions.changed',
] as const;
export type SessionChatEvent = (typeof SESSION_CHAT_EVENTS)[number];

// The live room of an event closed (#1932). WARNING: aligned with RoomEnded.php
export const EVENT_ROOM_EVENTS = ['room.ended'] as const;
export type EventRoomEvent = (typeof EVENT_ROOM_EVENTS)[number];

export interface SessionChatPayload {
  event_cuid: string;
  message_cuid: string;
  // The first message of the thread of a reply
  parent_cuid: string | null;
}

// Identifiers only: never the person who made the change
export interface ConversationPayload {
  conversation_cuid: string;
  message_cuid: string;
}

export interface SpaceContentPayload {
  space_cuid: string;
  post_cuid?: string | null;
  resource_cuid?: string | null;
  comment_cuid?: string | null;
  page_cuid?: string | null;
  event_cuid?: string | null;
  message_cuid?: string | null;
  // The first message of the thread of a reply (#1185)
  parent_cuid?: string | null;
}

// The notifications of the member changed (#1484): identifiers only, the bell loads the count through the API.
// WARNING: aligned with NotificationsChanged.php
export const NOTIFICATION_EVENTS = ['notifications.changed'] as const;
export type NotificationEvent = (typeof NOTIFICATION_EVENTS)[number];

// An import of invitations from a file moved on (#1390): identifiers only, the page loads the import through the API.
// WARNING: aligned with InvitationImportChanged.php
export const INVITATION_IMPORT_EVENTS = ['invitation_imports.changed'] as const;
export type InvitationImportEvent = (typeof INVITATION_IMPORT_EVENTS)[number];

export interface InvitationImportChangedPayload {
  community_cuid: string;
  import_cuid: string;
}

// The queue of the team of a community changed (#1394): identifiers only, the count and the open list load through the
// API. WARNING: aligned with ModerationCasesChanged.php
export const MODERATION_CASE_EVENTS = ['moderation_cases.changed'] as const;
export type ModerationCaseEvent = (typeof MODERATION_CASE_EVENTS)[number];

export interface ModerationCasesChangedPayload {
  community_cuid: string;
}

// The replay of an event changed, and the members do not see it (#1936): only the people who run the event hear it, each on their own
// channel. Identifiers only, the page of the event loads again. WARNING: aligned with ReplayChanged.php
export const REPLAY_EVENTS = ['event.replay.changed'] as const;
export type ReplayEvent = (typeof REPLAY_EVENTS)[number];

export interface ReplayChangedPayload {
  community_cuid: string;
  event_cuid: string;
}

// The small groups of a live session changed (#2048): the people who are in the session hear it, each on their own channel. Identifiers only,
// the page of the room reads it again. WARNING: aligned with RoomGroupsChanged.php
export const ROOM_GROUPS_EVENTS = ['session.groups.changed'] as const;
export type RoomGroupsEvent = (typeof ROOM_GROUPS_EVENTS)[number];

// The question about a new owner of a community came, got its answer or ended (#1910): each of its two people hears it on their own channel.
// Identifiers only. WARNING: aligned with OwnershipOfferChanged.php
export const OWNERSHIP_OFFER_EVENTS = ['ownership_offer.changed'] as const;
export type OwnershipOfferEvent = (typeof OWNERSHIP_OFFER_EVENTS)[number];

export interface OwnershipOfferChangedPayload {
  community_cuid: string;
}

// A cohort that only its own people know of changed (#2063): each of them hears it on their own channel. Identifiers only, the page reads the
// cohort again. An open cohort with the entry by the door sends 'community.programs.changed'. WARNING: aligned with CohortChanged.php
export const COHORT_EVENTS = ['cohort.changed'] as const;
export type CohortEvent = (typeof COHORT_EVENTS)[number];

export interface CohortChangedPayload {
  community_cuid: string;
  program_cuid: string;
  cohort_cuid: string;
}

type CommunityEvent = (typeof CommunityEvents)[keyof typeof CommunityEvents];
type ResourceEvent = (typeof ResourceEvents)[keyof typeof ResourceEvents];

type CommunityChannelEvent =
  Exclude<CommunityEvent, typeof CommunityEvents.CREATED> | SpaceTreeEvent | ProgramEvent | MemberEvent | AccessGroupEvent;
// The resources of a resources space go to the channel of the space only (ADR 0015)
type SpaceChannelEvent = ResourceEvent | SpaceContentEvent;

type AllEvents =
  | CommunityChannelEvent
  | SpaceChannelEvent
  | ConversationEvent
  | SessionChatEvent
  | EventRoomEvent
  | NotificationEvent
  | InvitationImportEvent
  | ModerationCaseEvent
  | ReplayEvent
  | RoomGroupsEvent
  | OwnershipOfferEvent;

// Map events to their payload types
type EventPayloadMap = {
  // The cuid of the community
  [K in CommunityEvent]: Identifiable;
} & {
  [K in ResourceEvent]: ResourcePayload;
} & {
  [K in SpaceTreeEvent]: { community_cuid: string };
} & {
  [K in ProgramEvent]: { community_cuid: string };
} & {
  [K in MemberEvent]: { community_cuid: string };
} & {
  [K in AccessGroupEvent]: { community_cuid: string };
} & {
  [K in SpaceContentEvent]: SpaceContentPayload;
} & {
  [K in ConversationEvent]: ConversationPayload;
} & {
  [K in SessionChatEvent]: SessionChatPayload;
} & {
  [K in EventRoomEvent]: { event_cuid: string };
} & {
  [K in NotificationEvent]: NotificationsChangedPayload;
} & {
  [K in InvitationImportEvent]: InvitationImportChangedPayload;
} & {
  [K in ModerationCaseEvent]: ModerationCasesChangedPayload;
} & {
  [K in ReplayEvent | RoomGroupsEvent]: ReplayChangedPayload;
} & {
  [K in OwnershipOfferEvent]: OwnershipOfferChangedPayload;
} & {
  [K in CohortEvent]: CohortChangedPayload;
};

// Define the hook options with improved type safety
type ChannelEvent<ChannelType extends Channel> = ChannelType['type'] extends 'community'
  ? CommunityChannelEvent
  : ChannelType['type'] extends 'space'
    ? SpaceChannelEvent
    : ChannelType['type'] extends 'user'
      ? | ConversationEvent
        | NotificationEvent
        | InvitationImportEvent
        | ModerationCaseEvent
        | ReplayEvent
        | RoomGroupsEvent
        | OwnershipOfferEvent
        | CohortEvent
      : ChannelType['type'] extends 'session'
        ? SessionChatEvent
        : ChannelType['type'] extends 'room'
          ? EventRoomEvent
          : ConversationEvent;

type UseSocketOptions<ChannelType extends Channel, EventType extends ChannelEvent<ChannelType>> = {
  channel: ChannelType;
  event: EventType | EventType[] | 'all';
  callback: (event: EventType, payload: EventPayloadMap[EventType]) => void;
  /**
   * false: no subscription, so no connection (#1387). A visitor reads the public spaces without an account: the pages are
   * static for them, and every channel is private anyway. Default: true
   */
  enabled?: boolean;
};

// Helper function to get the channel string
const getChannelString = (channel: Channel): string => {
  switch (channel.type) {
    case 'community':
      return COMMUNITY_CHANNEL.replace(COMMUNITY_CHANNEL_PARAM_COMMUNITY_CUID, channel.communityCuid);
    case 'space':
      return SPACE_CHANNEL.replace(SPACE_CHANNEL_PARAM_COMMUNITY_CUID, channel.communityCuid).replace(
        SPACE_CHANNEL_PARAM_SPACE_CUID,
        channel.spaceCuid,
      );
    case 'conversation':
      return CONVERSATION_CHANNEL.replace(CONVERSATION_CHANNEL_PARAM, channel.conversationCuid);
    case 'session':
      return SESSION_CHANNEL.replace(SESSION_CHANNEL_PARAM_COMMUNITY_CUID, channel.communityCuid)
        .replace(SESSION_CHANNEL_PARAM_EVENT_CUID, channel.eventCuid)
        .replace(SESSION_CHANNEL_PARAM_SESSION_CUID, channel.sessionCuid);
    case 'room':
      return ROOM_CHANNEL.replace(SESSION_CHANNEL_PARAM_COMMUNITY_CUID, channel.communityCuid).replace(
        SESSION_CHANNEL_PARAM_EVENT_CUID,
        channel.eventCuid,
      );
    case 'user':
      return USER_CHANNEL.replace(USER_CHANNEL_PARAM, channel.userCuid);
  }
};

// Get all events for a channel type
const getAllEventsForChannelType = (channelType: Channel['type']): AllEvents[] => {
  if (channelType === 'community') {
    return [...Object.values(CommunityEvents).filter((event) => event !== CommunityEvents.CREATED), ...Object.values(SpaceTreeEvents)];
  }

  if (channelType === 'user') {
    return [
      ...CONVERSATION_EVENTS,
      ...NOTIFICATION_EVENTS,
      ...INVITATION_IMPORT_EVENTS,
      ...MODERATION_CASE_EVENTS,
      ...REPLAY_EVENTS,
      ...ROOM_GROUPS_EVENTS,
    ];
  }

  if (channelType === 'conversation') {
    return [...CONVERSATION_EVENTS];
  }

  if (channelType === 'session') {
    return [...SESSION_CHAT_EVENTS];
  }

  if (channelType === 'room') {
    return [...EVENT_ROOM_EVENTS];
  }

  return [...Object.values(ResourceEvents), ...SPACE_CONTENT_EVENTS];
};

// Number of hooks using each channel: the channel is left when the last one unmounts
const channelUsers = new Map<string, number>();

// The callbacks of useSocketRefused, by channel name (without the prefix "private-")
const refusedCallbacks = new Map<string, Set<() => void>>();
// The callbacks of useSocketHeardAgain, by channel name
const answeredCallbacks = new Map<string, Set<() => void>>();

/**
 * Adds the callback to those of the channel. The returned function removes it
 */
const addChannelCallback = (callbacks: Map<string, Set<() => void>>, channel: string, callback: () => void): (() => void) => {
  const ofChannel = callbacks.get(channel) ?? new Set<() => void>();
  ofChannel.add(callback);
  callbacks.set(channel, ofChannel);
  return () => {
    ofChannel.delete(callback);
    if (ofChannel.size === 0 && callbacks.get(channel) === ofChannel) {
      callbacks.delete(channel);
    }
  };
};

// The connections that were up once in this document: a connection that is down before that is only starting
const startedConnections = new WeakSet<object>();

/**
 * The status of the answer to the authorization of a channel
 */
const statusOf = (failure: unknown): unknown =>
  typeof failure === 'object' && failure !== null && 'status' in failure ? failure.status : undefined;

/**
 * Asks again for each channel that has no subscription, also for the presence of the person, and not for one that the page left. Without a
 * connection Pusher asks for none of them now, and for all of them when it is back
 */
const subscribeAgain = (): void => {
  const { pusher } = window.Echo.connector;
  pusher
    .allChannels()
    .filter((channel) => !channel.subscribed && !channel.subscriptionCancelled)
    .forEach((channel) => pusher.subscribe(channel.name));
};

const connectAgain = (): void => window.Echo.connector.pusher.connect();

/**
 * Counts one more user of the channel. The first user binds the answers of the server to its subscription (heard, refused)
 * on the channel object of Echo: one binding per channel object, which lives until the channel is left
 */
const retainChannel = (channel: string, echoChannel: ReturnType<typeof window.Echo.private>): void => {
  const users = channelUsers.get(channel) ?? 0;
  channelUsers.set(channel, users + 1);
  if (users === 0) {
    echoChannel.error((failure: unknown) => {
      const status = statusOf(failure);
      if (status === HttpStatus.FORBIDDEN) {
        refusedCallbacks.get(channel)?.forEach((callback) => callback());
      } else if (status === HttpStatus.UNAUTHORIZED) {
        // The browser has another sign-in than this page, or none (ADR 0107). The page hears its channels again, and reads what it missed,
        // when its account is signed in again
        atNextAnswerForPageAccount(subscribeAgain);
      } else {
        // Nothing says that the access ended: the page can still read what it shows
        answeredCallbacks.get(channel)?.forEach((callback) => callback());
      }
    });
    echoChannel.subscribed(() => answeredCallbacks.get(channel)?.forEach((callback) => callback()));
  }
};

const releaseChannel = (channel: string): void => {
  const remaining = (channelUsers.get(channel) ?? 1) - 1;
  if (remaining <= 0) {
    channelUsers.delete(channel);
    window.Echo.leaveChannel(`private-${channel}`);
  } else {
    channelUsers.set(channel, remaining);
  }
};

export const useSocket = <ChannelType extends Channel, EventType extends ChannelEvent<ChannelType>>(
  options: UseSocketOptions<ChannelType, EventType>,
) => {
  // Depend on the channel name, not on the object: callers often pass a new object at each render
  const channelString = getChannelString(options.channel);
  const channelType = options.channel.type;
  const eventKey = Array.isArray(options.event) ? options.event.join(',') : options.event;
  const enabled = options.enabled !== false;
  const callbackRef = useRef(options.callback);
  callbackRef.current = options.callback;

  useEffect(() => {
    if (!enabled) {
      return;
    }
    const echo = window.Echo.private(channelString);
    retainChannel(channelString, echo);

    const events: AllEvents[] =
      eventKey === 'all' ? getAllEventsForChannelType(channelType) : (eventKey.split(',').filter((event) => event !== '') as AllEvents[]);

    const handlers = events.map((event) => {
      const handler = (payload: EventPayloadMap[typeof event]) => {
        callbackRef.current(event as EventType, payload as EventPayloadMap[EventType]);
      };
      echo.listen(`.${event}`, handler);
      return { event, handler };
    });

    return () => {
      // Remove only our listeners: other components can listen on the same channel
      handlers.forEach(({ event, handler }) => echo.stopListening(`.${event}`, handler));
      releaseChannel(channelString);
    };
  }, [channelString, eventKey, channelType, enabled]);
};

/**
 * The page of a signed-in account joins the presence channel of the account (`presence-user.{cuid}`, ADR 0075), also when
 * the member hides the online status: the WebSocket server then knows the connection by its account, and ends it when the
 * access of the account ends or shrinks. The page connects again by itself, and each channel asks its rule again. Nobody
 * else joins this channel, and it tells nobody anything. Echo joins a channel once: the next page of the same account keeps
 * it, and it is never left while the page lives.
 *
 * A page that belongs to another account than the one of now (ADR 0107) closes the connection: it hears nothing, and its
 * account is not there. The connection comes back with the account, as after a drop.
 */
export const useAccountConnection = (userCuid: string) => {
  useEffect(() => {
    if (userCuid === '') {
      return undefined;
    }
    const channel = USER_CHANNEL.replace(USER_CHANNEL_PARAM, userCuid);
    window.Echo.join(channel);
    const { pusher } = window.Echo.connector;
    // The page before this one can have closed the connection, or kept the channel without an answer. Else these two do nothing
    pusher.connect();
    pusher.subscribe(`presence-${channel}`);
    return onAccountOfNow((now) => {
      if (now !== undefined) {
        pusher.disconnect();
        atNextAnswerForPageAccount(connectAgain);
      }
    });
  }, [userCuid]);
};

/**
 * Call back each time the connection to the server starts: the first one of the document, and each one after a drop, also
 * when the component mounted during the drop. The caller does what it cannot know from the events it missed.
 */
export const useSocketConnected = (callback: () => void) => {
  const callbackRef = useRef(callback);
  callbackRef.current = callback;

  useEffect(() => {
    const connection = window.Echo.connector.pusher.connection;
    const handler = (states: { previous: string; current: string }) => {
      if (states.current === 'connected') {
        callbackRef.current();
      }
    };
    connection.bind('state_change', handler);
    return () => {
      connection.unbind('state_change', handler);
    };
  }, []);
};

/**
 * Call back when the connection to the server comes back after a drop (#1484): events were missed meanwhile, so the
 * caller loads again what it shows. Not called for the first connection. `enabled` false: nothing is bound, so a visitor
 * opens no connection.
 */
export const useSocketReconnected = (callback: () => void, enabled = true) => {
  const callbackRef = useRef(callback);
  callbackRef.current = callback;

  useEffect(() => {
    if (!enabled) {
      return;
    }
    const connection = window.Echo.connector.pusher.connection;
    let connectedBefore = connection.state === 'connected';
    if (connectedBefore) {
      startedConnections.add(connection);
    }
    const handler = (states: { previous: string; current: string }) => {
      if (states.current !== 'connected') {
        return;
      }
      startedConnections.add(connection);
      if (connectedBefore) {
        callbackRef.current();
      }
      connectedBefore = true;
    };
    connection.bind('state_change', handler);
    return () => {
      connection.unbind('state_change', handler);
    };
  }, [enabled]);
};

/**
 * Call back when the server refuses the channel (its authorization answers 403), at a first subscription or at a new
 * one after the connection came back: the access of the member to what the channel carries ended. Binds no channel
 * itself: only a channel that a `useSocket` of the page holds is watched, so a page that does not listen asks nothing.
 * `enabled` false: nothing is watched.
 */
export const useSocketRefused = (channel: Channel, callback: () => void, enabled = true) => {
  const channelString = getChannelString(channel);
  const callbackRef = useRef(callback);
  callbackRef.current = callback;

  useEffect(() => {
    if (!enabled) {
      return;
    }
    return addChannelCallback(refusedCallbacks, channelString, () => callbackRef.current());
  }, [channelString, enabled]);
};

/**
 * Call back each time the server answered the subscription of the channel, the first time too (#1935): from now on the page hears each
 * message, and what came before is not lost when it reads now. The rest is as in `useSocketHeardAgain`
 */
export const useSocketHeard = (channel: Channel, callback: () => void, enabled = true) => {
  const channelString = getChannelString(channel);
  const callbackRef = useRef(callback);
  callbackRef.current = callback;

  useEffect(
    () => (enabled ? addChannelCallback(answeredCallbacks, channelString, () => callbackRef.current()) : undefined),
    [channelString, enabled],
  );
};

/**
 * Call back once after each drop of the connection, when the server answered the new subscription of the channel (#1849).
 * This is later than `useSocketReconnected`: a channel hears nothing between the return of the connection and the answer
 * to its authorization, so a page that reads what it missed reads it now, and misses nothing. Also for a page that opened
 * during the drop. Not for the first connection of the document, and not for a refused channel (`useSocketRefused`): the
 * access ended. A subscription that failed for another reason calls back too. Binds no channel itself: a `useSocket` of the
 * page holds it. `enabled` false: nothing is watched.
 */
export const useSocketHeardAgain = (channel: Channel, callback: () => void, enabled = true) => {
  const channelString = getChannelString(channel);
  const callbackRef = useRef(callback);
  callbackRef.current = callback;

  useEffect(() => {
    if (!enabled) {
      return;
    }
    const connection = window.Echo.connector.pusher.connection;
    if (connection.state === 'connected') {
      startedConnections.add(connection);
    }
    let dropped = connection.state !== 'connected' && startedConnections.has(connection);
    const onState = (states: { previous: string; current: string }) => {
      if (states.current === 'connected') {
        startedConnections.add(connection);
      } else if (startedConnections.has(connection)) {
        dropped = true;
      }
    };
    connection.bind('state_change', onState);
    const forget = addChannelCallback(answeredCallbacks, channelString, () => {
      if (dropped) {
        dropped = false;
        callbackRef.current();
      }
    });
    return () => {
      connection.unbind('state_change', onState);
      forget();
    };
  }, [channelString, enabled]);
};

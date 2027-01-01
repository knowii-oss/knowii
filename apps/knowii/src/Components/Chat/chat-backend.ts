import type {
  ApiResult,
  ApiTextResult,
  ChatMessage,
  ChatThread,
  ContentRemovalInput,
  EventIds,
  ReactionTarget,
  SessionMessages,
  TextKey,
} from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';

/**
 * Where the messages of a chat room live: a chat space (#1185) or a conversation of direct messages (#1186). The room
 * is the same; only the API calls differ.
 */
export interface ChatBackend {
  list: (before?: string) => Promise<ApiResult<{ messages: ChatMessage[]; hasMore: boolean }>>;
  /**
   * Reads on in the order of time: from `start` ("first", or a message), or after a message. The sessions of an event only
   */
  listOn?: (from: { start: string } | { after: string }) => Promise<ApiResult<SessionMessages>>;
  get: (messageCuid: string) => Promise<ApiResult<ChatMessage>>;
  // Threads: chat spaces only
  thread?: ((messageCuid: string) => Promise<ApiResult<ChatThread>>) | undefined;
  create: (body: string, key: TextKey, parentCuid?: string) => Promise<ApiTextResult<ChatMessage>>;
  update: (messageCuid: string, body: string) => Promise<ApiResult<ChatMessage>>;
  // The rule and the note go with the message of another person, in a chat space only (#1394)
  remove: (messageCuid: string, reason: ContentRemovalInput | null) => Promise<ApiResult<undefined>>;
  markAsRead: (messageCuid: string) => Promise<ApiResult<undefined>>;
  reactionTarget: (messageCuid: string) => ReactionTarget;
}

export function spaceChatBackend(communityCuid: string, spaceCuid: string): ChatBackend {
  const chat = knowiiApiClient.communities.chat;
  return {
    list: (before) => chat.list(communityCuid, spaceCuid, before),
    get: (messageCuid) => chat.get(communityCuid, spaceCuid, messageCuid),
    thread: (messageCuid) => chat.thread(communityCuid, spaceCuid, messageCuid),
    create: (body, key, parentCuid) =>
      chat.create(communityCuid, spaceCuid, { body, ...(parentCuid ? { parent_cuid: parentCuid } : {}) }, key),
    update: (messageCuid, body) => chat.update(communityCuid, spaceCuid, messageCuid, { body }),
    remove: (messageCuid, reason) => chat.delete(communityCuid, spaceCuid, messageCuid, reason ?? {}),
    markAsRead: (messageCuid) => chat.markAsRead(communityCuid, spaceCuid, messageCuid),
    reactionTarget: (messageCuid) => ({ communityCuid, spaceCuid, messageCuid }),
  };
}

/**
 * The chat of the live sessions of an event (#1935). Nothing is unread there: a session is not a place that a person comes back to
 */
export function sessionChatBackend(ids: EventIds): ChatBackend {
  const { chat } = knowiiApiClient.communities.events;
  return {
    list: (before) => chat.list(ids, before ? { before } : {}),
    listOn: (from) => chat.list(ids, from),
    get: (messageCuid) => chat.get(ids, messageCuid),
    thread: (messageCuid) => chat.thread(ids, messageCuid),
    create: (body, key, parentCuid) => chat.create(ids, { body, ...(parentCuid ? { parent_cuid: parentCuid } : {}) }, key),
    update: (messageCuid, body) => chat.update(ids, messageCuid, { body }),
    remove: (messageCuid, reason) => chat.delete(ids, messageCuid, reason ?? {}),
    markAsRead: () => Promise.resolve({ ok: true, data: undefined, message: '' }),
    reactionTarget: (messageCuid) => ({ ...ids, messageCuid }),
  };
}

export function conversationChatBackend(communityCuid: string, conversationCuid: string): ChatBackend {
  const conversations = knowiiApiClient.communities.conversations;
  return {
    list: (before) => conversations.messages(communityCuid, conversationCuid, before),
    get: (messageCuid) => conversations.message(communityCuid, conversationCuid, messageCuid),
    create: (body, key) => conversations.send(communityCuid, conversationCuid, { body }, key),
    update: (messageCuid, body) => conversations.update(communityCuid, conversationCuid, messageCuid, { body }),
    remove: (messageCuid) => conversations.delete(communityCuid, conversationCuid, messageCuid),
    markAsRead: (messageCuid) => conversations.markAsRead(communityCuid, conversationCuid, messageCuid),
    reactionTarget: (messageCuid) => ({ communityCuid, conversationCuid, messageCuid }),
  };
}

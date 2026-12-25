import { useCallback, useRef, useState } from 'react';
import type { ChatMessage, ReactionSummary } from '@knowii/common';
import type { ChatBackend } from './chat-backend';
import { ReceivedMessages, withMessage, withReactions } from './message-list';

/**
 * The thread that a room shows beside its messages, or over them
 */
export interface OpenThread {
  /**
   * The cuid of the first message
   */
  cuid: string;
  /**
   * Null while it loads, when the messages of the room do not hold it: the address of the page names an older thread
   */
  message: ChatMessage | null;
  /**
   * Null while they load
   */
  replies: ChatMessage[] | null;
  /**
   * `gone`: the server gives this reader no thread at this address. `failed`: the request did not work, and can work later
   */
  problem: 'gone' | 'failed' | null;
  /**
   * The last request gave the replies. While it loads again (a lost connection), and after a failure, replies can miss
   */
  isWhole: boolean;
}

// The answers that say that there is no thread here for this reader: refused, not found, or the message is a reply
const GONE_STATUSES = [403, 404, 422];

export interface OpenThreadState {
  thread: OpenThread | null;
  /**
   * Shows the thread of a message, or closes it (null), and loads it again. Resolves true when the thread is there:
   * false when it did not load, or when another thread opened or this one closed meanwhile
   */
  show: (cuid: string | null) => Promise<boolean>;
  /**
   * A message that is new or that changed: it goes in the open thread when it is its first message or one of its replies
   */
  receive: (message: ChatMessage) => void;
  /**
   * The member reacted to a message of the thread: only its reactions change, because its text can be newer than the one that
   * the member reacted to
   */
  react: (cuid: string, reactions: ReactionSummary) => void;
}

/**
 * The open thread of a room (#1582). Only the thread that opened last takes an answer, and none after a close: a late
 * answer never replaces what the member reads.
 */
export function useOpenThread(
  fetchThread: ChatBackend['thread'],
  findMessage: (cuid: string) => ChatMessage | null,
  firstCuid: () => string | null,
): OpenThreadState {
  const [thread, setThread] = useState<OpenThread | null>(() => {
    const cuid = fetchThread ? firstCuid() : null;
    return cuid === null ? null : { cuid, message: findMessage(cuid), replies: null, problem: null, isWhole: false };
  });
  // The last request, and what it gives
  const last = useRef<{ cuid: string | null; result: Promise<boolean> }>({ cuid: null, result: Promise.resolve(false) });
  // What came since the last request: its answer can be older
  const [received] = useState(() => new ReceivedMessages());

  const load = useCallback(
    async (cuid: string | null, isLast: () => boolean) => {
      received.clear();
      if (cuid === null || !fetchThread) {
        setThread(null);
        return false;
      }
      const message = findMessage(cuid);
      setThread((current) =>
        current?.cuid === cuid
          ? { ...current, problem: null, isWhole: false }
          : { cuid, message, replies: null, problem: null, isWhole: false },
      );
      const result = await fetchThread(cuid);
      if (!isLast()) {
        // The same thread loads again: the later request gives it
        return last.current.cuid === cuid && last.current.result;
      }
      if (result.ok) {
        setThread({
          cuid,
          message: received.newest(result.data.message),
          replies: received
            .all()
            .filter((item) => item.parent_cuid === cuid)
            .reduce(
              withMessage,
              result.data.replies.map((reply) => received.newest(reply)),
            ),
          problem: null,
          isWhole: true,
        });
      } else if (GONE_STATUSES.includes(result.status)) {
        setThread({ cuid, message: null, replies: null, problem: 'gone', isWhole: false });
      } else {
        setThread((current) => current && { ...current, problem: 'failed' });
      }
      return result.ok;
    },
    [fetchThread, findMessage, received],
  );

  const show = useCallback(
    (cuid: string | null) => {
      const request = { cuid, result: Promise.resolve(false) };
      last.current = request;
      request.result = load(cuid, () => last.current === request);
      return request.result;
    },
    [load],
  );

  const receive = useCallback(
    (message: ChatMessage) => {
      received.add(message);
      setThread((current) => {
        if (message.cuid === current?.cuid) {
          return { ...current, message };
        }
        return current?.replies && message.parent_cuid === current.cuid
          ? { ...current, replies: withMessage(current.replies, message) }
          : current;
      });
    },
    [received],
  );

  const react = useCallback(
    (cuid: string, reactions: ReactionSummary) => {
      received.react(cuid, reactions);
      setThread(
        (current) =>
          current && {
            ...current,
            message: current.message?.cuid === cuid ? { ...current.message, reactions } : current.message,
            replies: current.replies && withReactions(current.replies, cuid, reactions),
          },
      );
    },
    [received],
  );

  return { thread, show, receive, react };
}

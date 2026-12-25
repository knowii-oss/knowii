import { useCallback, useEffect, useRef, useState } from 'react';
import type { ApiResult, ChatMessage } from '@knowii/common';
import { useSpacedRun } from '@/Components/Spaces/use-spaced-run';
import type { ChatBackend } from './chat-backend';
import type { NewestMessages, ReadTarget } from './message-list';

/**
 * The minimum time between the starts of two reads: a connection can come and go several times in a row
 */
export const CATCH_UP_GAP_MS = 3000;
/**
 * The pages that one read loads at most
 */
export const CATCH_UP_MAX_PAGES = 10;
/**
 * A request that takes longer has failed: one that never ends would keep the next read, or the read marker, waiting
 */
export const CHAT_REQUEST_TIMEOUT_MS = 20_000;

// The answers that say that the access of the member ended: the page around the room answers them (CommunityShell)
const NO_ACCESS_STATUSES = [403, 404, 422];

type Outcome = { newest: NewestMessages } | 'failed' | 'no access' | 'gone';

const TIMED_OUT = { ok: false as const, status: 0, message: '', errors: {} };

/**
 * The answer of a request, or a failure when it takes too long
 */
export async function answerInTime<T>(request: Promise<ApiResult<T>>): Promise<ApiResult<T>> {
  let timer: ReturnType<typeof setTimeout> | undefined;
  const tooLate = new Promise<typeof TIMED_OUT>((resolve) => {
    timer = setTimeout(() => resolve(TIMED_OUT), CHAT_REQUEST_TIMEOUT_MS);
  });
  try {
    return await Promise.race([request, tooLate]);
  } finally {
    clearTimeout(timer);
  }
}

/**
 * Reads the pages from the newest message back to the oldest one that the room shows, or to the start of the chat, or to
 * the limit of a read. An empty room takes the newest page
 */
async function readNewest(list: ChatBackend['list'], target: ReadTarget, isGone: () => boolean): Promise<Outcome> {
  let messages: ChatMessage[] = [];
  let hasMore = true;
  for (let page = 0; page < CATCH_UP_MAX_PAGES && hasMore; page++) {
    const result = await answerInTime(list(messages[0]?.cuid));
    if (isGone()) {
      return 'gone';
    }
    if (!result.ok) {
      return NO_ACCESS_STATUSES.includes(result.status) ? 'no access' : 'failed';
    }
    // The page before said that older messages exist: this answer is not the start of the chat
    if (page > 0 && result.data.messages.length === 0) {
      return 'failed';
    }
    messages = [...result.data.messages, ...messages];
    hasMore = result.data.hasMore;
    // Without a sure message, missed ones can be older than the oldest one of the room
    if (target.oldest === null || (target.joint !== null && messages.some((message) => message.cuid === target.oldest))) {
      break;
    }
  }
  return { newest: { messages, hasMore, target } };
}

export interface MissedMessages {
  /**
   * Reads the messages: one read at a time, and the last call of a series always gets one
   */
  read: () => void;
  /**
   * The last read failed: the room can miss messages
   */
  failed: boolean;
  /**
   * The same read, that the member asked for
   */
  retry: () => void;
  retrying: boolean;
}

/**
 * Reads the messages that a room missed while the connection was lost (#1849). The room changes once, with every page of
 * the read (`onRead`), so it never shows a gap.
 */
export function useMissedMessages(
  list: ChatBackend['list'],
  // The start of a read: gives what it has to reach
  onStart: () => ReadTarget,
  onRead: (newest: NewestMessages) => void,
): MissedMessages {
  const [failed, setFailed] = useState(false);
  const [retrying, setRetrying] = useState(false);
  const gone = useRef(false);
  useEffect(() => {
    gone.current = false;
    return () => {
      gone.current = true;
    };
  }, []);

  const read = useSpacedRun(
    useCallback(
      (done: () => void) => {
        void readNewest(list, onStart(), () => gone.current).then((outcome) => {
          if (outcome !== 'gone') {
            if (typeof outcome === 'object') {
              onRead(outcome.newest);
            }
            setFailed(outcome === 'failed');
            setRetrying(false);
          }
          done();
        });
      },
      [list, onStart, onRead],
    ),
    CATCH_UP_GAP_MS,
  );

  const retry = useCallback(() => {
    setRetrying(true);
    read();
  }, [read]);

  return { read, failed, retry, retrying };
}

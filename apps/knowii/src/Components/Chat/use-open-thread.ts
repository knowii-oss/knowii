import { useCallback, useRef, useState } from 'react';
import type { ChatMessage } from '@knowii/common';
import type { ChatBackend } from './chat-backend';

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
}

// The answers that say that there is no thread here for this reader: refused, not found, or the message is a reply
const GONE_STATUSES = [403, 404, 422];

export interface OpenThreadState {
  thread: OpenThread | null;
  /**
   * Shows the thread of a message, or closes it (null), and loads it again. Resolves true when this request gave the thread:
   * false when it failed, or when another thread opened or this one closed meanwhile
   */
  show: (cuid: string | null) => Promise<boolean>;
  change: (change: (thread: OpenThread) => OpenThread) => void;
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
    return cuid === null ? null : { cuid, message: findMessage(cuid), replies: null, problem: null };
  });
  const lastRequest = useRef(0);

  const show = useCallback(
    async (cuid: string | null) => {
      lastRequest.current += 1;
      const request = lastRequest.current;
      if (cuid === null || !fetchThread) {
        setThread(null);
        return false;
      }
      const message = findMessage(cuid);
      setThread((current) => (current?.cuid === cuid ? { ...current, problem: null } : { cuid, message, replies: null, problem: null }));
      const result = await fetchThread(cuid);
      if (request !== lastRequest.current) {
        return false;
      }
      if (result.ok) {
        setThread({ cuid, message: result.data.message, replies: result.data.replies, problem: null });
      } else if (GONE_STATUSES.includes(result.status)) {
        setThread({ cuid, message: null, replies: null, problem: 'gone' });
      } else {
        setThread((current) => current && { ...current, problem: 'failed' });
      }
      return result.ok;
    },
    [fetchThread, findMessage],
  );

  const change = useCallback((next: (thread: OpenThread) => OpenThread) => setThread((current) => current && next(current)), []);

  return { thread, show, change };
}

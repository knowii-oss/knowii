import type { ApiResult, ChatMessage } from '@knowii/common';
import type { ChatBackend } from './chat-backend';
import { answerInTime } from './use-missed-messages';

/**
 * The minimum time between two reads of messages that come live
 */
export const READS_EVERY_MS = 1000;

type Answer = (result: ApiResult<ChatMessage>) => void;

/**
 * Reads the messages that a live channel names (#1935). When many people write, each message is one read for each reader: here, a page
 * reads at once, and then at most once in a second. Two messages or more of the same second come with one read of the newest page
 */
export class MessageReads {
  readonly #backend: Pick<ChatBackend, 'get' | 'list'>;
  #waiting = new Map<string, Answer[]>();
  #timer: ReturnType<typeof setTimeout> | undefined;
  #last = -Infinity;

  constructor(backend: Pick<ChatBackend, 'get' | 'list'>) {
    this.#backend = backend;
  }

  readonly read = (cuid: string): Promise<ApiResult<ChatMessage>> =>
    new Promise((answer) => {
      this.#waiting.set(cuid, [...(this.#waiting.get(cuid) ?? []), answer]);
      const wait = this.#last + READS_EVERY_MS - performance.now();
      if (wait <= 0 && this.#timer === undefined) {
        void this.#go();
      } else {
        this.#timer ??= setTimeout(() => void this.#go(), wait);
      }
    });

  async #go(): Promise<void> {
    const asked = this.#waiting;
    this.#waiting = new Map();
    this.#timer = undefined;
    this.#last = performance.now();
    const page = asked.size > 1 ? await answerInTime(this.#backend.list()) : null;
    asked.forEach((answers, cuid) => {
      const message = page?.ok ? page.data.messages.find((one) => one.cuid === cuid) : undefined;
      const result =
        page?.ok === false
          ? Promise.resolve(page)
          : message
            ? Promise.resolve({ ok: true as const, data: message, message: '' })
            : // An older message that changed
              answerInTime(this.#backend.get(cuid));
      void result.then((said) => answers.forEach((answer) => answer(said)));
    });
  }
}

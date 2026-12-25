import type { ChatMessage } from '@knowii/common';

const sortByTime = (messages: ChatMessage[]) =>
  [...messages].sort((a, b) => new Date(a.created_at).getTime() - new Date(b.created_at).getTime());

/**
 * The list with this message, in the order of time: in the place of the same message of before, if it was there
 */
export const withMessage = (list: ChatMessage[], message: ChatMessage): ChatMessage[] =>
  sortByTime([...list.filter((item) => item.cuid !== message.cuid), message]);

export const withOlder = (older: ChatMessage[], shown: ChatMessage[]): ChatMessage[] =>
  sortByTime([...older.filter((item) => !shown.some((message) => message.cuid === item.cuid)), ...shown]);

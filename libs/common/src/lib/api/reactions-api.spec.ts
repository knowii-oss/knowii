import { readFileSync } from 'node:fs';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { knowiiApiClient } from './knowii-api-client';

// The answers of the server, in full. WARNING: aligned with ReactionTest.php, which compares each one with the real answer
const answers = JSON.parse(readFileSync(`${import.meta.dirname}/../../../../../tests/Fixtures/reaction-answers.json`, 'utf8')) as Record<
  | 'the first reaction'
  | 'the last reaction is taken back'
  | 'who reacted'
  | 'nobody reacted'
  | 'the emoji of a member who reacted'
  | 'the emoji of a member who never reacted',
  { message: string; data: unknown }
>;
const serverSays = (answer: unknown) =>
  vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: true, status: 200, json: () => Promise.resolve(answer) }));

const post = { communityCuid: 'c1', spaceCuid: 's1', postCuid: 'p1' };
const { reactions } = knowiiApiClient.communities;

describe('the answers about reactions', () => {
  afterEach(() => vi.unstubAllGlobals());

  it.each([
    ['the first reaction', () => reactions.toggle(post, '👍')],
    ['the last reaction is taken back', () => reactions.toggle(post, '👍')],
    ['who reacted', () => reactions.whoReacted(post)],
    ['nobody reacted', () => reactions.whoReacted(post)],
    ['the emoji of a member who reacted', () => knowiiApiClient.users.frequentEmoji()],
    ['the emoji of a member who never reacted', () => knowiiApiClient.users.frequentEmoji()],
  ] as const)('reads the answer of the server: %s', async (name, call) => {
    serverSays(answers[name]);
    expect(await call()).toEqual({ ok: true, message: answers[name].message, data: answers[name].data });
  });
});

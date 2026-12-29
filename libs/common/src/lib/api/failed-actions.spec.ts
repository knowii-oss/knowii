import { afterEach, describe, expect, it, vi } from 'vitest';
import { z } from 'zod';
import { apiRequest, REFUSAL_WORDS } from './api-result';
import { actionFailed, actionKey, actionThatFailedWith, onActionWorked } from './failed-actions';

const answers = (status: number, body: unknown) =>
  vi.stubGlobal('fetch', () => Promise.resolve(new Response(JSON.stringify(body), { status })));
const save = (signal?: AbortSignal) =>
  apiRequest('put', '/api/v1/posts/p1?draft=1', z.null(), 'We could not save the post. Try again.', {}, signal);
const ACTION = 'put /api/v1/posts/p1';

afterEach(() => vi.unstubAllGlobals());

describe('the actions that failed', () => {
  it('have the method and the address as their name, without the query', () => {
    expect(actionKey('PUT', 'https://example.com/api/v1/posts/p1?draft=1')).toBe(ACTION);
    expect(actionKey('put', '/api/v1/posts/p1')).toBe(ACTION);
  });

  it('are found with the words that the person reads: the message, and the text of each field', async () => {
    answers(400, {
      category: 'validation',
      message: 'Enter a title. (and 1 more error)',
      errors: { title: ['Enter a title.'], body: ['Too long.'] },
    });
    await save();

    expect(actionThatFailedWith('Enter a title.')).toBe(ACTION);
    expect(actionThatFailedWith('Too long.')).toBe(ACTION);
    expect(actionThatFailedWith('Other words')).toBeUndefined();
    expect(actionThatFailedWith({ not: 'a text' })).toBeUndefined();
  });

  it('are the last ones that failed with these words', () => {
    actionFailed('put /one', [REFUSAL_WORDS.noAnswer]);
    actionFailed('put /two', [REFUSAL_WORDS.noAnswer]);

    expect(actionThatFailedWith(REFUSAL_WORDS.noAnswer)).toBe('put /two');
  });

  it('are the last 50 words: the memory of a tab does not grow', () => {
    actionFailed('put /first', ['First words']);
    for (let index = 0; index < 50; index += 1) {
      actionFailed('put /other', [`Words ${index}`]);
    }

    expect(actionThatFailedWith('First words')).toBeUndefined();
    expect(actionThatFailedWith('Words 49')).toBe('put /other');
  });

  it('say when they work, and only then', async () => {
    const worked = vi.fn();
    const stop = onActionWorked(worked);

    answers(500, {});
    await save();
    expect(worked).not.toHaveBeenCalled();

    answers(200, { message: 'Saved', data: null });
    await save();
    expect(worked).toHaveBeenCalledExactlyOnceWith(ACTION);

    stop();
    await save();
    expect(worked).toHaveBeenCalledOnce();
  });

  it('leave out a request that the page itself stopped', async () => {
    actionFailed('put /before', [REFUSAL_WORDS.noAnswer]);
    vi.stubGlobal('fetch', () => Promise.reject(new DOMException('Aborted', 'AbortError')));
    const controller = new AbortController();
    controller.abort();
    await save(controller.signal);

    expect(actionThatFailedWith(REFUSAL_WORDS.noAnswer)).toBe('put /before');
  });
});

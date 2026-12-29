import { describe, expect, it, vi } from 'vitest';
import { refusalBesideFields, wordsBesideFields } from './refusal-words';

describe('a refusal is read once', () => {
  it('under its fields, with nothing beside the form', () => {
    const setError = vi.fn();
    const refusal = { message: 'Enter a title.', errors: { title: ['Enter a title.', 'And more'], body: ['Write a text.'] } };

    expect(refusalBesideFields(refusal, ['title', 'body'], setError)).toBeNull();
    expect(setError.mock.calls).toEqual([
      ['title', { message: 'Enter a title.' }],
      ['body', { message: 'Write a text.' }],
    ]);
  });

  it('beside the form without a field error: a rule, a limit, a lost connection', () => {
    const setError = vi.fn();

    expect(refusalBesideFields({ message: 'Answer the quiz first.', errors: {} }, ['title'], setError)).toBe('Answer the quiz first.');
    expect(refusalBesideFields({ message: 'Answer the quiz first.', errors: { title: [] } }, ['title'], setError)).toBe(
      'Answer the quiz first.',
    );
    expect(setError).not.toHaveBeenCalled();
  });

  it('beside the form for the error of a field that the form does not have, so that no failure is silent', () => {
    const errors = { title: ['Enter a title.'], video_url: ['This video does not play here.'] };

    expect(wordsBesideFields({ message: 'Enter a title.', errors }, (field) => field === 'title')).toBe('This video does not play here.');
  });
});

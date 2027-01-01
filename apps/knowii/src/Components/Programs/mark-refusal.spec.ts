import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { actionFailed, hearPageAccount, setPageAccount } from '@knowii/common';
import { markRefusalToast, outdatedToast, refusalToast, showRefusal } from './mark-refusal';

describe('the message of a refusal', () => {
  beforeEach(() => vi.stubGlobal('route', (name: string) => `/${name}`));
  afterEach(() => vi.unstubAllGlobals());

  it.each([0, 401, 403, 404, 419, 422, 429, 500])('is a failure, which stays on the screen: %i', (status) => {
    const refusal = { ok: false as const, status, message: 'The text of the server', errors: {} };
    expect(refusalToast(refusal, 'Step 1 is not marked as done.')).toMatchObject({ severity: 'error' });
  });

  it.each([
    [403, true],
    [403, false],
    [404, false],
  ])('is one too when the step is closed or gone: %i, free preview %s', (status, isFree) => {
    const refusal = { ok: false as const, status, message: '', errors: {} };
    expect(markRefusalToast(refusal, '', { type: 'lesson', free_preview: isFree })).toMatchObject({ severity: 'error' });
  });

  it('leads to the plans when the plan of the community does not give it, for a person who may read them (#1910)', () => {
    const refusal = { ok: false as const, status: 403, message: 'Programs are in the plan Oak.', errors: {}, isRule: true as const };
    expect(refusalToast({ ...refusal, planUrl: '/tests/plan' }, 'The program is not made.')).toMatchObject({
      summary: 'Programs are in the plan Oak.',
      action: { label: 'See the plans', href: '/tests/plan' },
    });
    expect(refusalToast(refusal, 'The program is not made.')).not.toHaveProperty('action');
  });

  it.each(['Cem', null])(
    'leaves it to the message about the account when the page belongs to another one than %s (ADR 0107)',
    async (name) => {
      const asked = vi.fn();
      vi.stubGlobal('fetch', asked);
      setPageAccount('ana');
      const refusal = { ok: false as const, status: 401, message: 'Nothing was sent.', errors: {} };
      hearPageAccount({ metadata: { signed_in_as: name } }, true, refusal.message);
      const shown = vi.fn();
      await showRefusal(shown, refusal, refusalToast(refusal, 'Step 1 is not marked as done.'));
      setPageAccount(null);

      // `showToast()` leaves these words to that message
      expect(shown.mock.calls).toEqual([[{ severity: 'error', summary: refusal.message }]]);
      expect(asked).not.toHaveBeenCalled();
    },
  );

  it('is one too when a lesson or a stage is gone', () => {
    actionFailed('put /lessons/1', ['Not here any more']);
    expect(outdatedToast({ ok: false, status: 404, message: 'Not here any more', errors: {} }, 'This lesson is gone.')).toEqual({
      severity: 'error',
      summary: 'This lesson is gone.',
      failedAction: 'put /lessons/1',
    });
  });
});

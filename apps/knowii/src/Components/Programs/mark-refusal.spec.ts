import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { LONG_TOAST_LIFE } from '@knowii/common';
import { markRefusalToast, outdatedToast, refusalToast } from './mark-refusal';

describe('the message of a refusal', () => {
  beforeEach(() => vi.stubGlobal('route', (name: string) => `/${name}`));
  afterEach(() => vi.unstubAllGlobals());

  it.each([0, 401, 403, 404, 419, 422, 429, 500])('stays long enough to read why nothing changed: %i', (status) => {
    const refusal = { ok: false as const, status, message: 'The text of the server', errors: {} };
    expect(refusalToast(refusal, 'Step 1 is not marked as done.')).toMatchObject({ severity: 'error', life: LONG_TOAST_LIFE });
  });

  it.each([
    [403, true],
    [403, false],
    [404, false],
  ])('stays as long when the step is closed or gone: %i, free preview %s', (status, isFree) => {
    const refusal = { ok: false as const, status, message: '', errors: {} };
    expect(markRefusalToast(refusal, '', { type: 'lesson', free_preview: isFree })).toMatchObject({ life: LONG_TOAST_LIFE });
  });

  it('stays as long when a lesson or a stage is gone', () => {
    expect(outdatedToast('This lesson is gone.')).toEqual({ severity: 'error', summary: 'This lesson is gone.', life: LONG_TOAST_LIFE });
  });
});

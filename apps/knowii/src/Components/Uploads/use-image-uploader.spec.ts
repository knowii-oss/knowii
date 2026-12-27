import { afterEach, describe, expect, it, vi } from 'vitest';
import { renderHook } from '@testing-library/react';
import { useImageUploader } from './use-image-uploader';

const uploadWith = async (status: number, body: unknown) => {
  vi.spyOn(globalThis, 'fetch').mockResolvedValue(
    new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }),
  );
  const { result } = renderHook(() => useImageUploader('c1'));
  return result.current.upload(new File(['png'], 'a.png', { type: 'image/png' }), 'A photo');
};

afterEach(() => {
  vi.restoreAllMocks();
});

describe('the images of the editor in a community without room (#1909)', () => {
  it('tells the editor that there is no room, and gives the page to the people who can make room', async () => {
    const message = 'This community has no room for this image.';

    expect(await uploadWith(409, { message, metadata: { reason: 'storage_full' } })).toEqual({ error: message, noRoom: { href: null } });
    expect(await uploadWith(409, { message, metadata: { reason: 'storage_full', used_bytes: 1, storage_url: '/s' } })).toEqual({
      error: message,
      noRoom: { href: '/s' },
    });
  });

  it('keeps every other refusal a plain error', async () => {
    expect(await uploadWith(409, { message: 'Not now', metadata: { reason: 'other' } })).toEqual({ error: 'Not now' });
    expect(await uploadWith(400, { message: 'The image is not valid.' })).toEqual({ error: 'The image is not valid.' });
  });
});

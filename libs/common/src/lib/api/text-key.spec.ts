import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { z } from 'zod';
import { apiTextRequest } from './api-result';
import { TEXT_KEY_HEADER } from './text-key';

const WORDS = 'We could not send the message. Try again.';

let keys: string[];
let answer: () => Promise<Response>;

const json = (status: number, body: object) => () => Promise.resolve(new Response(JSON.stringify(body), { status }));
const noAnswer = () => Promise.reject(new TypeError('Failed to fetch'));
const send = (key = { value: '' }) => apiTextRequest('/api/v1/texts', z.object({ cuid: z.string() }), WORDS, { body: 'Hello' }, key);

describe('the key of a text (#1981)', () => {
  beforeEach(() => {
    keys = [];
    answer = noAnswer;
    vi.stubGlobal(
      'fetch',
      vi.fn((_url: string, { headers }: { headers: Record<string, string> }) => {
        keys.push(headers[TEXT_KEY_HEADER] ?? 'none');
        return answer();
      }),
    );
  });

  afterEach(() => vi.unstubAllGlobals());

  it.each([
    ['no answer', noAnswer],
    ['a page of a proxy', () => Promise.resolve(new Response('<html></html>', { status: 200 }))],
    ['a success that the page cannot read', json(201, { data: {} })],
    ['403', json(403, {})],
    ['422', json(422, { category: 'business', message: 'The session is over.' })],
    ['429', json(429, {})],
    ['500', json(500, {})],
    ['502', json(502, {})],
  ])('stays for the next try after %s', async (_name, outcome) => {
    const key = { value: '' };
    answer = outcome;
    await send(key);
    await send(key);

    expect(keys[0]).toMatch(/^[0-9a-f]{32}$/);
    expect(keys[1]).toBe(keys[0]);
  });

  it('is new after the text is saved, and after the server says that the key has its text', async () => {
    const key = { value: '' };
    answer = json(201, { data: { cuid: 'a' } });
    expect(await send(key)).toMatchObject({ ok: true, data: { cuid: 'a' } });
    answer = json(409, { category: 'business', message: 'Your first try was saved.', metadata: { saved_cuid: 'b' } });
    expect(await send(key)).toMatchObject({ ok: false, message: 'Your first try was saved.', savedCuid: 'b' });
    answer = json(409, { category: 'business', message: 'Your first try was saved.', metadata: null });
    expect(await send(key)).not.toHaveProperty('savedCuid');

    expect(new Set(keys).size).toBe(3);
  });

  it('is another one for what the person sends while a try runs', async () => {
    const key = { value: '' };
    let lose: (error: Error) => void = () => undefined;
    answer = () => new Promise((_done, fail) => (lose = fail));
    const first = send(key);
    answer = json(201, { data: { cuid: 'b' } });
    await send(key);
    lose(new TypeError('Failed to fetch'));
    await first;
    await send(key);

    expect(keys[1]).not.toBe(keys[0]);
    expect(keys[2]).toBe(keys[0]);
  });
});

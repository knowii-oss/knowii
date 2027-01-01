import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import axios from 'axios';
import { http, router } from '@inertiajs/react';
import type { AccountOfNow } from '@knowii/common';
import {
  apiRequest,
  atNextAnswerForPageAccount,
  BACKGROUND_HEADER,
  isSaidByPageAccount,
  knowiiApiClient,
  onAccountOfNow,
  PAGE_ACCOUNT_HEADER,
  setPageAccount,
} from '@knowii/common';
import { startPageAccount } from './page-account';

/*
 * Each request of a page names the account of the page (ADR 0107), whatever way it goes to the server. The first part follows the
 * requests, and the second one reads the sources: a request that goes another way fails there
 */
const ANA = 'tz4a98xxat96iws9zmbrgj3a';
const CEM = 'pfh0haxfpzowht3oi213cqos';
const refusal = (name: string | null) => ({ message: 'No', metadata: { signed_in_as: name } });
const page = { component: 'Home', url: '/', version: 'spec', props: { errors: {} }, flash: {}, rescuedProps: [], rememberedState: {} };

let sent: Headers[] = [];
let heard: AccountOfNow[] = [];
let status = 200;
let body: unknown = page;
const answer = () => new Response(JSON.stringify(body), { status });

const ways: Record<string, () => Promise<unknown>> = {
  'the client of the API': () => apiRequest('post', '/api/words', null, 'Failed', { words: 'x' }),
  'a file': () => apiRequest('post', '/api/files', null, 'Failed', new FormData()),
  'the preview of a text': () => knowiiApiClient.markdown.preview('x'),
  'a visit of a page': () => new Promise((resolve) => router.visit('/there', { onFinish: resolve, onHttpException: () => false })),
  'a form of a page': () => new Promise((resolve) => router.post('/there', {}, { onFinish: resolve, onHttpException: () => false })),
  axios: () => axios.post('/there').catch(() => undefined),
};

beforeAll(() => {
  startPageAccount();
  http.setClient({
    request: async (config) => {
      const { headers } = await http.processRequest(config);
      sent.push(new Headers(headers as Record<string, string>));
      return { status, headers: status === 200 ? { 'x-inertia': 'true' } : {}, data: JSON.stringify(body) };
    },
  });
  axios.defaults.adapter = (config) => {
    sent.push(new Headers(config.headers.toJSON() as Record<string, string>));
    const response = { status, statusText: '', headers: {}, config, data: body };
    return status === 200 ? Promise.resolve(response) : Promise.reject(new axios.AxiosError('No', undefined, config, null, response));
  };
  router.init({
    initialPage: page as never,
    resolveComponent: () => Promise.resolve(() => null) as never,
    swapComponent: () => Promise.resolve(),
  });
});

describe('the account of the page', () => {
  let stop: () => void;
  beforeEach(() => {
    sent = [];
    heard = [];
    status = 200;
    body = page;
    vi.spyOn(globalThis, 'fetch').mockImplementation((_url, options) => {
      sent.push(new Headers(options?.headers));
      return Promise.resolve(answer());
    });
    setPageAccount(ANA);
    stop = onAccountOfNow((now) => heard.push(now));
  });
  afterEach(() => {
    stop();
    setPageAccount(null);
    vi.restoreAllMocks();
  });

  it.each(Object.keys(ways))('goes with %s', async (way) => {
    await ways[way]?.();
    setPageAccount(CEM);
    await ways[way]?.();
    // A page of a visitor names nobody
    setPageAccount(null);
    await ways[way]?.();

    expect(sent.map((headers) => headers.get(PAGE_ACCOUNT_HEADER))).toEqual([ANA, CEM, null]);
  });

  it('marks a load that nobody asked for, and no other visit', async () => {
    await ways['a visit of a page']?.();
    await new Promise<void>((resolve) => router.reload({ onFinish: () => resolve() }));

    expect(sent.map((headers) => headers.get(BACKGROUND_HEADER))).toEqual([null, 'true']);
  });

  it('tells who is signed in now: once for the loads of the page, and again at each press', async () => {
    status = 401;
    body = refusal('Cem');
    await apiRequest('get', '/api/words', null, 'Failed');
    await apiRequest('get', '/api/words', null, 'Failed');
    expect(heard).toEqual(['Cem']);
    await apiRequest('post', '/api/words', null, 'Failed', {});
    await axios.post('/there').catch(() => undefined);
    expect(heard).toEqual(['Cem', 'Cem', 'Cem']);

    body = refusal(null);
    await apiRequest('get', '/api/words', null, 'Failed');
    expect(heard.at(-1)).toBeNull();

    // The account of the page is signed in again
    status = 200;
    await apiRequest('get', '/api/words', null, 'Failed');
    expect(heard.at(-1)).toBeUndefined();
    expect(heard).toHaveLength(5);
  });

  it.each([
    ['the place in a chat space', () => knowiiApiClient.communities.chat.markAsRead('c1', 's1', 'm1')],
    ['the place in a conversation', () => knowiiApiClient.communities.conversations.markAsRead('c1', 'd1', 'm1')],
    ['the notifications on the screen', () => knowiiApiClient.notifications.seen(['n1'])],
  ])('tells it once when the page saves %s by itself', async (_what, save) => {
    status = 401;
    body = refusal('Cem');
    await save();
    await save();
    expect(heard).toEqual(['Cem']);
  });

  it('knows the words of a refused call of axios, so that nobody reads it a second time', async () => {
    status = 401;
    body = { ...refusal('Cem'), category: 'business', message: 'Nothing was sent or loaded.' };
    await axios.get('/there').catch(() => undefined);

    expect(heard).toEqual(['Cem']);
    expect(isSaidByPageAccount('Nothing was sent or loaded.')).toBe(true);
    expect(isSaidByPageAccount('The image is too large')).toBe(false);

    // The account of the page is back: the same words are about something else now
    status = 200;
    await apiRequest('get', '/api/words', null, 'Failed');
    expect(isSaidByPageAccount('Nothing was sent or loaded.')).toBe(false);
  });

  it('calls back one time at the next answer for the account, and not at a refusal', async () => {
    const answered = vi.fn();
    atNextAnswerForPageAccount(answered);
    status = 401;
    body = refusal('Cem');
    await apiRequest('get', '/api/words', null, 'Failed');
    expect(answered).not.toHaveBeenCalled();

    status = 200;
    await apiRequest('get', '/api/words', null, 'Failed');
    await apiRequest('get', '/api/words', null, 'Failed');
    expect(answered).toHaveBeenCalledOnce();

    // The page of another account opens: nobody waits for the one before
    atNextAnswerForPageAccount(answered);
    setPageAccount(CEM);
    await apiRequest('get', '/api/words', null, 'Failed');
    expect(answered).toHaveBeenCalledOnce();
  });

  it('says nothing for another refusal, and nothing on the page of a visitor', async () => {
    status = 401;
    body = { message: 'Unauthenticated.', metadata: null };
    await apiRequest('post', '/api/words', null, 'Failed', {});
    setPageAccount(null);
    body = refusal('Cem');
    await apiRequest('post', '/api/words', null, 'Failed', {});

    expect(heard).toEqual([]);
  });
});

describe('the sources', () => {
  const sources = import.meta.glob<string>(
    [
      './**/*.{ts,tsx,js,mjs}',
      '../../../libs/common/src/**/*.{ts,tsx,js,mjs}',
      '!./**/*.{spec,stories}.{ts,tsx,js,mjs}',
      '!../../../libs/common/src/**/*.spec.{ts,tsx,js,mjs}',
      '!./test-utils/**',
    ],
    { query: '?raw', import: 'default', eager: true },
  );

  // A way to the server beside the client of the API, Inertia and the instance of axios that names the account
  const OTHER_WAY =
    /(?<![\w$.'"-])fetch(?![\w$'"-])(?!\s*:)|\b(?:window|globalThis|self)\.fetch\b|\bnew\s+(?:window\.)?(?:XMLHttpRequest|EventSource|WebSocket|WebTransport|Request|Worker|SharedWorker|Echo|Pusher)\b|\bsendBeacon\b|\bserviceWorker\b|\baxios\.create\b|\bhttp\.setClient\b|\bxhrHttpClient\b|\bform[Aa]ction\b|\.(?:submit|requestSubmit)\(\)|<form\b(?:=>|\{(?:[^{}]|\{(?:[^{}]|\{[^{}]*\})*\})*\}|[^>{])*?\s(?:action|method)=/g;

  const PLACES: Record<string, [requests: number, why: string]> = {
    '../../../libs/common/src/lib/api/api-result.ts': [1, 'the client of the API: it names the account'],
    './bootstrap.ts': [1, 'the live connection: it names the account for each channel'],
    './page-account.ts': [1, 'asks for the open page as a visitor, for the way back after the sign-in'],
    './Pages/Mail/Stop.tsx': [1, 'a link of an email: its signature is the account, and not the session'],
    './statistics.ts': [1, 'the statistics of another host: it never gets an account'],
  };

  // A comment opens its line, or a brace of JSX: "image/*" is no comment
  const requestsIn = (source: string) =>
    [...source.replaceAll(/^\s*(?:\{\s*)?\/\*[\s\S]*?\*\/|^\s*\/\/.*$/gm, '').matchAll(OTHER_WAY)].length;

  it.each([
    "fetch('/x')",
    'const ask = fetch;',
    "fetch?.('/x')",
    "void window.fetch('/x')",
    'new XMLHttpRequest',
    "navigator.sendBeacon('/x')",
    "new EventSource('/x')",
    "new WebSocket('/x')",
    "new WebTransport('/x')",
    "new Request('/x')",
    "new Worker('/x')",
    "navigator.serviceWorker.register('/x')",
    'new Echo({})',
    'axios.create()',
    'http.setClient(own)',
    '<form onSubmit={() => send()} action="/x">',
    '<form className="a" method="post">',
    '<button formAction="/x">',
    'form.current?.submit()',
    'form.requestSubmit()',
    'const types = "image/*"; fetch(x); /* the end */',
  ])('have no other way to the server: %s', (source) => {
    expect(requestsIn(source)).toBe(1);
  });

  it.each(['prefetch(x)', 'fetchMembers()', "title('fetch')", '<form onSubmit={() => send()}>', '  // fetch(x)', '/**\n * fetch(x)\n */'])(
    'can have: %s',
    (source) => {
      expect(requestsIn(source)).toBe(0);
    },
  );

  it('send a request only where it names the account of the page, or for a reason', () => {
    const found = Object.fromEntries(
      Object.entries(sources)
        .map(([path, source]) => [path, requestsIn(source)] as const)
        .filter(([, count]) => count > 0),
    );
    expect(found).toEqual(Object.fromEntries(Object.entries(PLACES).map(([path, [count]]) => [path, count])));
  });

  it('give the account of the page of now to each channel of the live connection', () => {
    expect(sources['./bootstrap.ts']).toContain('headersProvider: pageAccountHeaders');
    expect(sources['./main.tsx']).toContain('startPageAccount();');
    expect(sources['./main.tsx']).toContain('<PageOfAnotherAccount />');
  });
});

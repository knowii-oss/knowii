import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen } from '@testing-library/react';
import { HttpNetworkError, HttpResponseError } from '@inertiajs/core';
import { http, router } from '@inertiajs/react';
import { AppDataProvider, REFUSAL_WORDS } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import { EMPTY_ANSWER, EXPIRED_FORM_ERROR, LOST_CONNECTION, LostConnection } from './LostConnection';

/*
 * A visit without an answer, with the real router of Inertia: only the network is replaced
 */
const PAGE = '/community/harbour';
const BACKGROUND = '/community/harbour/live';
const page = { component: 'Home', url: '/', version: 'spec', props: { errors: {} }, flash: {}, rescuedProps: [], rememberedState: {} };

const works = () => Promise.resolve({ status: 200, headers: { 'x-inertia': 'true' }, data: JSON.stringify(page) });
const answers = (status: number, data: string) => () =>
  status < 400
    ? Promise.resolve({ status, headers: {}, data })
    : Promise.reject(new HttpResponseError(`Request failed with status ${status}`, { status, data, headers: {} }, PAGE));
const noNetwork = () => Promise.reject(new HttpNetworkError('Network error', PAGE));

type Request = () => Promise<{ status: number; headers: Record<string, string>; data: string }>;
type Options = NonNullable<Parameters<typeof router.visit>[1]>;

// The next turn: Inertia ends a visit in several steps
const settle = () => act(() => new Promise((resolve) => setTimeout(resolve, 0)));
const visit = async (request: Request, options: Options = {}) => {
  http.setClient({ request });
  await act(async () => {
    await new Promise<void>((resolve) => router.visit(PAGE, { ...options, onFinish: () => resolve() }));
  });
  await settle();
};
const panel = () => document.querySelector('dialog');
const messages = () => screen.queryAllByText(LOST_CONNECTION.summary).length + screen.queryAllByText(EMPTY_ANSWER.summary).length;

it('has the words of an action that got no answer', () => {
  expect(`${LOST_CONNECTION.summary}. ${LOST_CONNECTION.detail}`).toBe(REFUSAL_WORDS.noAnswer);
});

describe('LostConnection', () => {
  // The errors that the component left to Inertia, which throws them: this spec stops them there
  let left: Error[] = [];
  let stop: () => void = () => undefined;

  beforeEach(() => {
    HTMLDialogElement.prototype.showModal = vi.fn();
    router.init({
      initialPage: page as never,
      resolveComponent: () => Promise.resolve(() => null) as never,
      swapComponent: () => Promise.resolve(),
    });
    render(
      <AppDataProvider>
        <Toaster />
        <LostConnection />
      </AppDataProvider>,
    );
    left = [];
    stop = router.on('networkError', (event) => {
      if (!event.defaultPrevented) {
        left.push(event.detail.error);
        event.preventDefault();
      }
    });
  });
  afterEach(() => {
    stop();
    document.querySelectorAll('dialog').forEach((dialog) => dialog.remove());
  });

  it.each<[string, Request, Options]>([
    ['a click without a network', noNetwork, {}],
    ['a form without a network', noNetwork, { method: 'post' }],
    ['an empty answer of a proxy', answers(502, ''), {}],
    ['an answer of white space of a proxy', answers(504, ' \n'), {}],
  ])('says that the server cannot be reached, without an empty panel: %s', async (_name, request, options) => {
    await visit(request, options);

    expect(screen.getByText(LOST_CONNECTION.summary)).toBeInTheDocument();
    expect(screen.getByText(LOST_CONNECTION.detail)).toBeInTheDocument();
    expect(panel()).toBeNull();
    expect(left).toEqual([]);
  });

  it.each([200, 403, 404, 413, 429, 500])('does not speak of the connection when the server gave an empty answer: %s', async (status) => {
    await visit(answers(status, ''));

    expect(screen.getByText(EMPTY_ANSWER.summary)).toBeInTheDocument();
    expect(messages()).toBe(1);
    expect(panel()).toBeNull();
  });

  it('says it again at the next try', async () => {
    await visit(noNetwork);
    await visit(noNetwork);

    expect(messages()).toBe(2);
  });

  it('says nothing for a load in the background without a network, also not in the console', async () => {
    const onNetworkError = vi.fn();
    await visit(noNetwork, { async: true, onNetworkError });

    expect(messages()).toBe(0);
    expect(left).toEqual([]);
    // The page that asked for it hears it
    expect(onNetworkError).toHaveBeenCalledExactlyOnceWith(expect.any(HttpNetworkError));
  });

  it('says nothing for an empty answer to a load in the background, and opens no empty panel', async () => {
    await visit(answers(502, ''), { async: true });

    expect(messages()).toBe(0);
    expect(panel()).toBeNull();
  });

  it.each([
    ['without a network', noNetwork],
    ['with an empty answer', answers(502, '')],
  ])('says nothing for a load in the background %s after a click that worked', async (_name, request) => {
    await visit(works);
    await visit(request, { async: true });

    expect(messages()).toBe(0);
  });

  it.each([
    ['without a network', noNetwork],
    ['with an empty answer', answers(502, '')],
  ])('says nothing for a load in the background %s while a click waits, and once when the click fails too', async (_name, request) => {
    let fail: (error: Error) => void = () => undefined;
    const waits = new Promise<never>((_resolve, reject) => {
      fail = reject;
    });
    http.setClient({ request: (config) => (String(config.url).includes(BACKGROUND) ? request() : waits) });
    router.visit(PAGE);
    router.visit(BACKGROUND, { async: true });
    await settle();
    expect(messages()).toBe(0);

    fail(new HttpNetworkError('Network error', PAGE));
    await settle();
    expect(messages()).toBe(1);
  });

  it('leaves the page as it is when the server limits a load in the background', async () => {
    const limited = () =>
      Promise.reject(
        new HttpResponseError(
          'Request failed with status 429',
          {
            status: 429,
            data: JSON.stringify({ ...page, component: 'Error', props: { errors: {}, status: 429 } }),
            headers: { 'x-inertia': 'true' },
          },
          PAGE,
        ),
      );
    const shown: string[] = [];
    const heard: number[] = [];
    const stops = [
      router.on('beforeUpdate', (event) => {
        shown.push(event.detail.page.component);
      }),
      // The other listeners still hear it: the list of the members says why nothing came
      router.on('httpException', (event) => {
        heard.push(event.detail.response.status);
      }),
    ];
    await visit(limited, { async: true });
    expect(shown).not.toContain('Error');
    expect(heard).toEqual([429]);
    expect(messages()).toBe(0);
    expect(panel()).toBeNull();

    // The person asked for this one: the page says it
    await visit(limited);
    stops.forEach((off) => off());
    expect(shown).toContain('Error');
  });

  it('says that a form came too late, and the form hears an error', async () => {
    const words = 'This page was open for too long. Nothing is saved yet: try again.';
    const late = { ...page, props: { errors: { [EXPIRED_FORM_ERROR]: words } } };
    const onError = vi.fn();
    const onSuccess = vi.fn();
    await visit(() => Promise.resolve({ status: 200, data: JSON.stringify(late), headers: { 'x-inertia': 'true' } }), {
      method: 'post',
      onError,
      onSuccess,
    });

    expect(await screen.findByText(words)).toBeInTheDocument();
    expect(onError).toHaveBeenCalledOnce();
    expect(onSuccess).not.toHaveBeenCalled();
  });

  it('gives the time to read the message of a form that came too late, also on the page of the sign-in', async () => {
    const words = 'This page was open for too long. Nothing is saved yet: try again.';
    const late = { ...page, props: { errors: { [EXPIRED_FORM_ERROR]: words } } };
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'], shouldAdvanceTime: true });
    try {
      await visit(() => Promise.resolve({ status: 200, data: JSON.stringify(late), headers: { 'x-inertia': 'true' } }), { method: 'post' });
      act(() => vi.advanceTimersByTime(7000));
      expect(screen.getByText(words)).toBeInTheDocument();
      act(() => vi.advanceTimersByTime(2000));
      expect(screen.queryByText(words)).toBeNull();
    } finally {
      vi.useRealTimers();
    }
  });

  it('leaves the page as it is at a limit and at a failure of a load in the background, which hears of it, and shows every other refusal', async () => {
    const refused = (status: number) => () =>
      Promise.reject(
        new HttpResponseError(
          `Request failed with status ${status}`,
          {
            status,
            data: JSON.stringify({ ...page, component: 'Error', props: { errors: {}, status } }),
            headers: { 'x-inertia': 'true' },
          },
          PAGE,
        ),
      );
    const shown: string[] = [];
    const stopListening = router.on('beforeUpdate', (event) => {
      shown.push(event.detail.page.component);
    });
    const onHttpException = vi.fn();
    for (const status of [429, 500, 503]) {
      await visit(refused(status), { async: true, onHttpException });
    }
    expect(onHttpException).toHaveBeenCalledTimes(3);
    expect(shown).not.toContain('Error');

    await visit(refused(403), { async: true });
    stopListening();
    expect(shown).toContain('Error');
  });

  it.each([false, true])('leaves an error of the code to the console: the answer came (in the background: %s)', async (async) => {
    const bug = new TypeError('An error of the code');
    await visit(works, {
      async,
      onSuccess: () => {
        throw bug;
      },
    });

    expect(messages()).toBe(0);
    expect(left).toEqual([bug]);
  });

  it.each<[string, Request, Options]>([
    ['without a network', noNetwork, { onNetworkError: () => false }],
    ['with an empty answer', answers(502, ''), { onHttpException: () => false }],
  ])('says nothing for a visit %s that has its own message', async (_name, request, options) => {
    await visit(request, options);

    expect(messages()).toBe(0);
    expect(panel()).toBeNull();
  });

  it('leaves an answer with a text to Inertia', async () => {
    await visit(answers(500, '<p>An error</p>'));

    expect(messages()).toBe(0);
    expect(panel()).not.toBeNull();
  });
});

import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen } from '@testing-library/react';
import { HttpResponseError } from '@inertiajs/core';
import { http, router } from '@inertiajs/react';
import { apiRequest, AppDataProvider, setPageAccount, useAppData } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import { inWords } from '@/visit-action';
import { LostConnection } from './LostConnection';
import { PAGE_ACCOUNT_WORDS, PageOfAnotherAccount } from './PageOfAnotherAccount';

/*
 * What a person reads on a page of another account (ADR 0107), with the real router of Inertia: only the network is replaced
 */
const page = { component: 'Home', url: '/', version: 'spec', props: { errors: {} }, flash: {}, rescuedProps: [], rememberedState: {} };
const refusal = (name: string | null) => JSON.stringify({ message: 'Nothing was sent', metadata: { signed_in_as: name } });
const asked = vi.fn((_url: unknown, _options?: RequestInit) => Promise.resolve(new Response(refusal('Cem'), { status: 401 })));
const own: string[] = [];
const Chat = () => {
  const { showToast } = useAppData();
  return (
    <>
      <textarea defaultValue="Words of Ana" />
      <button onClick={() => showToast(own.map((summary) => ({ severity: 'error', summary })))}>Say it</button>
    </>
  );
};
const messages = () => screen.queryAllByText(PAGE_ACCOUNT_WORDS.detail);

beforeEach(() => {
  vi.stubGlobal('route', (name: string) => `/${name}`);
  vi.stubGlobal('fetch', asked);
  asked.mockClear();
  HTMLDialogElement.prototype.showModal = vi.fn();
  setPageAccount('ana');
  router.init({
    initialPage: page as never,
    resolveComponent: () => Promise.resolve(() => null) as never,
    swapComponent: () => Promise.resolve(),
  });
  render(
    <AppDataProvider>
      <Toaster />
      <LostConnection />
      <PageOfAnotherAccount />
      <Chat />
    </AppDataProvider>,
  );
});
afterEach(() => {
  setPageAccount(null);
  vi.unstubAllGlobals();
});

const refuseVisit = async (name: string | null, options: NonNullable<Parameters<typeof router.visit>[1]>) => {
  http.setClient({
    request: () => Promise.reject(new HttpResponseError('No', { status: 401, data: refusal(name), headers: {} }, '/there')),
  });
  await act(async () => {
    await new Promise<void>((resolve) => router.visit('/there', { ...options, onFinish: () => resolve() }));
  });
};

it('says who is signed in now, with one way on, and keeps the page', async () => {
  await act(() => apiRequest('post', '/api/words', null, 'Failed', {}));

  expect(screen.getByText('Cem').closest('p')).toHaveTextContent('You are signed in as Cem in this browser now');
  expect(screen.getByRole('link', { name: PAGE_ACCOUNT_WORDS.goOnAs('Cem') })).toHaveAttribute('href', window.location.href);
  expect(screen.getByRole('textbox')).toHaveValue('Words of Ana');

  // Another press says it again in the place of the first message
  await act(() => apiRequest('post', '/api/words', null, 'Failed', {}));
  expect(messages()).toHaveLength(1);

  // The account of the page is signed in again
  asked.mockImplementationOnce(() => Promise.resolve(new Response(null, { status: 204 })));
  await act(() => apiRequest('get', '/api/words', null, 'Failed'));
  expect(messages()).toHaveLength(0);
});

it('says it once when the action has a message of its own, and not the messages about something else', async () => {
  const refused = await act(() => apiRequest('post', '/api/words', null, 'Failed', {}));
  own.splice(0, own.length, refused.message, 'The image is too large');
  fireEvent.click(screen.getByRole('button', { name: 'Say it' }));

  expect(screen.getAllByRole('listitem').map((item) => item.querySelector('p')?.textContent)).toEqual([
    expect.stringContaining('You are signed in as'),
    'The image is too large',
  ]);
});

it('leads to the sign-in when nobody is signed in, and then back to this page', async () => {
  asked.mockImplementationOnce(() => Promise.resolve(new Response(refusal(null), { status: 401 })));
  await act(() => apiRequest('get', '/api/words', null, 'Failed'));

  expect(screen.getByText(PAGE_ACCOUNT_WORDS.signedOut)).toBeInTheDocument();
  expect(screen.getByRole('link', { name: PAGE_ACCOUNT_WORDS.signIn })).toHaveAttribute('href', '/login');
  // The page asks for itself once, as a visitor
  expect(asked.mock.calls.at(-1)).toEqual([window.location.href, { headers: { Accept: 'text/html' } }]);
});

it.each([
  ['a form', { method: 'post', ...inWords('save the post') }],
  ['a load that nobody asked for', { async: true, only: ['posts'] }],
] as const)('says it one time for %s, without a panel and without a success', async (_name, options) => {
  const onSuccess = vi.fn();
  const onHttpException = vi.fn();
  await refuseVisit('Cem', { ...options, only: 'only' in options ? [...options.only] : [], onSuccess, onHttpException });

  expect(messages()).toHaveLength(1);
  expect(screen.getAllByRole('alert')).toHaveLength(1);
  expect(onSuccess).not.toHaveBeenCalled();
  expect(onHttpException).not.toHaveBeenCalled();
  expect(document.querySelector('dialog')).toBeNull();
});

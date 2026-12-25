import { afterAll, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { http, router } from '@inertiajs/react';
import { startItemsInAddresses, withItemHash } from './item-in-address';

/*
 * The comment or the message of an address is in view after the sign-in (#1393), with the real router of Inertia: only the
 * network is replaced, and the page is one element. jsdom has no layout: the calls that move the page are what this spec sees.
 */

const POST = '/community/c/space/s/post/p';
const ROOM = '/community/c/space/chat';

function pageAt(url: string) {
  return { component: url, url, version: 'spec', props: { errors: {} }, flash: {}, rescuedProps: [], rememberedState: {} };
}

// The address of the page that the server answers for the next visit
let answer = '';

// The address that the browser had when the page was shown
let shownAt = '';

const scrollTo = vi.fn();
const scrollIntoView = vi.fn();

let stop: () => void = () => undefined;

async function signIn(url: string): Promise<void> {
  answer = url;
  shownAt = '';
  await new Promise<void>((resolve) => router.post('/login', {}, { onFinish: () => resolve() }));
  await vi.waitFor(() => expect(shownAt).not.toBe(''));
  // Inertia moves the page to the "#" in the next turn
  await new Promise((resolve) => setTimeout(resolve, 0));
}

beforeAll(async () => {
  window.history.replaceState(null, '', '/login');
  http.setClient({
    request: () => Promise.resolve({ status: 200, headers: { 'x-inertia': 'true' }, data: JSON.stringify(pageAt(answer)) }),
  });
  window.scrollTo = scrollTo;
  Element.prototype.scrollIntoView = scrollIntoView;

  stop = startItemsInAddresses();
  router.init({
    initialPage: pageAt('/login'),
    resolveComponent: (name) => Promise.resolve(name),
    swapComponent: () => {
      shownAt = `${window.location.pathname}${window.location.search}${window.location.hash}`;
      document.body.innerHTML = '<article id="comment-k1"></article><article id="message-m1"></article><article id="message-m2"></article>';

      return Promise.resolve();
    },
  });
  await vi.waitFor(() => expect(shownAt).toBe('/login'));
});

beforeEach(() => {
  window.history.replaceState(window.history.state, '', '/login');
  scrollTo.mockClear();
  scrollIntoView.mockClear();
});

afterAll(() => stop());

describe('the item that the address of a page names', () => {
  it.each([
    ['a comment', `${POST}?comment=k1`, `${POST}?comment=k1#comment-k1`, 'comment-k1'],
    ['a message of a chat', `${ROOM}?message=m1`, `${ROOM}?message=m1#message-m1`, 'message-m1'],
    ['a message of a thread', `${ROOM}?thread=m0&message=m1`, `${ROOM}?thread=m0&message=m1#message-m1`, 'message-m1'],
  ])('is in view after the sign-in: %s', async (_name, url, address, element) => {
    await signIn(url);

    // The page reads its address when it starts: the "#" is there before
    expect(shownAt).toBe(address);
    expect(scrollIntoView.mock.contexts).toEqual([document.getElementById(element)]);
    expect(scrollTo).not.toHaveBeenCalled();
  });

  it('shows the top of a page whose address names no item', async () => {
    await signIn(POST);

    expect(shownAt).toBe(POST);
    expect(scrollTo).toHaveBeenCalledWith(0, 0);
    expect(scrollIntoView).not.toHaveBeenCalled();
  });

  it('is in view when the visit starts on the page of the item: a chat, and a message of it', async () => {
    window.history.replaceState(window.history.state, '', ROOM);

    // Not the message of the next test: that one starts on an address that no test opened before
    await signIn(`${ROOM}?message=m2`);

    expect(shownAt).toBe(`${ROOM}?message=m2#message-m2`);
  });

  it('keeps the address of a page that loads again', async () => {
    // The reader opened the address without "#", or a chat took the "#" away once its message was read
    window.history.replaceState(window.history.state, '', `${ROOM}?message=m1`);

    await signIn(`${ROOM}?message=m1`);

    expect(shownAt).toBe(`${ROOM}?message=m1`);
  });
});

describe('withItemHash', () => {
  it.each([
    [`${POST}?comment=k1`, `${POST}?comment=k1#comment-k1`],
    // An address with a "#" says itself where it goes
    [`${POST}?comment=k1#comment-k2`, `${POST}?comment=k1#comment-k2`],
    [`${POST}?comment=`, `${POST}?comment=`],
    [`${ROOM}?thread=m0`, `${ROOM}?thread=m0`],
    [POST, POST],
    [`${POST}?comment=a%22b`, `${POST}?comment=a%22b#comment-a%22b`],
  ])('%s', (address, expected) => {
    expect(withItemHash(address)).toBe(expected);
  });
});

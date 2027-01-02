import type { ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { Author, Comment, Community, Space } from '@knowii/common';
import { AppDataProvider, KEPT_TEXT_WRITE_INTERVAL_MS, REFUSAL_WORDS, TEXT_KEY_HEADER } from '@knowii/common';
import { ChatSpace } from '@/Components/Chat/ChatSpace';
import { CommentSection } from '@/Components/Comments/CommentSection';
import { ConversationView } from '@/Components/Messages/ConversationView';
import { NewConversationDialog } from '@/Components/Messages/NewConversationDialog';
import { PostComposer } from '@/Components/Posts/PostComposer';
import { CreateResourceDialog } from '@/Components/Resources/CreateResourceDialog';
import { Toaster } from '@/Components/ui';
import { WithModerationRules } from '@/test-utils/moderation-rules';
import { forgetTypedTexts } from '@/typed-texts';

/*
 * The forms that save a new text, from the press to the request (#1981): each try of one text has one key
 */

vi.mock('@inertiajs/react', async (original) => ({
  ...(await original<object>()),
  router: (await import('@/test-utils/fake-router')).fakeRouter,
  usePage: () => ({ props: { auth: { user: { cuid: 'ada1' } } }, url: '/' }),
}));

// Whole forms for each case, on a machine that can be busy
vi.setConfig({ testTimeout: 15_000 });

const SAVED = 'Your first text is already saved, and this one is not.';
const community = { cuid: 'c1', slug: 'tests', name: 'Tests', is_member: true } as Community;
const space = (type: string) => ({ cuid: 's1', slug: 'general', name: 'General', type }) as Space;
const ada: Author = { cuid: 'ada', name: 'Ada', username: 'ada' };
const me: Author = { cuid: 'ada1', name: 'Me', username: 'me' };
const first = { cuid: 'x1', body: 'First', body_html: '<p>First</p>', edited_at: null, deleted_at: null, author: ada, parent_cuid: null };
const comments = [{ ...first, replies: [], created_at: new Date(), updated_at: new Date() } as Comment];

interface Form {
  form: ReactNode;
  field: () => HTMLElement;
  /**
   * The button. Without it, Enter in the field sends
   */
  button?: string;
  opens?: string;
  /**
   * What the page reads to show the text that an earlier try saved
   */
  reads?: string;
}

const section = (
  <CommentSection
    readers={null}
    community={community}
    subject={{ communityCuid: 'c1', spaceCuid: 's1', postCuid: 'p1' }}
    initialComments={comments}
    currentUserCuid="ada1"
    canComment
    canModerate={false}
  />
);
// In one go: letter by letter takes long on a busy machine
const write = async (field: HTMLElement, text: string) => {
  await userEvent.click(field);
  await userEvent.paste(text);
};
const box = (name: string) => () => screen.getByRole('textbox', { name });
const composer = (onSavedBefore = vi.fn()) => (
  <PostComposer
    open
    readers={null}
    communityCuid="c1"
    spaceCuid="s1"
    spaceName="General"
    onClose={vi.fn()}
    onSaved={vi.fn()}
    onSavedBefore={onSavedBefore}
  />
);

const forms: Record<string, Form> = {
  'a comment': { form: section, field: box('Write a comment'), button: 'Comment', reads: '/comments?' },
  'a reply': { form: section, opens: 'Reply to Ada', field: box('Reply to Ada'), button: 'Reply', reads: '/comments?' },
  'a chat message': {
    form: (
      <ChatSpace
        community={community}
        space={space('chat')}
        initialMessages={[]}
        hasMore={false}
        firstUnreadCuid={null}
        currentUserCuid="ada1"
        canWrite
        canReact
        presenceEnabled={false}
        showsOnlineStatus
      />
    ),
    field: box('Message General'),
    reads: '/messages/saved1',
  },
  'a direct message': {
    form: (
      <ConversationView
        communityCuid="c1"
        communitySlug="tests"
        conversation={{
          cuid: 'k1',
          is_direct: true,
          participants: [me, ada],
          last_message: null,
          last_message_at: new Date(),
          unread_count: 0,
          created_at: new Date(),
        }}
        messages={{ items: [], has_more: false, first_unread_cuid: null }}
        currentUserCuid="ada1"
        canSend
        blockedByMe={false}
        directMessagesEnabled
        showsOnlineStatus
      />
    ),
    field: box('Message Ada'),
    reads: '/messages/saved1',
  },
  'a first direct message': {
    form: (
      <NewConversationDialog open communityCuid="c1" currentUserCuid="ada1" initialMembers={[ada]} onClose={vi.fn()} onStarted={vi.fn()} />
    ),
    field: box('Message'),
    button: 'Send',
  },
  'a resource': {
    form: (
      <CreateResourceDialog
        open
        communityCuid="c1"
        space={space('resources')}
        readers={null}
        onClose={vi.fn()}
        onResourceCreated={vi.fn()}
      />
    ),
    field: box('Link'),
    button: 'Add',
  },
};

describe('a text that goes out again after a lost answer (#1981)', () => {
  let posts: string[];
  let reads: string[];
  let answer: () => Promise<Response>;
  const noAnswer = () => Promise.reject(new TypeError('Failed to fetch'));
  const conflict = () =>
    Promise.resolve(
      new Response(JSON.stringify({ category: 'business', message: SAVED, metadata: { saved_cuid: 'saved1' } }), { status: 409 }),
    );
  const show = (form: ReactNode) =>
    render(
      <AppDataProvider>
        {form}
        <Toaster />
      </AppDataProvider>,
      { wrapper: WithModerationRules },
    );
  const open = async ({ form, opens }: Form) => {
    show(form);
    if (opens !== undefined) {
      await userEvent.click(screen.getByRole('button', { name: opens }));
    }
  };
  const press = ({ field, button }: Form) =>
    button === undefined
      ? userEvent.type(field(), '{Enter}')
      : userEvent.click(within(field().closest('[role="dialog"]') ?? field().closest('form')!).getByRole('button', { name: button }));
  const sent = async (count: number, words: string) => {
    await waitFor(() => expect(posts).toHaveLength(count));
    expect((await screen.findAllByText(words)).length).toBeGreaterThan(0);
  };

  const publish = () => userEvent.click(screen.getByRole('button', { name: 'Publish' }));
  const writePost = async () => {
    await write(await screen.findByLabelText('Title'), 'A post');
    await write(box('Post')(), 'Hello');
  };

  beforeEach(() => {
    [posts, reads, answer] = [[], [], noAnswer];
    window.localStorage.clear();
    forgetTypedTexts();
    Element.prototype.scrollIntoView = vi.fn();
    vi.stubGlobal('fetch', (url: string, { method, headers }: { method: string; headers: Record<string, string> }) => {
      if (method !== 'POST') {
        reads.push(url);
        return Promise.resolve(new Response('{}', { status: 404 }));
      }
      posts.push(headers[TEXT_KEY_HEADER] ?? 'none');
      return answer();
    });
  });

  afterEach(() => vi.unstubAllGlobals());

  it.each(Object.entries(forms))('%s keeps its key, also with another word, until the server says that it is saved', async (_name, one) => {
    await open(one);
    await write(one.field(), 'https://example.com/a');
    await press(one);
    await sent(1, REFUSAL_WORDS.noAnswer);

    await write(one.field(), '-and-more');
    answer = conflict;
    reads = [];
    await press(one);
    await sent(2, SAVED);
    expect(one.field()).toHaveValue('https://example.com/a-and-more');
    if (one.reads !== undefined) {
      await waitFor(() => expect(reads.filter((url) => url.includes(one.reads ?? ''))).not.toEqual([]));
    }

    await press(one);
    await waitFor(() => expect(posts).toHaveLength(3));
    expect(posts[0]).toMatch(/^[0-9a-f]{32}$/);
    expect(posts[1]).toBe(posts[0]);
    expect(posts[2]).not.toBe(posts[0]);
  });

  it.each(Object.entries(forms))('%s that the person writes in the emptied field has a key of its own', async (_name, one) => {
    await open(one);
    await write(one.field(), 'https://example.com/a');
    await press(one);
    await sent(1, REFUSAL_WORDS.noAnswer);

    await userEvent.clear(one.field());
    await write(one.field(), 'https://example.com/a');
    await press(one);
    await waitFor(() => expect(posts).toHaveLength(2));
    expect(posts[1]).not.toBe(posts[0]);
  });

  it.each(['a comment', 'a chat message'])(
    '%s that the person writes while the one before is on its way has a key of its own',
    async (name) => {
      const one = forms[name]!;
      let fails: () => void = () => undefined;
      answer = () => new Promise((_resolve, reject) => (fails = () => reject(new TypeError('Failed to fetch'))));
      await open(one);
      await userEvent.type(one.field(), 'yes');
      await press(one);
      await waitFor(() => expect(posts).toHaveLength(1));
      await userEvent.clear(one.field());
      await userEvent.type(one.field(), 'yes');
      fails();
      await sent(1, REFUSAL_WORDS.noAnswer);

      await press(one);
      await waitFor(() => expect(posts).toHaveLength(2));
      expect(posts[1]).not.toBe(posts[0]);
    },
  );

  it('a resource after "Reset" has a key of its own', async () => {
    const one = forms['a resource']!;
    await open(one);
    await write(one.field(), 'https://example.com/a');
    await press(one);
    await sent(1, REFUSAL_WORDS.noAnswer);

    await userEvent.click(screen.getByRole('button', { name: 'Reset' }));
    await write(one.field(), 'https://example.com/a');
    await press(one);
    await waitFor(() => expect(posts).toHaveLength(2));
    expect(posts[1]).not.toBe(posts[0]);
  });

  it('a post that the person writes in the emptied form has a key of its own', async () => {
    show(composer());
    await writePost();
    await publish();
    await sent(1, REFUSAL_WORDS.noAnswer);

    await userEvent.clear(screen.getByLabelText('Title'));
    await userEvent.clear(box('Post')());
    await writePost();
    cleanup();
    show(composer());
    expect(await screen.findByText(NOT_SENT)).toBeInTheDocument();
    await publish();
    await waitFor(() => expect(posts).toHaveLength(2));
    expect(posts[1]).not.toBe(posts[0]);
  });

  it('a comment gives the reason after the first text is in the page', async () => {
    show(section);
    answer = conflict;
    let end: (answered: Response) => void = () => undefined;
    const fetched = globalThis.fetch;
    vi.stubGlobal('fetch', (url: string, init: { method: string; headers: Record<string, string> }) =>
      init.method === 'POST' ? fetched(url, init) : new Promise<Response>((resolve) => (end = resolve)),
    );
    await userEvent.type(box('Write a comment')(), 'Hello');
    await userEvent.click(screen.getByRole('button', { name: 'Comment' }));
    await waitFor(() => expect(posts).toHaveLength(1));
    await new Promise((resolve) => setTimeout(resolve, 50));
    expect(screen.queryByText(new RegExp(SAVED))).toBeNull();

    end(new Response('{}', { status: 404 }));
    expect(await screen.findByText(new RegExp(SAVED))).toBeInTheDocument();
  });

  it('a reply is open again when the person left and came back before the first text was in the page', async () => {
    const reply = forms['a reply']!;
    await open(reply);
    answer = conflict;
    const waiting: Array<(answered: Response) => void> = [];
    const fetched = globalThis.fetch;
    vi.stubGlobal('fetch', (url: string, init: { method: string; headers: Record<string, string> }) =>
      init.method === 'POST' ? fetched(url, init) : new Promise<Response>((resolve) => waiting.push(resolve)),
    );
    await userEvent.type(reply.field(), 'Hello');
    await press(reply);
    await waitFor(() => expect(waiting).toHaveLength(1));
    cleanup();

    show(section);
    expect(screen.queryByRole('textbox', { name: 'Reply to Ada' })).toBeNull();
    const later: string[] = [];
    vi.stubGlobal('fetch', (url: string) => {
      later.push(url);
      return Promise.resolve(new Response('{}', { status: 404 }));
    });
    waiting.forEach((resolve) => resolve(new Response('{}', { status: 404 })));
    expect(await screen.findByRole('textbox', { name: 'Reply to Ada' })).toHaveValue('Hello');
    // The page of now loads the first text
    await waitFor(() => expect(later.filter((url) => url.includes('/comments?'))).not.toEqual([]));
  });

  it('a comment keeps its key when the person leaves the page and comes back', async () => {
    show(section);
    await userEvent.type(box('Write a comment')(), 'Hello');
    await userEvent.click(screen.getByRole('button', { name: 'Comment' }));
    await sent(1, REFUSAL_WORDS.noAnswer);
    cleanup();

    show(section);
    await userEvent.click(screen.getByRole('button', { name: 'Comment' }));
    await waitFor(() => expect(posts).toHaveLength(2));
    expect(posts[1]).toBe(posts[0]);
  });

  const NOT_SENT = 'We kept the text that you did not send.';
  const WAS_SENT = 'We kept this text. Look whether it is published already.';
  it('a post keeps its key after a reload, and a second post gets its own', async () => {
    show(composer());
    await writePost();
    await publish();
    await sent(1, REFUSAL_WORDS.noAnswer);
    cleanup();

    const onSavedBefore = vi.fn();
    show(composer(onSavedBefore));
    await waitFor(() => expect(box('Post')()).toHaveValue('Hello'));
    expect(screen.getByText(WAS_SENT)).toBeInTheDocument();
    answer = conflict;
    await publish();
    await sent(2, SAVED);
    expect(onSavedBefore).toHaveBeenCalledExactlyOnceWith('saved1');
    cleanup();

    show(composer());
    expect(await screen.findByText(NOT_SENT)).toBeInTheDocument();
    await publish();
    await waitFor(() => expect(posts).toHaveLength(3));
    expect(posts[1]).toBe(posts[0]);
    expect(posts[2]).not.toBe(posts[0]);
  });

  it('a post after "Discard" has a key of its own, and nothing says that it is sent', async () => {
    show(composer());
    await writePost();
    await publish();
    await sent(1, REFUSAL_WORDS.noAnswer);
    cleanup();

    show(composer());
    const discard = await screen.findByRole('button', { name: 'Discard' });
    await publish();
    await sent(2, REFUSAL_WORDS.noAnswer);
    await userEvent.click(discard);
    await writePost();
    cleanup();
    show(composer());
    expect(await screen.findByText(NOT_SENT)).toBeInTheDocument();
    await publish();
    await waitFor(() => expect(posts).toHaveLength(3));
    expect(posts[1]).toBe(posts[0]);
    expect(posts[2]).not.toBe(posts[0]);
  });

  it('a post whose answer comes after the person left changes nothing that they wrote since', async () => {
    let fails: () => void = () => undefined;
    answer = () => new Promise((_resolve, reject) => (fails = () => reject(new TypeError('Failed to fetch'))));
    show(composer());
    await writePost();
    await publish();
    await waitFor(() => expect(posts).toHaveLength(1));
    cleanup();

    show(composer());
    await waitFor(() => expect(box('Post')()).toHaveValue('Hello'));
    await write(box('Post')(), ', and more');
    const kept = () => Object.values({ ...window.localStorage }).join();
    await waitFor(() => expect(kept()).toContain('Hello, and more'), { timeout: 5_000 });
    fails();
    await new Promise((resolve) => setTimeout(resolve, KEPT_TEXT_WRITE_INTERVAL_MS + 300));
    expect(kept()).toContain('Hello, and more');
  });

  const refusal = (status: number) => () => Promise.resolve(new Response('{}', { status }));
  it.each<[string, string, Array<() => Promise<Response>>]>([
    ['is not sent', NOT_SENT, []],
    ['gets a refusal', NOT_SENT, [refusal(429)]],
    ['waits for its answer', WAS_SENT, [() => new Promise<Response>(() => undefined)]],
    ['has no answer', WAS_SENT, [noAnswer]],
    ['gets the page of a proxy', WAS_SENT, [refusal(502)]],
    ['has no answer, and then gets a refusal', WAS_SENT, [noAnswer, refusal(429)]],
  ])('a kept post that %s says "%s"', async (_name, words, answers) => {
    show(composer());
    await writePost();
    for (const [index, one] of answers.entries()) {
      answer = one;
      await publish();
      await waitFor(() => expect(posts).toHaveLength(index + 1));
      if (one !== answers.at(-1) || index > 0 || words === NOT_SENT) {
        await waitFor(() => expect(screen.getByRole('button', { name: 'Publish' })).toBeEnabled());
      }
    }
    cleanup();

    show(composer());
    expect(await screen.findByText(words)).toBeInTheDocument();
  });
});

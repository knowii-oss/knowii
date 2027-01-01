import type { ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { Author, Comment, Community, Space } from '@knowii/common';
import { AppDataProvider, REFUSAL_WORDS, TEXT_KEY_HEADER } from '@knowii/common';
import { ChatSpace } from '@/Components/Chat/ChatSpace';
import { CommentSection } from '@/Components/Comments/CommentSection';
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

const SAVED = 'Your first try was saved, with the words of that moment.';
const community = { cuid: 'c1', slug: 'tests', name: 'Tests', is_member: true } as Community;
const space = (type: string) => ({ cuid: 's1', slug: 'general', name: 'General', type }) as Space;
const ada: Author = { cuid: 'ada', name: 'Ada', username: 'ada' };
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
  const sent = async (count: number, words: string) => {
    await waitFor(() => expect(posts).toHaveLength(count));
    expect((await screen.findAllByText(words)).length).toBeGreaterThan(0);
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
    show(one.form);
    if (one.opens !== undefined) {
      await userEvent.click(screen.getByRole('button', { name: one.opens }));
    }
    const press = () =>
      one.button === undefined
        ? userEvent.type(one.field(), '{Enter}')
        : userEvent.click(
            within(one.field().closest('[role="dialog"]') ?? one.field().closest('form')!).getByRole('button', { name: one.button }),
          );
    await userEvent.type(one.field(), 'https://example.com/a');
    await press();
    await sent(1, REFUSAL_WORDS.noAnswer);

    await userEvent.type(one.field(), '-and-more');
    answer = conflict;
    reads = [];
    await press();
    await sent(2, SAVED);
    expect(one.field()).toHaveValue('https://example.com/a-and-more');
    if (one.reads !== undefined) {
      await waitFor(() => expect(reads.filter((url) => url.includes(one.reads ?? ''))).not.toEqual([]));
    }

    await press();
    await waitFor(() => expect(posts).toHaveLength(3));
    expect(posts[0]).toMatch(/^[0-9a-f]{32}$/);
    expect(posts[1]).toBe(posts[0]);
    expect(posts[2]).not.toBe(posts[0]);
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

  it('a post keeps its key after a reload, and a second post gets its own', async () => {
    const publish = () => userEvent.click(screen.getByRole('button', { name: 'Publish' }));
    show(composer());
    await userEvent.type(await screen.findByLabelText('Title'), 'A post');
    await userEvent.type(box('Post')(), 'Hello');
    await publish();
    await sent(1, REFUSAL_WORDS.noAnswer);
    cleanup();

    const onSavedBefore = vi.fn();
    show(composer(onSavedBefore));
    await waitFor(() => expect(box('Post')()).toHaveValue('Hello'));
    answer = conflict;
    await publish();
    await sent(2, SAVED);
    expect(onSavedBefore).toHaveBeenCalledExactlyOnceWith('saved1');
    cleanup();

    show(composer());
    await publish();
    await waitFor(() => expect(posts).toHaveLength(3));
    expect(posts[1]).toBe(posts[0]);
    expect(posts[2]).not.toBe(posts[0]);
  });
});

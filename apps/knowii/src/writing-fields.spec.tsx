import type { ReactNode } from 'react';
import { useState } from 'react';
import { readdirSync, readFileSync } from 'node:fs';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { Page, Post } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { ChatComposer } from '@/Components/Chat/ChatComposer';
import { CommentForm } from '@/Components/Comments/CommentForm';
import { NewConversationDialog } from '@/Components/Messages/NewConversationDialog';
import { PostComposer } from '@/Components/Posts/PostComposer';
import { PageEditor } from '@/Components/SpacePages/PageEditor';
import { Toaster } from '@/Components/ui';
import { typedText } from '@/typed-texts';

/*
 * The rules of each form around a `MarkdownEditor` (#1581): an image or a video that waits in the box does not stay behind in silence.
 * The button that sends is off and the form says why, and no way out loses it without a question. A new form gets a row here.
 */

const visits = vi.hoisted(() => new Set<(event: Event & { detail: object }) => void>());
vi.mock('ziggy-js', () => ({ useRoute: () => (name: string) => `/${name}` }));
vi.mock('@inertiajs/react', () => ({
  router: {
    on: (_event: string, listener: (event: Event & { detail: object }) => void) => {
      visits.add(listener);
      return () => visits.delete(listener);
    },
    visit: vi.fn(),
  },
  usePage: () => ({ props: { auth: { user: { cuid: 'ada1' } } }, url: '/' }),
  Link: ({ children, href }: { children: ReactNode; href: string }) => <a href={href}>{children}</a>,
}));

const sent = vi.fn(() => Promise.resolve({ ok: false as const, status: 500, message: 'Not now', errors: {} }));
const closed = vi.fn();
const place = { communityCuid: 'c', spaceCuid: 's', spaceName: 'Talk', onSaved: vi.fn(), onClose: closed, open: true };
const post = { cuid: 'p1', title: 'Hello', body: 'Old', slug: 'hello' } as Post;
const page = { cuid: 'g1', title: 'Hello', body: 'Old', slug: 'hello', updated_at: '2026-12-01T00:00:00Z' } as unknown as Page;

interface Row {
  /** The file with the `MarkdownEditor` */
  file: string;
  form: ReactNode;
  /** The name of the button, and what the words say that it does */
  button: string;
  verb: string;
  /** "Cancel" of the form. Absent: the form stays */
  closes?: true;
  /** A link of the page can be pressed while the form is open */
  inPage?: true;
  /** A long text: its field starts higher */
  tall?: true;
  /** What a person writes in the title and in the text */
  title?: string;
}

const FORMS: Record<string, Row> = {
  'a comment': {
    file: 'Comments/CommentForm.tsx',
    form: <CommentForm communityCuid="c" label="Write a comment" submitLabel="Comment" onSubmit={() => sent().then(() => 'Not now')} />,
    button: 'Comment',
    verb: 'send',
    inPage: true,
  },
  'a reply': {
    file: 'Comments/CommentForm.tsx',
    form: (
      <CommentForm
        communityCuid="c"
        label="Reply to Ada"
        submitLabel="Reply"
        onSubmit={() => sent().then(() => 'Not now')}
        onCancel={closed}
      />
    ),
    button: 'Reply',
    verb: 'send',
    closes: true,
    inPage: true,
  },
  'the edit of a comment': {
    file: 'Comments/CommentForm.tsx',
    form: (
      <CommentForm
        communityCuid="c"
        label="Edit your comment"
        submitLabel="Save"
        initialBody="Old"
        onSubmit={() => sent().then(() => 'Not now')}
        onCancel={closed}
      />
    ),
    button: 'Save',
    verb: 'save',
    closes: true,
    inPage: true,
  },
  'a post': {
    file: 'Posts/PostComposer.tsx',
    tall: true,
    form: <PostComposer {...place} />,
    button: 'Publish',
    verb: 'publish',
    closes: true,
    title: 'Hello',
  },
  'the edit of a post': {
    file: 'Posts/PostComposer.tsx',
    tall: true,
    form: <PostComposer {...place} post={post} />,
    button: 'Save',
    verb: 'save',
    closes: true,
  },
  'a page': {
    file: 'SpacePages/PageEditor.tsx',
    tall: true,
    form: <PageEditor {...place} />,
    button: 'Create',
    verb: 'create the page',
    closes: true,
    title: 'Hello',
  },
  'a lesson': {
    file: 'SpacePages/PageEditor.tsx',
    tall: true,
    form: <PageEditor {...place} mode="lesson" />,
    button: 'Create',
    verb: 'create the lesson',
    closes: true,
    title: 'Hello',
  },
  'the edit of a page': {
    file: 'SpacePages/PageEditor.tsx',
    tall: true,
    form: <PageEditor {...place} page={page} />,
    button: 'Save',
    verb: 'save',
    closes: true,
  },
  'a first message': {
    file: 'Messages/NewConversationDialog.tsx',
    form: (
      <NewConversationDialog
        open
        communityCuid="c"
        currentUserCuid="ada1"
        initialMembers={[{ cuid: 'b', name: 'Bob', username: 'bob' }]}
        onClose={closed}
        onStarted={vi.fn()}
      />
    ),
    button: 'Send',
    verb: 'send',
    closes: true,
  },
  'a chat message': {
    file: 'Chat/ChatComposer.tsx',
    form: <ChatComposer id="m" communityCuid="c" label="Message General" onSend={() => sent().then(() => false)} />,
    button: 'Send',
    verb: 'send',
    inPage: true,
  },
  'the edit of a chat message': {
    file: 'Chat/ChatComposer.tsx',
    form: <EditOfMessage />,
    button: 'Save',
    verb: 'save',
    closes: true,
    inPage: true,
  },
};

// Its own text each time: the words of one test are not in the next one
function EditOfMessage() {
  const [text] = useState(() => typedText('Old'));
  return (
    <ChatComposer
      id="m"
      communityCuid="c"
      label="Edit your message"
      submitLabel="Save"
      text={text}
      onSend={() => sent().then(() => false)}
      onCancel={closed}
    />
  );
}

// Long forms with their own button and their own words: they have the look of the field only
const WITHOUT_A_ROW = ['Events/EventForm.tsx', 'Spaces/LockScreenForm.tsx'];

const show = async ({ form, button, title }: Row) => {
  render(
    <AppDataProvider>
      <Toaster />
      {form}
    </AppDataProvider>,
  );
  const send = await screen.findByRole('button', { name: button });
  if (title !== undefined) {
    await userEvent.type(screen.getByRole('textbox', { name: 'Title' }), title);
  }
  const field = document.querySelector<HTMLTextAreaElement>('textarea[aria-autocomplete], textarea') as HTMLTextAreaElement;
  await userEvent.type(field, 'New words');
  return { field, send };
};

const addImage = () =>
  userEvent.upload(document.querySelector('input[type=file]') as HTMLInputElement, new File(['x'], 'a.png', { type: 'image/png' }));

const asksBeforeReload = () => {
  const event = new Event('beforeunload', { cancelable: true });
  window.dispatchEvent(event);
  return event.defaultPrevented;
};

const pressLink = () => {
  const event = Object.assign(new Event('before', { cancelable: true }), {
    detail: { visit: { url: new URL('http://localhost/home'), only: [], except: [], method: 'get' } },
  });
  visits.forEach((listener) => listener(event));
  return event.defaultPrevented;
};

beforeEach(() => {
  vi.restoreAllMocks();
  sent.mockClear();
  closed.mockClear();
  window.localStorage.clear();
  URL.createObjectURL = () => 'blob:a';
  URL.revokeObjectURL = () => undefined;
  vi.spyOn(knowiiApiClient.communities.posts, 'create').mockImplementation(sent);
  vi.spyOn(knowiiApiClient.communities.posts, 'update').mockImplementation(sent);
  vi.spyOn(knowiiApiClient.communities.pages, 'create').mockImplementation(sent);
  vi.spyOn(knowiiApiClient.communities.pages, 'update').mockImplementation(sent);
  vi.spyOn(knowiiApiClient.communities.conversations, 'start').mockImplementation(sent);
});

it('has a row for each form around a `MarkdownEditor`', () => {
  const root = `${import.meta.dirname}/`;
  const forms = ['Components/', 'Layouts/', 'Pages/']
    .flatMap((folder) =>
      readdirSync(root + folder, { recursive: true, encoding: 'utf8' }).map((file) => folder + file.replaceAll('\\', '/')),
    )
    .filter((file) => file.endsWith('.tsx') && !/^Components\/ui\/|\.(spec|stories)\.tsx$/.test(file))
    // The word, not the tag: an import can give the editor another name
    .filter((file) => /\bMarkdownEditor\b/.test(readFileSync(root + file, 'utf8')))
    .map((file) => file.replace(/^Components\//, ''));
  expect(forms.sort()).toEqual([...new Set(Object.values(FORMS).map(({ file }) => file)), ...WITHOUT_A_ROW].sort());
});

describe.each(Object.entries(FORMS))('%s', (_name, row) => {
  it('has a label that a person sees, and one for screen readers in a chat', async () => {
    const { field } = await show(row);
    if (row.file.startsWith('Chat/')) {
      expect(field).toHaveAccessibleName();
    } else {
      expect(field.labels?.[0]).toBeVisible();
      expect(field.labels?.[0]).not.toHaveClass('sr-only');
    }
  });

  it('does not go out while an image or a video waits, and says why', async () => {
    const { field, send } = await show(row);
    expect(send).toBeEnabled();
    expect(field.parentElement?.className.includes('[--field-min:min(8rem,30dvh)]')).toBe(row.tall === true);

    await addImage();
    expect(send).toBeDisabled();
    expect(field).toHaveAccessibleDescription(`Insert the image or remove it, then ${row.verb}.`);
    expect(screen.getAllByRole('status').map((status) => status.textContent)).toContain(`Insert the image or remove it, then ${row.verb}.`);
    field.focus();
    await userEvent.keyboard('{Enter}{Control>}{Enter}{/Control}');
    // Whatever sends the form of a comment: its button is not the only lock
    if (row.file.startsWith('Comments/') && field.form) {
      fireEvent.submit(field.form);
      await act(() => new Promise((resolve) => setTimeout(resolve)));
    }
    expect(sent).not.toHaveBeenCalled();

    await userEvent.click(screen.getByRole('button', { name: 'Remove the image' }));
    expect(send).toBeEnabled();
    await userEvent.click(screen.getByRole('button', { name: 'Add a video' }));
    await userEvent.type(screen.getByRole('textbox', { name: /^Video address/ }), 'https://youtu.be/x');
    expect(send).toBeDisabled();
    expect(field).toHaveAccessibleDescription(`Insert the video or remove it, then ${row.verb}.`);
  });

  it('keeps the words that the server refuses', async () => {
    const { field, send } = await show(row);
    const words = field.value;
    await userEvent.click(send);
    await waitFor(() => expect(sent).toHaveBeenCalledOnce());
    await waitFor(() => expect(send).toBeEnabled());
    expect(field).toBeVisible();
    expect(field).toHaveValue(words);
  });

  it('asks before a reload loses an image that waits, and before a link of the page does', async () => {
    const { field } = await show(row);
    await userEvent.clear(field);
    await addImage();
    expect(asksBeforeReload()).toBe(true);
    // A dialog covers the links
    expect(pressLink()).toBe(row.inPage === true);
  });

  if (row.closes) {
    it('asks before "Cancel" loses an image, also when nothing else changed', async () => {
      render(<AppDataProvider>{row.form}</AppDataProvider>);
      await screen.findByRole('button', { name: row.button });
      await addImage();
      await userEvent.click(screen.getByRole('button', { name: 'Cancel' }));
      expect(await screen.findByRole('dialog', { name: 'Discard your text?' })).toBeInTheDocument();
      expect(closed).not.toHaveBeenCalled();
    });

    it('asks before "Cancel" loses an image that waits', async () => {
      const { field } = await show(row);
      await userEvent.clear(field);
      await addImage();
      await userEvent.click(screen.getByRole('button', { name: 'Cancel' }));
      const question = await screen.findByRole('dialog', { name: 'Discard your text?' });
      expect(closed).not.toHaveBeenCalled();
      await userEvent.click(within(question).getByRole('button', { name: 'Keep writing' }));
      await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Discard your text?' })).toBeNull());
      expect(screen.getByRole('button', { name: 'Remove the image' })).toBeInTheDocument();
      expect(closed).not.toHaveBeenCalled();

      await userEvent.click(screen.getByRole('button', { name: 'Cancel' }));
      await userEvent.click(await screen.findByRole('button', { name: 'Discard' }));
      await waitFor(() => expect(closed).toHaveBeenCalledOnce());
    });
  }
});

describe('a text without a title', () => {
  it.each(['a post', 'a page', 'a lesson'])('says that the title is missing, once there is a text: %s', async (name) => {
    const { title: _title, ...row } = FORMS[name] as Row;
    const { field, send } = await show(row);
    const words = `Add a title to ${row.verb}.`;
    expect(send).toBeDisabled();
    expect(field).toHaveAccessibleDescription(words);
    await userEvent.type(screen.getByRole('textbox', { name: 'Title' }), 'Hello');
    expect(field).not.toHaveAccessibleDescription(words);
    expect(send).toBeEnabled();
  });
});

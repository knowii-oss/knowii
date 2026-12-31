import type { ReactNode } from 'react';
import { useState } from 'react';
import { readdirSync, readFileSync } from 'node:fs';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ChatMessage, Page, Post, SpaceLockScreen } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { ChatComposer } from '@/Components/Chat/ChatComposer';
import { ChatEditComposer } from '@/Components/Chat/ChatEditComposer';
import { CommentForm } from '@/Components/Comments/CommentForm';
import { EventForm } from '@/Components/Events/EventForm';
import { NewConversationDialog } from '@/Components/Messages/NewConversationDialog';
import { PostComposer } from '@/Components/Posts/PostComposer';
import { PageEditor } from '@/Components/SpacePages/PageEditor';
import { LockScreenForm } from '@/Components/Spaces/LockScreenForm';
import type { Readers } from '@/Components/Spaces/readers';
import { Toaster } from '@/Components/ui';
import { eventFixture, eventsCommunity, eventsRoute, eventsSpace } from '@/test-utils/events';
import { write } from '@/test-utils/write';
import { typedText } from '@/typed-texts';

/*
 * The rules of each form around a `MarkdownEditor` (#1581): an image or a video that waits in the box does not stay behind in silence.
 * The button that sends is off and the form says why, and no way out loses it without a question. A new form gets a row here: in
 * `FORMS`, or in `LONG_FORMS` when its buttons are far from the editor.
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
// A public space: each form says it, also a reply and an edit
const readers: Readers = { who: 'internet', community: 'Garden', anyoneCanJoin: false, free: null };
const place = { communityCuid: 'c', spaceCuid: 's', spaceName: 'Talk', readers, onSaved: vi.fn(), onClose: closed, open: true };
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
  /** What Ctrl+Enter does, in the hint. Absent: the chat, with its own keys and its own hint */
  keyDoes?: string;
  /** The field takes no more words while the text is on its way: the form goes away with the answer */
  locks?: true;
}

const FORMS: Record<string, Row> = {
  'a comment': {
    file: 'Comments/CommentForm.tsx',
    form: (
      <CommentForm
        communityCuid="c"
        readers={readers}
        label="Write a comment"
        submitLabel="Comment"
        onSubmit={() => sent().then(() => 'Not now')}
      />
    ),
    button: 'Comment',
    verb: 'send',
    keyDoes: 'sends',
    inPage: true,
  },
  'a reply': {
    file: 'Comments/CommentForm.tsx',
    form: (
      <CommentForm
        communityCuid="c"
        readers={readers}
        label="Reply to Ada"
        submitLabel="Reply"
        onSubmit={() => sent().then(() => 'Not now')}
        onCancel={closed}
      />
    ),
    button: 'Reply',
    verb: 'send',
    keyDoes: 'sends',
    locks: true,
    closes: true,
    inPage: true,
  },
  'the edit of a comment': {
    file: 'Comments/CommentForm.tsx',
    form: (
      <CommentForm
        communityCuid="c"
        readers={readers}
        label="Edit your comment"
        submitLabel="Save"
        initialBody="Old"
        onSubmit={() => sent().then(() => 'Not now')}
        onCancel={closed}
      />
    ),
    button: 'Save',
    verb: 'save',
    keyDoes: 'saves',
    locks: true,
    closes: true,
    inPage: true,
  },
  'a post': {
    file: 'Posts/PostComposer.tsx',
    tall: true,
    form: <PostComposer {...place} />,
    button: 'Publish',
    verb: 'publish',
    keyDoes: 'publishes',
    locks: true,
    closes: true,
    title: 'Hello',
  },
  'the edit of a post': {
    file: 'Posts/PostComposer.tsx',
    tall: true,
    form: <PostComposer {...place} post={post} />,
    button: 'Save',
    verb: 'save',
    keyDoes: 'saves',
    locks: true,
    closes: true,
  },
  'a page': {
    file: 'SpacePages/PageEditor.tsx',
    tall: true,
    form: <PageEditor {...place} />,
    button: 'Create',
    verb: 'create the page',
    keyDoes: 'creates the page',
    locks: true,
    closes: true,
    title: 'Hello',
  },
  'a lesson': {
    file: 'SpacePages/PageEditor.tsx',
    tall: true,
    form: <PageEditor {...place} mode="lesson" />,
    button: 'Create',
    verb: 'create the lesson',
    keyDoes: 'creates the lesson',
    locks: true,
    closes: true,
    title: 'Hello',
  },
  'the edit of a page': {
    file: 'SpacePages/PageEditor.tsx',
    tall: true,
    form: <PageEditor {...place} page={page} />,
    button: 'Save',
    verb: 'save',
    keyDoes: 'saves',
    locks: true,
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
    keyDoes: 'sends',
    locks: true,
    closes: true,
  },
  'a chat message': {
    file: 'Chat/ChatComposer.tsx',
    form: (
      <ChatComposer
        id="m"
        communityCuid="c"
        readers={{ ...readers, who: 'accounts' }}
        label="Message General"
        onSend={() => sent().then(() => false)}
      />
    ),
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
    <ChatEditComposer
      message={{ cuid: 'm', body: 'Old' } as ChatMessage}
      communityCuid="c"
      readers={{ ...readers, who: 'accounts' }}
      text={text}
      onSave={() => sent().then(() => false)}
      onCancel={closed}
      onFocusLost={vi.fn()}
      onHold={vi.fn()}
    />
  );
}

const READS: Record<string, string> = {
  'Chat/ChatComposer.tsx': 'Anyone with an account can read this, not only members.',
  // The description of the dialog says it, for a direct message
  'Messages/NewConversationDialog.tsx': '',
};
/** What a screen reader says at the field: who reads the text, then the words of this moment */
const heard = ({ file }: Row, words = '') =>
  [READS[file] ?? 'Anyone on the internet can read this, with your name.', words].filter(Boolean).join(' ');

/**
 * The forms with many fields (`useWaiting`): their buttons stay on, and a press says beside the button what waits, and goes to it
 */
interface LongRow {
  file: string;
  form: () => ReactNode;
  /** The id of the text field, and of a file field beside it */
  field: string;
  upload: string;
  /** The text has no player */
  noVideo?: true;
  /** Each button that sends, and what the words say that it does */
  buttons: [name: string, verb: string][];
}

const eventForm = (event: Parameters<typeof eventFixture>[2] | null) => () => (
  <EventForm
    community={eventsCommunity}
    space={eventsSpace}
    event={event === null ? null : eventFixture('e1', 'Office hours', { body: 'Old', ...event })}
    timeZones={['UTC']}
    rooms={null}
    noRooms={undefined}
    permissions={{ canNotifyNow: false, canManageAllEvents: false, canChooseHost: false }}
    currentUser={{ cuid: 'ada1', name: 'Ada', username: 'ada', avatar_url: null }}
  />
);

const lockScreen = {
  space: eventsSpace,
  title: 'Talk',
  body_html: '',
  image: null,
  ways_in: [],
  body: 'Old',
  image_upload_cuid: null,
} as unknown;

const LONG_FORMS: Record<string, LongRow> = {
  'a draft of an event': {
    file: 'Events/EventForm.tsx',
    form: eventForm({ state: 'draft' }),
    field: 'event-body',
    upload: 'event-cover-file',
    buttons: [
      ['Save as draft', 'save'],
      ['Publish', 'publish'],
    ],
  },
  'an event': {
    file: 'Events/EventForm.tsx',
    form: eventForm({}),
    field: 'event-body',
    upload: 'event-cover-file',
    buttons: [['Save changes', 'save']],
  },
  'the notes after an event': {
    file: 'Events/EventForm.tsx',
    form: eventForm({ is_past: true }),
    field: 'event-notes',
    upload: 'event-cover-file',
    buttons: [['Save changes', 'save']],
  },
  'the lock screen of a space': {
    file: 'Spaces/LockScreenForm.tsx',
    form: () => <LockScreenForm community={eventsCommunity} space={eventsSpace} lockScreen={lockScreen as SpaceLockScreen} canShowLocked />,
    field: 'lock-screen-body',
    upload: 'lock-screen-image-file',
    noVideo: true,
    buttons: [['Save', 'save']],
  },
};

const show = async ({ form, button, title }: Row) => {
  render(
    <AppDataProvider>
      <Toaster />
      {form}
    </AppDataProvider>,
  );
  const send = await screen.findByRole('button', { name: button });
  if (title !== undefined) {
    await write(screen.getByRole('textbox', { name: 'Title' }), title);
  }
  const field = document.querySelector<HTMLTextAreaElement>('textarea[aria-autocomplete], textarea') as HTMLTextAreaElement;
  await write(field, 'New words');
  return { field, send };
};

// A form checks its fields before it sends: a text that goes out by mistake goes out after the next turn
const aMoment = () => act(() => new Promise<void>((resolve) => setTimeout(resolve, 20)));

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
  expect(forms.sort()).toEqual([...new Set([...Object.values(FORMS), ...Object.values(LONG_FORMS)].map(({ file }) => file))].sort());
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

  it('says who reads it above the field, and keeps the line while the person writes', async () => {
    const { field } = await show(row);
    const line = screen.queryByText(heard(row) || 'no line');
    if (heard(row) === '') {
      expect(line).toBeNull();
      expect(screen.getByRole('dialog')).toHaveAccessibleDescription(/^Other members and the team do not see your messages here\./);
      return;
    }
    expect(line).toBeVisible();
    expect(line).not.toHaveClass('sr-only');
    expect(field).toHaveAccessibleDescription(expect.stringContaining(heard(row)));
    const label = field.labels?.[0] as HTMLElement;
    expect(label.compareDocumentPosition(line as HTMLElement) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect((line as HTMLElement).compareDocumentPosition(field) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
  });

  it('does not go out while an image or a video waits, and says why', async () => {
    const { field, send } = await show(row);
    expect(send).toBeEnabled();
    expect(field.parentElement?.className.includes('[--field-min:min(8rem,30dvh)]')).toBe(row.tall === true);

    await addImage();
    expect(send).toBeDisabled();
    expect(field).toHaveAccessibleDescription(heard(row, `Insert the image or remove it, then ${row.verb}.`));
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
    expect(field).toHaveAccessibleDescription(heard(row, `Insert the video or remove it, then ${row.verb}.`));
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

  describe('Ctrl+Enter', () => {
    const names = [{ username: 'ada', name: 'Ada Love' }];
    const press = (field: Element, held: object = { ctrlKey: true }) => fireEvent.keyDown(field, { key: 'Enter', ...held });

    it.each([
      ['Ctrl', { ctrlKey: true }],
      ['Cmd', { metaKey: true }],
    ])('does what the button does, with %s', async (_key, held) => {
      const { field } = await show(row);
      const words = field.value;
      press(field, held);
      await waitFor(() => expect(sent).toHaveBeenCalledOnce());
      expect(field).toHaveValue(words);
    });

    it('is the only Enter that sends: the one alone is a new line', async () => {
      // A chat reads the main pointer of the device: this is a phone
      vi.spyOn(window, 'matchMedia').mockImplementation(
        (query) => ({ matches: query === '(pointer: coarse)', addEventListener: vi.fn(), removeEventListener: vi.fn() }) as never,
      );
      const { field } = await show(row);
      const words = field.value;
      await userEvent.type(field, '{Enter}and more');
      expect(field).toHaveValue(`${words}
and more`);
      press(field, { ctrlKey: true, altKey: true });
      press(field, { ctrlKey: true, shiftKey: true });
      await aMoment();
      expect(sent).not.toHaveBeenCalled();
    });

    it('sends one text for two quick presses and for a key that stays down, and nothing while the text is on its way', async () => {
      let answer = (): void => undefined;
      sent.mockImplementationOnce(
        () => new Promise((resolve) => (answer = () => resolve({ ok: false, status: 500, message: 'Not now', errors: {} }))),
      );
      const { field, send } = await show(row);
      press(field);
      press(field);
      await waitFor(() => expect(sent).toHaveBeenCalledOnce());
      expect(field.readOnly).toBe(row.locks === true);
      expect(field).toBeEnabled();
      press(field);
      press(field, { ctrlKey: true, repeat: true });
      answer();
      await waitFor(() => expect(send).not.toHaveAttribute('aria-busy', 'true'));
      expect(field.readOnly).toBe(false);
      press(field, { ctrlKey: true, repeat: true });
      await aMoment();
      expect(sent).toHaveBeenCalledOnce();
    });

    it('is not for the form while an input method composes a word', async () => {
      const { field } = await show(row);
      press(field, { ctrlKey: true, isComposing: true });
      press(field, { ctrlKey: true, keyCode: 229 });
      await aMoment();
      expect(sent).not.toHaveBeenCalled();
    });

    it('takes a name while the list of names is open', async () => {
      vi.spyOn(knowiiApiClient.communities.members, 'search').mockResolvedValue({ ok: true, data: names } as never);
      const { field } = await show(row);
      if (row.file.startsWith('SpacePages/')) {
        // A page names nobody
        expect(field).not.toHaveAttribute('aria-autocomplete');
        return;
      }
      await userEvent.type(field, ' @ad');
      await screen.findByRole('option', { name: /@ada/ });
      press(field);
      await waitFor(() => expect(field.value).toMatch(/ @ada $/));
      expect(sent).not.toHaveBeenCalled();
      press(field);
      await waitFor(() => expect(sent).toHaveBeenCalledOnce());
    });

    it('closes an open help first', async () => {
      const { field } = await show(row);
      const help = screen.getByRole('button', { name: 'Formatting help' });
      await userEvent.click(help);
      press(field);
      expect(help).toHaveAttribute('aria-expanded', 'false');
      await aMoment();
      expect(sent).not.toHaveBeenCalled();
      press(field);
      await waitFor(() => expect(sent).toHaveBeenCalledOnce());
    });

    it('does nothing in "Preview"', async () => {
      await show(row);
      const preview = screen.getByRole('tab', { name: 'Preview' });
      await userEvent.click(preview);
      if (row.keyDoes !== undefined) {
        expect(document.body).not.toHaveTextContent('+Enter');
      }
      press(preview);
      await aMoment();
      expect(sent).not.toHaveBeenCalled();
    });

    if (row.keyDoes === undefined) {
      return;
    }

    it('goes to the image that waits, and sends nothing', async () => {
      const { field } = await show(row);
      await addImage();
      const description = screen.getByRole('textbox', { name: /^Image description/ });
      await waitFor(() => expect(description).toHaveFocus());
      field.focus();
      press(field);
      expect(description).toHaveFocus();
      await userEvent.type(description, 'A pot');
      field.focus();
      press(field);
      expect(screen.getByRole('button', { name: 'Insert the image' })).toHaveFocus();
      expect(sent).not.toHaveBeenCalled();
    });

    it('goes to the text that is missing, and says so once', async () => {
      const { field, send } = await show(row);
      await userEvent.clear(field);
      const before = document.activeElement;
      press(field);
      await waitFor(() => expect(screen.getAllByText(/^(Write something|The message is empty)$/)).toHaveLength(1));
      expect(before).toBe(field);
      await waitFor(() => expect(field).toHaveFocus());
      expect(sent).not.toHaveBeenCalled();
      await userEvent.type(field, 'New words');
      expect(send).toBeEnabled();
    });

    it('has a hint with the key of the device, for a mouse, and its button says the key', async () => {
      const { send } = await show(row);
      expect(send).toHaveAttribute('aria-keyshortcuts', 'Control+Enter Meta+Enter');
      const hint = screen.getByText(`Ctrl+Enter ${row.keyDoes}.`);
      expect(hint).toHaveClass('little-room:hidden');
      // The words on what is missing take its place
      await addImage();
      expect(hint).not.toBeInTheDocument();
    });

    it('names the key of a Mac there', async () => {
      vi.spyOn(navigator, 'userAgent', 'get').mockReturnValue('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15');
      await show(row);
      expect(screen.getByText(`Cmd+Enter ${row.keyDoes}.`)).toBeInTheDocument();
    });

    it('has no hint where the main pointer is a finger', async () => {
      vi.spyOn(window, 'matchMedia').mockImplementation(
        (query) => ({ matches: query === '(pointer: coarse)', addEventListener: vi.fn(), removeEventListener: vi.fn() }) as never,
      );
      await show(row);
      expect(document.body).not.toHaveTextContent('+Enter');
    });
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

describe.each(Object.entries(LONG_FORMS))('%s', (_name, { form, field: id, upload, noVideo, buttons }) => {
  // The editor around its text field: the first element that holds its tabs too
  const boxOf = (element: HTMLElement): HTMLElement =>
    element.querySelector('[role=tablist]') ? element : boxOf(element.parentElement as HTMLElement);
  const showLong = () => {
    Object.defineProperty(globalThis, 'route', { value: eventsRoute, writable: true });
    vi.spyOn(knowiiApiClient.communities.events, 'update').mockImplementation(sent);
    vi.spyOn(knowiiApiClient.communities.spaces.lockScreen, 'update').mockImplementation(sent);
    vi.spyOn(knowiiApiClient.markdown, 'preview').mockResolvedValue('');
    render(<AppDataProvider>{form()}</AppDataProvider>);
    const field = document.getElementById(id) as HTMLTextAreaElement;
    return { field, box: within(boxOf(field)) };
  };
  const addTo = (field: HTMLElement) =>
    userEvent.upload(boxOf(field).querySelector('input[type=file]') as HTMLInputElement, new File(['x'], 'a.png', { type: 'image/png' }));

  it.each(buttons)('"%s" sends nothing while an image or a video waits, says why beside it, and goes there', async (button, verb) => {
    const { field, box } = showLong();
    const press = () => userEvent.click(screen.getByRole('button', { name: button }));
    await addTo(field);
    await press();
    const words = `Insert the image or remove it, then ${verb}.`;
    expect(screen.getByText(words)).toHaveAttribute('role', expect.stringMatching(/^(alert|status)$/));
    expect(box.getByRole('textbox', { name: /^Image description/ })).toHaveFocus();
    await aMoment();
    expect(sent).not.toHaveBeenCalled();

    await userEvent.click(box.getByRole('button', { name: 'Remove the image' }));
    expect(screen.queryByText(words)).toBeNull();
    if (!noVideo) {
      await userEvent.click(box.getByRole('button', { name: 'Add a video' }));
      await userEvent.type(box.getByRole('textbox', { name: /^Video address/ }), 'https://youtu.be/x');
      await press();
      expect(screen.getByText(`Insert the video or remove it, then ${verb}.`)).toBeInTheDocument();
      await aMoment();
      expect(sent).not.toHaveBeenCalled();
      await userEvent.clear(box.getByRole('textbox', { name: /^Video address/ }));
    }
    await press();
    await waitFor(() => expect(sent).toHaveBeenCalledOnce());
  });

  it('a press that sends nothing never loads the page, and takes the words of the last answer away', async () => {
    const isHeld: boolean[] = [];
    const watch = (event: Event) => isHeld.push(event.defaultPrevented);
    window.addEventListener('submit', watch);
    const { field, box } = showLong();
    const press = () => userEvent.click(screen.getByRole('button', { name: buttons[0]?.[0] ?? '' }));
    await press();
    expect(await screen.findByText('Not now')).toBeInTheDocument();
    await addTo(field);
    await press();
    window.removeEventListener('submit', watch);
    expect(isHeld).toEqual([true, true]);

    await userEvent.click(box.getByRole('button', { name: 'Remove the image' }));
    expect(screen.queryByText('Not now')).toBeNull();
  });

  it('asks before a reload or a link of the page loses an image that waits, also when nothing else changed', async () => {
    const { field } = showLong();
    expect(asksBeforeReload()).toBe(false);
    expect(pressLink()).toBe(false);
    await addTo(field);
    expect(asksBeforeReload()).toBe(true);
    expect(pressLink()).toBe(true);
  });

  it('sends nothing while the image of its own field uploads', async () => {
    let answer = (): void => undefined;
    vi.spyOn(knowiiApiClient.communities.uploads, 'image').mockImplementation(
      () => new Promise((resolve) => (answer = () => resolve({ ok: false, status: 500, message: 'Not now', errors: {} }))),
    );
    showLong();
    const [button, verb] = buttons[0] as [string, string];
    await userEvent.upload(document.getElementById(upload) as HTMLInputElement, new File(['x'], 'a.png', { type: 'image/png' }));
    await userEvent.click(screen.getByRole('button', { name: button }));
    expect(screen.getByText(`Wait until the image is uploaded, then ${verb}.`)).toBeInTheDocument();
    expect(pressLink()).toBe(true);
    await aMoment();
    expect(sent).not.toHaveBeenCalled();
    act(() => answer());
    await screen.findByText('Not now');
    expect(screen.queryByText(/^Wait until/)).toBeNull();
    await userEvent.click(screen.getByRole('button', { name: button }));
    await waitFor(() => expect(sent).toHaveBeenCalledOnce());
  });
});

describe('a title and its text', () => {
  const FORMS_WITH_TITLE = ['a post', 'a page', 'a lesson'];

  it.each(FORMS_WITH_TITLE)('go out with Ctrl+Enter in the title too, and the title is locked meanwhile: %s', async (name) => {
    let answer = (): void => undefined;
    sent.mockImplementationOnce(
      () => new Promise((resolve) => (answer = () => resolve({ ok: false, status: 500, message: 'Not now', errors: {} }))),
    );
    await show(FORMS[name] as Row);
    const title = screen.getByRole('textbox', { name: 'Title' });
    fireEvent.keyDown(title, { key: 'Enter', ctrlKey: true });
    await waitFor(() => expect(sent).toHaveBeenCalledOnce());
    expect(title).toHaveAttribute('readonly');
    if (name === 'a lesson') {
      expect(screen.getByRole('textbox', { name: /^Video/ })).toHaveAttribute('readonly');
    }
    answer();
    await waitFor(() => expect(title).not.toHaveAttribute('readonly'));
  });

  it.each(FORMS_WITH_TITLE)('wait for a help that is open, with the key in the title: %s', async (name) => {
    await show(FORMS[name] as Row);
    const help = screen.getByRole('button', { name: 'Formatting help' });
    await userEvent.click(help);
    fireEvent.keyDown(screen.getByRole('textbox', { name: 'Title' }), { key: 'Enter', ctrlKey: true });
    expect(help).toHaveAttribute('aria-expanded', 'false');
    await aMoment();
    expect(sent).not.toHaveBeenCalled();
  });

  it('is one press while it stays down, also for the button that gets the focus after it', async () => {
    const { field } = await show(FORMS['a post'] as Row);
    fireEvent.keyDown(field, { key: 'Enter', ctrlKey: true });
    await waitFor(() => expect(sent).toHaveBeenCalledOnce());
    const button = screen.getByRole('button', { name: 'Cancel' });
    // False: the button does not take the key
    const repeats = (held: object) => fireEvent.keyDown(button, { key: 'Enter', repeat: true, ...held });
    expect(repeats({ ctrlKey: true })).toBe(false);
    fireEvent.keyUp(button, { key: 'Control' });
    expect(repeats({})).toBe(false);
    fireEvent.keyUp(button, { key: 'Enter' });
    expect(repeats({})).toBe(true);
    // A Mac does not say that Enter is up while Cmd is down: the next press ends it
    fireEvent.keyDown(field, { key: 'Enter', metaKey: true });
    expect(repeats({ metaKey: true })).toBe(false);
    expect(fireEvent.keyDown(button, { key: 'Enter' })).toBe(true);
    expect(repeats({})).toBe(true);
  });

  it.each(FORMS_WITH_TITLE)('Ctrl+Enter goes to the title that is missing: %s', async (name) => {
    const { title: _title, ...row } = FORMS[name] as Row;
    const { field } = await show(row);
    fireEvent.keyDown(field, { key: 'Enter', ctrlKey: true });
    const title = screen.getByRole('textbox', { name: 'Title' });
    await waitFor(() => expect(title).toHaveFocus());
    expect(title).toHaveAccessibleDescription(/^Use between 3 and/);
    expect(sent).not.toHaveBeenCalled();
  });

  it.each(FORMS_WITH_TITLE)('Ctrl+Enter in the title goes to the text that is missing: %s', async (name) => {
    const row = FORMS[name] as Row;
    render(<AppDataProvider>{row.form}</AppDataProvider>);
    const title = await screen.findByRole('textbox', { name: 'Title' });
    await userEvent.type(title, 'Hello');
    fireEvent.keyDown(title, { key: 'Enter', ctrlKey: true });
    const field = document.querySelector('textarea') as HTMLTextAreaElement;
    await waitFor(() => expect(field).toHaveFocus());
    expect(field).toHaveAccessibleDescription(`Write something ${heard(row)}`);
    expect(sent).not.toHaveBeenCalled();
  });

  it.each(FORMS_WITH_TITLE)('say that the text is missing, once the person left the title: %s', async (name) => {
    const row = FORMS[name] as Row;
    render(<AppDataProvider>{row.form}</AppDataProvider>);
    const words = `Add a text to ${row.verb}.`;
    await userEvent.type(await screen.findByRole('textbox', { name: 'Title' }), 'Hello');
    expect(document.body).not.toHaveTextContent(words);
    const field = document.querySelector('textarea') as HTMLTextAreaElement;
    await userEvent.click(field);
    expect(field).toHaveAccessibleDescription(heard(row, words));
    // Said once: the error at the field takes its place
    fireEvent.keyDown(field, { key: 'Enter', ctrlKey: true });
    await waitFor(() => expect(field).toHaveAccessibleDescription(`Write something ${heard(row)}`));
    await userEvent.type(field, 'x');
    expect(field).toHaveAccessibleDescription(heard(row));
    expect(screen.getByRole('button', { name: row.button })).toBeEnabled();
  });
});

describe('a text without a title', () => {
  it.each(['a post', 'a page', 'a lesson'])('says that the title is missing, once there is a text: %s', async (name) => {
    const { title: _title, ...row } = FORMS[name] as Row;
    const { field, send } = await show(row);
    const words = `Add a title to ${row.verb}.`;
    expect(send).toBeDisabled();
    expect(field).toHaveAccessibleDescription(heard(row, words));
    await userEvent.type(screen.getByRole('textbox', { name: 'Title' }), 'Hello');
    expect(field).toHaveAccessibleDescription(heard(row));
    expect(send).toBeEnabled();
  });
});

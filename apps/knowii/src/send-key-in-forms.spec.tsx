import type { ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { Page } from '@knowii/common';
import { AppDataProvider, knowiiApiClient, storageFullSchema, writeKeptText } from '@knowii/common';
import { ChatComposer } from '@/Components/Chat/ChatComposer';
import { CommentForm } from '@/Components/Comments/CommentForm';
import { NewConversationDialog } from '@/Components/Messages/NewConversationDialog';
import { PostComposer } from '@/Components/Posts/PostComposer';
import { PageEditor } from '@/Components/SpacePages/PageEditor';
import { QuizEditor } from '@/Components/SpacePages/QuizEditor';
import { whatIsMissing } from '@/Components/ui';
import { stubPointer } from '@/test-utils/pointer';

/*
 * What takes Ctrl+Enter before the button that sends (#1581), in the forms themselves. `writing-fields.spec.tsx` has the rules that
 * each form follows.
 */

vi.mock('ziggy-js', () => ({ useRoute: () => (name: string) => `/${name}` }));
vi.mock('@inertiajs/react', () => ({
  router: { on: () => () => undefined, visit: vi.fn(), reload: vi.fn() },
  usePage: () => ({ props: { auth: { user: { cuid: 'ada1' } } }, url: '/' }),
  Link: ({ children, href }: { children: ReactNode; href: string }) => <a href={href}>{children}</a>,
}));

const sent = vi.fn((): Promise<never> => Promise.resolve({ ok: false, status: 500, message: 'Not now', errors: {} } as never));
const press = (field: Element, held: object = { ctrlKey: true }) => fireEvent.keyDown(field, { key: 'Enter', ...held });
// A form checks its fields before it sends: a text that goes out by mistake goes out after the next turn
const aMoment = () => act(() => new Promise<void>((resolve) => setTimeout(resolve, 30)));
const place = { communityCuid: 'c', spaceCuid: 's', spaceName: 'Talk', readers: null, onSaved: vi.fn(), onClose: vi.fn(), open: true };
const bob = { cuid: 'b', name: 'Bob', username: 'bob' };
const text = () => document.querySelector('textarea') as HTMLTextAreaElement;
const show = (form: ReactNode) => render(<AppDataProvider>{form}</AppDataProvider>);
const titleField = () => screen.findByRole('textbox', { name: 'Title' });
const help = () => screen.getByRole('button', { name: 'Formatting help' });

const comment = (
  <CommentForm
    communityCuid="c"
    readers={null}
    label="Write a comment"
    submitLabel="Comment"
    onSubmit={() => sent().then(() => 'Not now')}
  />
);
const firstMessage = (members = [bob]) => (
  <NewConversationDialog open communityCuid="c" currentUserCuid="me" initialMembers={members} onClose={vi.fn()} onStarted={vi.fn()} />
);
const chat = (props: object = {}) => (
  <ChatComposer id="m" communityCuid="c" label="Message General" onSend={() => sent().then(() => false)} {...props} />
);
const showPost = async () => {
  show(<PostComposer {...place} />);
  const title = await titleField();
  await userEvent.type(title, 'Hello');
  await userEvent.type(text(), 'New words');
  return title;
};

beforeEach(() => {
  vi.restoreAllMocks();
  sent.mockClear();
  window.localStorage.clear();
  URL.createObjectURL = () => 'blob:a';
  URL.revokeObjectURL = () => undefined;
  // A browser gives no focus to an element that it does not show. This DOM does
  const focus = HTMLElement.prototype.focus;
  vi.spyOn(HTMLElement.prototype, 'focus').mockImplementation(function (this: HTMLElement, options) {
    if (!this.closest('[hidden]')) {
      focus.call(this, options);
    }
  });
  vi.spyOn(knowiiApiClient.communities.posts, 'create').mockImplementation(sent);
  vi.spyOn(knowiiApiClient.communities.pages, 'create').mockImplementation(sent);
  vi.spyOn(knowiiApiClient.communities.pages, 'update').mockImplementation(sent);
  vi.spyOn(knowiiApiClient.communities.conversations, 'start').mockImplementation(sent);
});
afterEach(() => {
  vi.unstubAllGlobals();
  vi.useRealTimers();
});

describe('Ctrl+Enter', () => {
  it('is the only key that sends: not Ctrl alone, not Ctrl with a letter', async () => {
    show(comment);
    await userEvent.type(text(), 'New words');
    for (const key of ['Control', 'Meta', 'b', 'c', 'z', ' ']) {
      fireEvent.keyDown(text(), { key, ctrlKey: true, metaKey: key === 'Meta' });
    }
    await aMoment();
    expect(sent).not.toHaveBeenCalled();
  });

  it('is not an Enter that stays down while Ctrl comes', async () => {
    const title = await showPost();
    press(title, { ctrlKey: true, repeat: true });
    press(text(), { ctrlKey: true, repeat: true });
    await aMoment();
    expect(sent).not.toHaveBeenCalled();
  });

  it('is not for the browser, which would send the form by itself, also while it stays down', async () => {
    const title = await showPost();
    await userEvent.click(help());
    expect(press(title)).toBe(false);
    expect(press(title, { ctrlKey: true, repeat: true })).toBe(false);
  });

  it('sends a section, which has a title only', async () => {
    show(<PageEditor {...place} mode="section" />);
    const title = await titleField();
    await userEvent.type(title, 'Part one');
    press(title);
    await waitFor(() => expect(sent).toHaveBeenCalledOnce());
  });
});

describe('an open help', () => {
  it('closes before the question on a kept text gets the focus, which a second press does not answer', async () => {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-11-18T12:00:00.000Z') });
    writeKeptText(
      { account: 'ada1', kind: 'page', place: 'p1' },
      {
        fields: { title: 'Install', body: 'My new text', video_url: '' },
        changedAt: Date.UTC(2026, 10, 17, 10),
        base: Date.UTC(2026, 10, 17, 9),
      },
    );
    const page = {
      cuid: 'p1',
      kind: 'page',
      title: 'Install',
      slug: 'i',
      position: 0,
      body: 'Old',
      updated_at: '2026-11-18T09:00:00.000Z',
    };
    show(<PageEditor {...place} page={page as unknown as Page} />);
    const answer = await screen.findByRole('button', { name: 'Use my text' });
    await userEvent.click(help());
    text().focus();
    press(text());
    expect(help()).toHaveAttribute('aria-expanded', 'false');
    expect(text()).toHaveFocus();
    press(text());
    expect(document.activeElement).toHaveAttribute('data-asks-first');
    expect(document.activeElement).not.toBe(answer);
    expect(text()).toHaveValue('Old');
    expect(sent).not.toHaveBeenCalled();
  });

  it('does not take the key when nobody sees it: behind "Preview"', async () => {
    const title = await showPost();
    await userEvent.click(help());
    await userEvent.click(screen.getByRole('tab', { name: 'Preview' }));
    press(title);
    await waitFor(() => expect(sent).toHaveBeenCalledOnce());
  });

  it('does not take the key when nobody sees it: folded with the tools', async () => {
    show(comment);
    await userEvent.type(text(), 'New words');
    await userEvent.click(help());
    help().checkVisibility = () => false;
    press(text());
    await waitFor(() => expect(sent).toHaveBeenCalledOnce());
  });
});

describe('a kept text that asks nothing', () => {
  it('goes out with the key', async () => {
    writeKeptText(
      { account: 'ada1', kind: 'post', place: 's' },
      { fields: { title: 'Hello', body: 'Kept', notify_now: false }, changedAt: Date.now(), base: null },
    );
    show(<PostComposer {...place} />);
    await screen.findByText('We kept the text that you did not send.');
    press(text());
    await waitFor(() => expect(sent).toHaveBeenCalledOnce());
  });
});

describe('what is missing gets the focus', () => {
  it('the text behind "Preview": "Write" opens', async () => {
    show(<PostComposer {...place} />);
    const title = await titleField();
    await userEvent.type(title, 'Hello');
    await userEvent.click(screen.getByRole('tab', { name: 'Preview' }));
    press(title);
    await waitFor(() => expect(text()).toHaveFocus());
    expect(screen.getByRole('tab', { name: 'Write' })).toHaveAttribute('aria-selected', 'true');
  });

  it('the video that waits, also behind "Preview", and never an empty box of a video', async () => {
    show(<PostComposer {...place} />);
    const title = await titleField();
    await userEvent.type(text(), 'New words');
    await userEvent.click(screen.getByRole('button', { name: 'Add a video' }));
    press(text());
    await waitFor(() => expect(title).toHaveFocus());
    await userEvent.type(title, 'Hello');
    await userEvent.type(screen.getByRole('textbox', { name: /^Video address/ }), 'https://youtu.be/x');
    text().focus();
    press(text());
    expect(screen.getByRole('button', { name: 'Insert the video' })).toHaveFocus();

    await userEvent.click(screen.getByRole('tab', { name: 'Preview' }));
    press(title);
    await waitFor(() => expect(screen.getByRole('button', { name: 'Insert the video' })).toHaveFocus());
    expect(sent).not.toHaveBeenCalled();
  });

  const NO_ROOM = { ok: false, status: 422, message: 'No room for this image.', errors: {}, metadata: null };
  it.each([
    ['no image is uploaded', ['a.png'], [], 'Go on without the image'],
    [
      'one image is uploaded',
      ['a.png', 'b.png'],
      [{ ok: true, message: '', data: { url: '/a.png' } }],
      'Insert the image that is uploaded',
    ],
  ])('the refusal of an image without room, never a button that loses it: %s', async (_name, names, before, button) => {
    vi.spyOn(storageFullSchema, 'safeParse').mockReturnValue({ success: true, data: { storage_url: null } } as never);
    const upload = vi.spyOn(knowiiApiClient.communities.uploads, 'image');
    [...before, NO_ROOM].forEach((answer) => upload.mockResolvedValueOnce(answer as never));
    show(comment);
    await userEvent.type(text(), 'New words');
    await userEvent.upload(
      document.querySelector('input[type=file]') as HTMLInputElement,
      names.map((name) => new File(['x'], name, { type: 'image/png' })),
    );
    const descriptions = screen.getAllByRole('textbox', { name: /^(Image description|Description of image)/ });
    // The page gives the focus to the first one a moment later: words that are typed before would go to the wrong image
    await waitFor(() => expect(descriptions[0]).toHaveFocus());
    for (const field of descriptions) {
      await userEvent.type(field, 'A pot');
    }
    await userEvent.click(screen.getByRole('button', { name: /^Insert the/ }));
    await screen.findByRole('button', { name: button });
    text().focus();
    press(text());
    expect(document.activeElement).toHaveAttribute('role', 'alert');
    expect(document.activeElement).toHaveTextContent('No room for this image.');
    expect(sent).not.toHaveBeenCalled();
  });

  it('the first field with an error of a first message, from the other field', async () => {
    const { unmount } = show(firstMessage([]));
    const to = await screen.findByRole('combobox', { name: 'To' });
    await userEvent.type(text(), 'Hello');
    press(text());
    await waitFor(() => expect(to).toHaveFocus());
    expect(to).toHaveAccessibleDescription(expect.stringContaining('Choose at least one member'));
    unmount();

    show(firstMessage());
    const other = await screen.findByRole('combobox', { name: 'To' });
    act(() => other.focus());
    press(other);
    await waitFor(() => expect(text()).toHaveFocus());
    expect(text()).toHaveAccessibleDescription('Write something');
    expect(sent).not.toHaveBeenCalled();
  });

  it('the field of a first message that the server refuses', async () => {
    const errors = { 'participant_cuids.0': ['This member left the community.'] };
    sent.mockResolvedValueOnce({ ok: false, status: 422, message: 'Refused', errors } as never);
    show(firstMessage());
    await userEvent.type(await screen.findByRole('textbox', { name: 'Message' }), 'Hello');
    press(text());
    const to = screen.getByRole('combobox', { name: 'To' });
    await waitFor(() => expect(to).toHaveFocus());
    expect(to).toHaveAccessibleDescription(expect.stringContaining('This member left the community.'));
    expect(text()).toHaveValue('Hello');
  });

  it('nothing for a text of spaces, which is not the empty one', () => {
    expect(whatIsMissing('publish', null, { title: 'Tomatoes', body: ' ', leftTitle: true })).toBeNull();
  });
});

describe('"To" of a first message', () => {
  it('sends nothing with Enter alone, and the form never loads the page again', async () => {
    show(firstMessage());
    await userEvent.type(await screen.findByRole('textbox', { name: 'Message' }), 'Hello');
    await userEvent.type(screen.getByRole('combobox', { name: 'To' }), '{Enter}');
    await aMoment();
    expect(sent).not.toHaveBeenCalled();
    expect(fireEvent.submit(document.getElementById('new-conversation-form') as HTMLElement)).toBe(false);
  });

  it('keeps the key while its list is open: it chooses the member', async () => {
    const zoe = { cuid: 'z', name: 'Zoe', username: 'zoe' };
    vi.spyOn(knowiiApiClient.communities.members, 'search').mockResolvedValue({ ok: true, data: [zoe] } as never);
    show(firstMessage());
    await userEvent.type(await screen.findByRole('textbox', { name: 'Message' }), 'Hello');
    const to = screen.getByRole('combobox', { name: 'To' });
    await userEvent.type(to, 'zo');
    await screen.findByRole('option', { name: /Zoe/ });
    press(to);
    expect(await screen.findByRole('button', { name: 'Remove Zoe' })).toBeInTheDocument();
    expect(sent).not.toHaveBeenCalled();
  });
});

describe('a chat', () => {
  it('sends with Enter alone beside an open help', async () => {
    stubPointer('fine');
    show(chat());
    await userEvent.type(text(), 'Hello');
    await userEvent.click(help());
    press(text(), {});
    await waitFor(() => expect(sent).toHaveBeenCalledOnce());
  });

  it('names the key of an iPad with a keyboard', () => {
    stubPointer('coarse');
    vi.spyOn(navigator, 'userAgent', 'get').mockReturnValue('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15');
    show(chat());
    expect(text()).toHaveAccessibleDescription('Enter adds a line, the button sends. On a keyboard, Cmd+Enter sends.');
  });

  it('leaves the help of another field of the page open', async () => {
    show(
      <>
        {chat()}
        {chat({ id: 'thread', label: 'Reply in the thread' })}
      </>,
    );
    const other = screen.getAllByRole('button', { name: 'Formatting help' })[0] as HTMLElement;
    await userEvent.click(other);
    const thread = screen.getByRole('textbox', { name: 'Reply in the thread' });
    await userEvent.type(thread, 'Hello');
    press(thread);
    await waitFor(() => expect(sent).toHaveBeenCalledOnce());
    expect(other).toHaveAttribute('aria-expanded', 'true');
  });
});

it('the help of a quiz says where the marks work, and shows no name and no video, which a quiz does not have', async () => {
  show(<QuizEditor open communityCuid="c1" spaceCuid="s1" pageCuid="p1" quiz={null} onClose={vi.fn()} onChanged={vi.fn()} />);
  await userEvent.click(screen.getByText('Formatting help'));
  expect(screen.getByText('For a question and its explanation. A choice shows its text as you type it.')).toBeVisible();
  expect(screen.getByRole('table', { name: 'Formatting help' })).not.toHaveTextContent(/@|YouTube/);
});

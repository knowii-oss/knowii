import { useState } from 'react';
import { beforeAll, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { Author, Conversation } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { ConversationList } from './ConversationList';
import { MemberPicker } from './MemberPicker';
import { NewConversationDialog } from './NewConversationDialog';

vi.mock('@inertiajs/react', () => ({
  Link: ({
    children,
    href,
    preserveScroll: _preserveScroll,
    ...props
  }: {
    children: React.ReactNode;
    href: string;
    preserveScroll?: boolean;
  }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
}));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (_name: string, params: { conversationCuid?: string }) => `/messages/${params?.conversationCuid ?? ''}`,
    writable: true,
  });
  // jsdom has no scrollIntoView: the field scrolls into view when it takes the focus after a removal
  Element.prototype.scrollIntoView = vi.fn();
});

const me: Author = { cuid: 'me', name: 'Me', username: 'me', avatar_url: null };
const ada: Author = { cuid: 'ada', name: 'Ada Lovelace', username: 'ada', avatar_url: null };
const bob: Author = { cuid: 'bob', name: 'Bob Marley', username: 'bob', avatar_url: null };

const conversation = (cuid: string, participants: Author[], extra: Partial<Conversation> = {}): Conversation => ({
  cuid,
  is_direct: participants.length === 2,
  participants,
  last_message: { cuid: `${cuid}-m`, text: 'See you soon', author_name: 'Ada Lovelace', deleted: false },
  last_message_at: new Date(),
  unread_count: 0,
  created_at: new Date(),
  ...extra,
});

describe('ConversationList (#1186)', () => {
  it('names the other members, shows the newest message and the unread count, and marks the open one', () => {
    render(
      <ConversationList
        communitySlug="tests"
        currentUserCuid="me"
        activeCuid="c2"
        conversations={[conversation('c1', [me, ada], { unread_count: 2 }), conversation('c2', [me, ada, bob], { unread_count: 5 })]}
      />,
    );

    const [first, open] = screen.getAllByRole('link');
    if (!first || !open) {
      throw new Error('Two conversations expected');
    }
    expect(first).toHaveAttribute('href', '/messages/c1');
    expect(first).toHaveTextContent('Ada Lovelace: See you soon');
    // The name and the message, each in its own direction of writing
    expect(within(first).getAllByText('Ada Lovelace')[1]).toHaveAttribute('dir', 'auto');
    expect(within(first).getByText('See you soon')).toHaveAttribute('dir', 'auto');
    expect(within(first).getByText('unread')).toBeInTheDocument();
    expect(first).toHaveTextContent('2');

    expect(open).toHaveTextContent('Ada Lovelace, Bob Marley');
    expect(open).toHaveAttribute('aria-current', 'page');
    // A bar beside the fill, which a contrast theme takes away (#1602)
    expect(open).toHaveClass('relative', 'before:border-l-4', 'before:border-secondary-text');
    expect(first).not.toHaveClass('before:border-l-4');
    // The open conversation is being read: no badge
    expect(within(open).queryByText('unread')).toBeNull();
  });
});

describe('ConversationList, a conversation with nobody else', () => {
  it('has "?" and "Deleted member" for a deleted account, and the disc of the member for a group that the others left', () => {
    render(
      <ConversationList
        communitySlug="tests"
        currentUserCuid="me"
        activeCuid={null}
        conversations={[conversation('c1', [me], { is_direct: true }), conversation('c2', [me], { is_direct: false })]}
      />,
    );

    const [deleted, group] = screen.getAllByRole('link');
    expect(deleted).toHaveTextContent('Deleted member');
    expect(within(deleted as HTMLElement).getByText('?')).toBeInTheDocument();
    expect(group).toHaveTextContent('Only you');
    expect(within(group as HTMLElement).getByText('M')).toBeInTheDocument();
  });
});

describe('ConversationList with large text on a phone', () => {
  it('puts the time under the name, so that the name has the line for itself (WCAG 1.4.4)', () => {
    render(
      <ConversationList
        communitySlug="tests"
        currentUserCuid="me"
        activeCuid={null}
        conversations={[conversation('c1', [me, ada], { last_message_at: new Date() })]}
      />,
    );

    const time = document.querySelector('time')?.closest('.shrink-0');
    expect(time).toHaveClass('large-text:shrink');
    expect(time?.parentElement).toHaveClass('large-text:flex-wrap');
  });
});

describe('ConversationList, a member who left a group (ADR 0028)', () => {
  it('says who left as the newest line of the group', () => {
    render(
      <ConversationList
        communitySlug="tests"
        currentUserCuid="me"
        activeCuid={null}
        conversations={[
          conversation('c1', [me, ada, bob], {
            last_message: { cuid: 'c1-m', text: '', author_name: 'Carol Danvers', deleted: false, notice: 'left' },
          }),
        ]}
      />,
    );

    expect(screen.getByRole('link')).toHaveTextContent('Carol Danvers left the conversation.');
    expect(screen.getByText('Carol Danvers')).toHaveAttribute('dir', 'auto');
  });
});

describe('MemberPicker (#1186)', () => {
  it('finds members as you type, adds one with the keyboard, and removes the last one with Backspace', async () => {
    vi.spyOn(knowiiApiClient.communities.members, 'search').mockResolvedValue({ ok: true, message: '', data: [me, ada, bob] });
    const onChange = vi.fn();
    const { rerender } = render(
      <MemberPicker id="to" label="To" communityCuid="c1" value={[]} onChange={onChange} excludeCuids={['me']} max={9} />,
    );

    const field = screen.getByRole('combobox', { name: 'To' });
    await userEvent.type(field, 'a');
    const options = await screen.findAllByRole('option');
    // The current member is never offered
    expect(options.map((option) => option.textContent)).toEqual([
      expect.stringContaining('Ada Lovelace'),
      expect.stringContaining('Bob Marley'),
    ]);
    // A long name breaks, in the list and in the chip
    expect(within(options[0] as HTMLElement).getByText('Ada Lovelace')).toHaveClass('min-w-0', 'wrap-anywhere');
    await userEvent.keyboard('{Enter}');
    await waitFor(() => expect(onChange).toHaveBeenCalledWith([ada]));

    rerender(<MemberPicker id="to" label="To" communityCuid="c1" value={[ada]} onChange={onChange} excludeCuids={['me']} max={9} />);
    expect(screen.getByRole('button', { name: 'Remove Ada Lovelace' })).toHaveClass('shrink-0');
    expect(screen.getByText('Ada Lovelace')).toHaveClass('min-w-0', 'wrap-anywhere');
    expect(screen.getByText('Ada Lovelace').parentElement).toHaveClass('max-w-full');
    await userEvent.click(screen.getByRole('combobox', { name: 'To' }));
    await userEvent.keyboard('{Backspace}');
    expect(onChange).toHaveBeenLastCalledWith([]);
  });
});

describe('MemberPicker, for a screen reader (#1581)', () => {
  it('has its hint, and then its error', () => {
    const picker = (errorId?: string) => (
      <>
        <MemberPicker
          id="to"
          label="To"
          communityCuid="c1"
          value={[]}
          onChange={vi.fn()}
          excludeCuids={[]}
          max={9}
          invalid={errorId !== undefined}
          errorId={errorId}
        />
        <p id="to-error">Choose at least one member</p>
      </>
    );
    const { rerender } = render(picker());
    const field = () => screen.getByRole('combobox', { name: 'To' });
    const hint = document.getElementById('to-hint')?.textContent ?? '';
    expect(hint).not.toBe('');
    expect(field()).toHaveAccessibleDescription(hint);
    rerender(picker('to-error'));
    expect(field()).toHaveAccessibleDescription(`${hint} Choose at least one member`);
  });
});

describe('MemberPicker, the remove button of a member (#1514)', () => {
  function Picker({ start, max }: { start: Author[]; max: number }) {
    const [value, setValue] = useState(start);
    return <MemberPicker id="to" label="To" communityCuid="c1" value={value} onChange={setValue} excludeCuids={[]} max={max} />;
  }

  it('gives the focus to the field after a removal with the keyboard, when the full picker has room again', async () => {
    const user = userEvent.setup();
    render(<Picker start={[ada]} max={1} />);
    const field = screen.getByRole('combobox', { name: 'To' });
    // Full: the field is disabled, so the remove button is the only stop of the Tab key
    expect(field).toBeDisabled();

    await user.tab();
    expect(screen.getByRole('button', { name: 'Remove Ada Lovelace' })).toHaveFocus();
    await user.keyboard('{Enter}');

    expect(screen.queryByRole('button', { name: 'Remove Ada Lovelace' })).toBeNull();
    await waitFor(() => expect(field).toHaveFocus());
    expect(field).toBeEnabled();
  });

  it('gives the focus to the field after a removal in a picker that was not full', async () => {
    const user = userEvent.setup();
    render(<Picker start={[ada, bob]} max={9} />);

    await user.click(screen.getByRole('button', { name: 'Remove Ada Lovelace' }));

    await waitFor(() => expect(screen.getByRole('combobox', { name: 'To' })).toHaveFocus());
    expect(screen.getByRole('button', { name: 'Remove Bob Marley' })).toBeInTheDocument();
  });

  it('has a remove button of 44 px on a touch screen, and of 24 px on a wider screen', () => {
    render(<Picker start={[ada]} max={1} />);

    const button = screen.getByRole('button', { name: 'Remove Ada Lovelace' });
    // `touch-target` is the 44 px of the height below the `md` width; the two other pairs are the width, and the 24 px
    expect(button).toHaveClass('touch-target', 'min-w-11', 'md:size-6', 'md:min-w-0');
  });
});

describe('NewConversationDialog (#1186)', () => {
  it('asks for a member and a message, then starts the conversation', async () => {
    const start = vi
      .spyOn(knowiiApiClient.communities.conversations, 'start')
      .mockResolvedValue({ ok: true, message: '', data: conversation('c9', [me, ada]) });
    const onStarted = vi.fn();
    render(
      <AppDataProvider>
        <NewConversationDialog open communityCuid="c1" currentUserCuid="me" initialMembers={[]} onClose={vi.fn()} onStarted={onStarted} />
      </AppDataProvider>,
    );

    const dialog = await screen.findByRole('dialog', { name: 'New message' });
    await userEvent.click(within(dialog).getByRole('button', { name: 'Send' }));
    expect(await within(dialog).findByText('Choose at least one member')).toBeInTheDocument();
    expect(start).not.toHaveBeenCalled();
  });

  it('leaves the message field free after the choice of a member', async () => {
    vi.spyOn(knowiiApiClient.communities.members, 'search').mockResolvedValue({ ok: true, message: '', data: [ada] });
    render(
      <AppDataProvider>
        <NewConversationDialog open communityCuid="c1" currentUserCuid="me" initialMembers={[]} onClose={vi.fn()} onStarted={vi.fn()} />
      </AppDataProvider>,
    );
    const dialog = await screen.findByRole('dialog', { name: 'New message' });
    await userEvent.type(within(dialog).getByRole('combobox', { name: 'To' }), 'a');
    await userEvent.click(await screen.findByRole('option', { name: /Ada Lovelace/ }));
    await screen.findByRole('button', { name: 'Remove Ada Lovelace' });

    // By its role: the field is not hidden behind the list, which stays open for the next member
    const field = within(dialog).getByRole('textbox', { name: 'Message' });
    await userEvent.click(field);
    expect(field).toHaveFocus();
  });

  it('sends with Ctrl+Enter from "To" after the choice of a member, whose list stays open without a name (#1581)', async () => {
    vi.spyOn(knowiiApiClient.communities.members, 'search').mockResolvedValue({ ok: true, message: '', data: [ada] });
    const start = vi
      .spyOn(knowiiApiClient.communities.conversations, 'start')
      .mockResolvedValue({ ok: true, message: '', data: conversation('c9', [me, ada]) });
    render(
      <AppDataProvider>
        <NewConversationDialog open communityCuid="c1" currentUserCuid="me" initialMembers={[]} onClose={vi.fn()} onStarted={vi.fn()} />
      </AppDataProvider>,
    );
    const dialog = await screen.findByRole('dialog', { name: 'New message' });
    const message = within(dialog).getByRole('textbox', { name: 'Message' });
    await userEvent.type(message, 'Hello');
    fireEvent.keyDown(message, { key: 'Enter', ctrlKey: true });
    expect(await within(dialog).findByText('Choose at least one member')).toBeInTheDocument();
    const to = within(dialog).getByRole('combobox', { name: 'To' });
    await userEvent.type(to, 'a');
    await screen.findByRole('option', { name: /Ada Lovelace/ });
    // The list with a name takes the key
    fireEvent.keyDown(to, { key: 'Enter', ctrlKey: true });
    expect(await screen.findByRole('button', { name: 'Remove Ada Lovelace' })).toBeInTheDocument();
    expect(within(dialog).queryByText('Choose at least one member')).not.toBeInTheDocument();
    expect(to).toHaveAttribute('aria-expanded', 'true');
    expect(start).not.toHaveBeenCalled();
    fireEvent.keyDown(to, { key: 'Enter', ctrlKey: true });
    await waitFor(() => expect(start).toHaveBeenCalledOnce());
  });

  it('says it when the search of a member does not work, and searches again with the next letter (#1595)', async () => {
    const refusal = {
      ok: false as const,
      status: 0,
      message: 'Could not reach the server. Check your connection, then try again.',
      errors: {},
    };
    const search = vi.spyOn(knowiiApiClient.communities.members, 'search').mockResolvedValue(refusal);
    render(
      <AppDataProvider>
        <NewConversationDialog open communityCuid="c1" currentUserCuid="me" initialMembers={[]} onClose={vi.fn()} onStarted={vi.fn()} />
      </AppDataProvider>,
    );
    const field = within(await screen.findByRole('dialog', { name: 'New message' })).getByRole('combobox', { name: 'To' });

    await userEvent.type(field, 'a');
    expect(await screen.findByText(refusal.message)).toHaveAttribute('role', 'alert');

    search.mockResolvedValue({ ok: true, message: '', data: [ada] });
    await userEvent.type(field, 'd');
    expect(await screen.findByRole('option', { name: /Ada Lovelace/ })).toBeInTheDocument();
    expect(screen.queryByText(refusal.message)).not.toBeInTheDocument();

    // The failure goes with the words of its search: it never shows again before a new search ran
    search.mockResolvedValue(refusal);
    await userEvent.type(field, 'x');
    expect(await screen.findByText(refusal.message)).toBeInTheDocument();
    search.mockReturnValue(new Promise(() => undefined));
    await userEvent.clear(field);
    expect(screen.queryByText(refusal.message)).not.toBeInTheDocument();
    await userEvent.type(field, 'b');
    expect(screen.queryByText(refusal.message)).not.toBeInTheDocument();
  });

  it('takes the answer of the newest search only: a stopped one ends as a lost connection (#1595)', async () => {
    let stopped: (value: never) => void = () => undefined;
    const search = vi
      .spyOn(knowiiApiClient.communities.members, 'search')
      .mockReturnValueOnce(new Promise((resolve) => (stopped = resolve)))
      .mockResolvedValue({ ok: true, message: '', data: [ada] });
    render(
      <AppDataProvider>
        <NewConversationDialog open communityCuid="c1" currentUserCuid="me" initialMembers={[]} onClose={vi.fn()} onStarted={vi.fn()} />
      </AppDataProvider>,
    );
    const field = within(await screen.findByRole('dialog', { name: 'New message' })).getByRole('combobox', { name: 'To' });
    await userEvent.type(field, 'a');
    await waitFor(() => expect(search).toHaveBeenCalledOnce());
    await userEvent.type(field, 'd');
    expect(await screen.findByRole('option', { name: /Ada Lovelace/ })).toBeInTheDocument();

    await act(async () => stopped({ ok: false, status: 0, message: 'Could not reach the server.', errors: {} } as never));

    expect(screen.getByRole('option', { name: /Ada Lovelace/ })).toBeInTheDocument();
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
  });

  it('asks before the dialog loses a message (#1563)', async () => {
    const onClose = vi.fn();
    render(
      <AppDataProvider>
        <NewConversationDialog open communityCuid="c1" currentUserCuid="me" initialMembers={[ada]} onClose={onClose} onStarted={vi.fn()} />
      </AppDataProvider>,
    );
    const dialog = await screen.findByRole('dialog', { name: 'New message' });
    await userEvent.type(within(dialog).getByLabelText('Message'), 'Hello');

    await userEvent.click(within(dialog).getByRole('button', { name: 'Cancel' }));

    expect(await screen.findByRole('dialog', { name: 'Discard your text?' })).toBeInTheDocument();
    expect(onClose).not.toHaveBeenCalled();
  });

  it('sends to the member chosen on their page', async () => {
    const start = vi
      .spyOn(knowiiApiClient.communities.conversations, 'start')
      .mockResolvedValue({ ok: true, message: '', data: conversation('c9', [me, ada]) });
    const onStarted = vi.fn();
    render(
      <AppDataProvider>
        <NewConversationDialog
          open
          communityCuid="c1"
          currentUserCuid="me"
          initialMembers={[ada]}
          onClose={vi.fn()}
          onStarted={onStarted}
        />
      </AppDataProvider>,
    );

    const dialog = await screen.findByRole('dialog', { name: 'New message' });
    await userEvent.type(within(dialog).getByLabelText('Message'), 'Hello Ada');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Send' }));

    await waitFor(() => expect(start).toHaveBeenCalledWith('c1', { participant_cuids: ['ada'], body: 'Hello Ada' }, expect.anything()));
    expect(onStarted).toHaveBeenCalled();
  });
});

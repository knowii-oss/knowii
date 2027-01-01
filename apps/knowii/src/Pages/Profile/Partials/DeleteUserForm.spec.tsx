import { beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { AccountDeletionState, InstancePageProp, OwnedCommunity } from '@knowii/common';
import { formatFullDateTime, readKeptText, writeKeptText } from '@knowii/common';
import { useAskBeforeReload } from '@/Components/ui';
import { ownRecordingFixture } from '@/test-utils/events';
import DeleteUserForm from './DeleteUserForm';
import { openRequestsInWords } from './ReplaysQuestion';

const send = vi.fn();
const post = vi.fn();
const reload = vi.fn();
// The listeners of the router: "location" is an answer that loads another page in full
const listeners = vi.hoisted(() => new Set<{ type: string; callback: () => void }>());
const loadsAnotherPage = () => listeners.forEach(({ type, callback }) => type === 'location' && callback());

// The errors of the last answer
const formErrors = vi.hoisted(() => ({ now: {} as Record<string, string> }));

// The values of the instance (#1653): the texts name its contact address
const pageProps: { auth: { user: { cuid: string } }; instance?: InstancePageProp } = { auth: { user: { cuid: 'ada1' } } };

// A form with real state, to see what the dialog sends
vi.mock('@inertiajs/react', async () => {
  const { useState } = await import('react');
  return {
    useForm: <T extends object>(initial: T) => {
      const [data, setData] = useState<T>(initial);
      let sent: (data: T) => object = (now) => now;
      return {
        data,
        errors: formErrors.now,
        transform: (change: (data: T) => object) => {
          sent = change;
        },
        processing: false,
        setData: (key: keyof T, value: T[keyof T]) => setData((current) => ({ ...current, [key]: value })),
        reset: () => setData(initial),
        delete: (url: string, options: unknown) => send(url, sent(data), options),
      };
    },
    Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
      <a href={href} {...props}>
        {children}
      </a>
    ),
    router: {
      reload: (options: unknown) => reload(options),
      post: (url: string, data: unknown, options: unknown) => post(url, data, options),
      on: (type: string, callback: () => void) => {
        const entry = { type, callback };
        listeners.add(entry);
        return () => listeners.delete(entry);
      },
    },
    usePage: () => ({ props: pageProps }),
  };
});
vi.mock('ziggy-js', () => ({
  useRoute: () => (name: string, params?: Record<string, string>) => [`/${name}`, ...Object.values(params ?? {})].join('/'),
}));

const UNTIL = '2026-11-18T10:05:00+00:00';

function deletionState(state: Partial<AccountDeletionState> = {}): AccountDeletionState {
  return {
    proof: 'sign_in',
    label: 'Example account',
    confirmed_until: null,
    two_factor: false,
    status: null,
    error: null,
    delete_content: null,
    replays: null,
    ...state,
  };
}

async function openDialog(deletion?: AccountDeletionState) {
  render(<DeleteUserForm deletion={deletion} />);
  await userEvent.click(screen.getByRole('button', { name: 'Delete my account' }));
}

// The button of the page has the same name as the last button of the dialog
const dialog = () => within(screen.getByRole('dialog', { name: 'Delete your account?' }));

beforeEach(() => {
  formErrors.now = {};
  pageProps.instance = {
    operator: 'Example Ltd',
    contactEmail: 'contact@example.com',
    publisher: null,
    footerNote: null,
    footerLinks: [],
    socialLinks: [],
  };
});

describe('the replays that show the person (#1941)', () => {
  const [AGAIN, KEPT, ALONE] = [{}, { can_be_made_again: false }, { is_alone: true }];
  const films = (...changes: object[]) =>
    changes.map((change, index) => ownRecordingFixture({ event: `e${index}`, title: `Talk ${index}`, ...change }));
  const answer = (name: string) => dialog().getByRole('radio', { name });
  const open = async (replays: ReturnType<typeof films>, deletion?: AccountDeletionState) => {
    const { container } = render(<DeleteUserForm replays={replays} deletion={deletion} />);
    if (deletion?.status == null) {
      await userEvent.click(screen.getByRole('button', { name: 'Delete my account' }));
    }
    return container;
  };

  it('asks before anything is sent, with no answer chosen before, and sends the answer with the replays that it names', async () => {
    const container = await open(films(AGAIN, KEPT, ALONE));
    expect(within(container).getByText(/^You are in 3 replays\. We ask you once/)).toBeInTheDocument();
    expect(within(container).getByText('Look at them one by one')).toHaveAttribute('href', '#recordings');
    expect(dialog().getByRole('radiogroup', { name: 'You are in 3 replays. What happens with them?' })).toHaveTextContent(
      'Talk 0, 18 November 2026',
    );
    expect(dialog().getByText(/^Later, nobody can take you out of them, and nobody can put you back\./)).toBeInTheDocument();
    expect(answer('Take me out')).not.toBeChecked();
    expect(answer('Leave me in them')).not.toBeChecked();
    expect(answer('Take me out')).toBeRequired();
    expect(answer('Leave me in them')).toHaveAccessibleDescription(/^Your voice, your picture and your name stay in them\./);
    expect((await axe.run(screen.getByRole('dialog'), { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);

    await userEvent.click(answer('Take me out'));
    await userEvent.type(screen.getByLabelText(/Enter your password/), 'secret');
    await userEvent.click(dialog().getByRole('button', { name: 'Delete my account' }));
    expect(send).toHaveBeenLastCalledWith(
      '/current-user.destroy',
      { password: 'secret', delete_content: false, code: '', communities: [], replays: 'take_out', replay_events: ['e0', 'e1', 'e2'] },
      expect.anything(),
    );
    // Another replay came meanwhile: the answer was not about it
    act(() => send.mock.lastCall?.[2].onError({ replays: 'You are in another replay now.' }));
    expect(answer('Take me out')).not.toBeChecked();
  });

  it.each([
    ['one that comes back', [AGAIN], 'It goes offline now. We make it again without you.'],
    ['one that cannot', [KEPT], 'It goes offline now. We cannot make it again without you, so it is deleted now, for everybody.'],
    [
      'three, one of them alone',
      [AGAIN, AGAIN, ALONE],
      'They go offline now. We make 2 of them again without you. We cannot do that with the other one, so it is deleted now, for everybody.',
    ],
    [
      'three, two that cannot',
      [AGAIN, KEPT, ALONE],
      'They go offline now. We make 1 of them again without you. We cannot do that with the other 2, so they are deleted now, for everybody.',
    ],
    [
      'one that the members never had',
      [{ ...KEPT, replay: 'not_published' }],
      'We cannot make it again without you, so it is deleted now, for everybody.',
    ],
    [
      'one that only a newer replay has: the members keep the one of now',
      [{ ...AGAIN, in_the_replay: false, in_a_newer_replay: true }],
      'We make it again without you.',
    ],
    [
      'three, one of them is published',
      [AGAIN, { ...AGAIN, replay: 'not_published' }, { ...AGAIN, replay: 'not_published' }],
      'The one that is published goes offline now. We make them again without you.',
    ],
    [
      'three, two of them are published',
      [AGAIN, AGAIN, { ...AGAIN, replay: 'not_published' }],
      'The 2 that are published go offline now. We make them again without you.',
    ],
  ])('says what "Take me out" does: %s', async (_case, changes, words) => {
    await open(films(...changes));
    expect(answer('Take me out')).toHaveAccessibleDescription(`${words} A copy that somebody downloaded before stays with them.`);
  });

  it('asks again when another replay came after the answer, and keeps the answer when one went', async () => {
    const { rerender } = render(<DeleteUserForm replays={films(AGAIN, AGAIN)} deletion={deletionState()} />);
    await userEvent.click(screen.getByRole('button', { name: 'Delete my account' }));
    await userEvent.click(answer('Take me out'));
    rerender(<DeleteUserForm replays={films(AGAIN)} deletion={deletionState()} />);
    expect(answer('Take me out')).toBeChecked();

    rerender(<DeleteUserForm replays={films(AGAIN, AGAIN, KEPT)} deletion={deletionState()} />);
    expect(answer('Take me out')).not.toBeChecked();
    // The way to the provider does not carry the older answer either
    await userEvent.click(dialog().getByRole('button', { name: 'Confirm with Example account' }));
    expect(post).toHaveBeenLastCalledWith('/oidc.confirm-deletion', { delete_content: false }, expect.anything());
    await userEvent.click(answer('Leave me in them'));
    expect(answer('Leave me in them')).toBeChecked();
  });

  it('says that a request without an answer ends with the account, before the button and in the question', async () => {
    const words = openRequestsInWords(1) ?? '';
    const { rerender } = render(<DeleteUserForm openRequests={1} />);
    expect(screen.getByText(words)).toHaveTextContent(
      /^You told the host that you are in a replay and did not agree, and you have no answer yet\./,
    );
    await userEvent.click(screen.getByRole('button', { name: 'Delete my account' }));
    expect(screen.getByRole('dialog')).toHaveAccessibleDescription(new RegExp(`^${words}\\s*Your posts`));
    // The page asks how many there are now
    expect(reload).toHaveBeenLastCalledWith(expect.objectContaining({ only: ['ownedCommunities', 'ownReplays', 'openReplayRequests'] }));
    rerender(<DeleteUserForm openRequests={0} />);
    expect(screen.queryByText(/you have no answer yet/)).toBeNull();
    expect(openRequestsInWords(2)).toMatch(/^You told the hosts of 2 replays that you are in them/);
  });

  it('stays short with many replays, and is not there for a person who is in none', async () => {
    await open(films(...Array.from({ length: 60 }, () => AGAIN)));
    expect(
      dialog()
        .getAllByRole('listitem')
        .map((item) => item.textContent)
        .at(-1),
    ).toBe('55 more');
    expect(dialog().getAllByRole('listitem')).toHaveLength(6);
    await userEvent.click(dialog().getByRole('button', { name: 'Cancel' }));
  });

  it('takes the answer to the provider and back, and shows a refusal that comes without a replay on the page', async () => {
    await open(films(AGAIN), deletionState());
    expect(screen.getByRole('link', { name: 'Look at it' })).toBeInTheDocument();
    await userEvent.click(answer('Leave me in it'));
    await userEvent.click(dialog().getByRole('button', { name: 'Confirm with Example account' }));
    expect(post).toHaveBeenLastCalledWith(
      '/oidc.confirm-deletion',
      { delete_content: false, replays: 'leave', replay_events: ['e0'] },
      expect.anything(),
    );
    cleanup();
    await open(films(AGAIN), deletionState({ confirmed_until: UNTIL, status: UNTIL, replays: 'leave' }));
    expect(answer('Leave me in it')).toBeChecked();
    cleanup();
    formErrors.now = { replays: 'You are in a replay. Choose first.' };
    await open([]);
    expect(dialog().getByRole('alert')).toHaveTextContent('You are in a replay. Choose first.');
  });

  it('says a refusal with the question itself: a screen reader reads why it is asked again', async () => {
    formErrors.now = { replays: 'You are in another replay now. Read the list again and choose.' };
    await open(films(AGAIN, KEPT));
    const question = dialog().getByRole('radiogroup');
    expect(question).toHaveAttribute('aria-invalid', 'true');
    expect(question).toHaveAccessibleDescription(/^Later, nobody can take you out.* You are in another replay now\. Read the list again/s);
    cleanup();
    formErrors.now = {};
    await open(films(AGAIN));
    expect(dialog().getByRole('radiogroup')).not.toHaveAttribute('aria-invalid');
  });
});

describe('the communities that go with the account (#1910)', () => {
  const garden: OwnedCommunity = { cuid: 'c1', name: 'The Note Garden', slug: 'note-garden', member_count: 312, asked: null };
  const quiet: OwnedCommunity = { cuid: 'c2', name: 'Quiet Club', slug: 'quiet', member_count: 1, asked: null };
  const item = (name: string) => screen.getByText(name).closest('li') as HTMLElement;

  it('names each one with its members before the button, and leads to the way to give it to a member', async () => {
    const { container } = render(<DeleteUserForm communities={[garden, quiet]} />);

    expect(screen.getByText('You own 2 communities. They go with your account')).toBeInTheDocument();
    expect(item('The Note Garden')).toHaveTextContent('The Note Garden, 312 members');
    expect(screen.getByText('They are deleted for every member, with everything that is in them.')).toBeInTheDocument();
    const link = within(item('The Note Garden')).getByRole('link', { name: 'Give it to a member' });
    expect(link).toHaveAttribute('href', '/communities.settings/note-garden#owner');
    expect(link).toHaveAccessibleDescription('The Note Garden, 312 members');
    // Nobody to give it to
    expect(item('Quiet Club')).toHaveTextContent('Quiet Club, only you');
    expect(within(item('Quiet Club')).queryByRole('link')).not.toBeInTheDocument();
    expect(screen.getByText(/^A member becomes the owner only after they say yes\./)).toBeInTheDocument();
    expect((await axe.run(container, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
  });

  it('says that a question without a yes changes nothing, and offers no second one', () => {
    render(<DeleteUserForm communities={[{ ...garden, asked: 'Ada Lind' }]} />);

    expect(screen.getByText('You own a community. It goes with your account')).toBeInTheDocument();
    expect(item('The Note Garden')).toHaveTextContent(
      'You asked Ada Lind to become the owner. Before a yes, the community still goes with your account.',
    );
    expect(screen.queryByRole('link', { name: 'Give it to a member' })).not.toBeInTheDocument();
  });

  it('speaks of no way out for a community where nobody else is, and of nothing for a person who owns none', () => {
    const { unmount } = render(<DeleteUserForm communities={[quiet]} />);
    expect(item('Quiet Club')).toBeInTheDocument();
    expect(screen.getByText('It is deleted, with everything that is in it.')).toBeInTheDocument();
    expect(screen.queryByText(/A member becomes the owner/)).not.toBeInTheDocument();
    unmount();

    render(<DeleteUserForm communities={[]} />);
    expect(screen.queryByText(/You own/)).not.toBeInTheDocument();
  });

  it.each([
    ['a password', undefined],
    ['a new sign-in', deletionState({ confirmed_until: UNTIL })],
  ])('with %s, sends the ones that it names, and says when another one came since', async (_proof, deletion) => {
    const { rerender } = render(<DeleteUserForm deletion={deletion} communities={[garden]} />);
    await userEvent.click(screen.getByRole('button', { name: 'Delete my account' }));
    if (deletion === undefined) {
      await userEvent.type(dialog().getByLabelText('Enter your password to confirm.'), 'password');
    }
    await userEvent.click(dialog().getByRole('button', { name: 'Delete my account and this community' }));
    expect(send).toHaveBeenCalledExactlyOnceWith(
      '/current-user.destroy',
      expect.objectContaining({ communities: ['c1'] }),
      expect.anything(),
    );

    // The answer: nothing is deleted, and the list of now
    formErrors.now = { communities: 'You own another community now.' };
    rerender(<DeleteUserForm deletion={deletion} communities={[garden, quiet]} />);
    expect(dialog().getByRole('alert')).toHaveTextContent('You own another community now.');
    expect(screen.getByRole('dialog')).toHaveAccessibleDescription(/The Note Garden \(312 members\), Quiet Club \(only you\)/);
    await userEvent.click(dialog().getByRole('button', { name: 'Delete my account and 2 communities' }));
    expect(send).toHaveBeenLastCalledWith(
      '/current-user.destroy',
      expect.objectContaining({ communities: ['c1', 'c2'] }),
      expect.anything(),
    );
  });

  it('reads them again when the dialog opens, and names them in its description', async () => {
    reload.mockClear();
    const { rerender } = render(<DeleteUserForm communities={[garden]} />);
    await userEvent.click(screen.getByRole('button', { name: 'Delete my account' }));
    expect(reload).toHaveBeenCalledExactlyOnceWith(
      expect.objectContaining({ only: ['ownedCommunities', 'ownReplays', 'openReplayRequests'] }),
    );

    const names = /^We delete this community with your account, for every member: The Note Garden \(312 members\)\. Your posts, comments/;
    expect(screen.getByRole('dialog', { name: 'Delete your account?' })).toHaveAccessibleDescription(names);
    rerender(<DeleteUserForm communities={[{ ...garden, member_count: 313 }, quiet]} />);
    expect(screen.getByRole('dialog', { name: 'Delete your account?' })).toHaveAccessibleDescription(
      /^We delete these communities with your account, for every member: The Note Garden \(313 members\), Quiet Club \(only you\)\. Your posts/,
    );
    // Nobody else is in it
    rerender(<DeleteUserForm communities={[quiet]} />);
    expect(screen.getByRole('dialog', { name: 'Delete your account?' })).toHaveAccessibleDescription(
      /^We delete this community with your account: Quiet Club \(only you\)\. Your posts/,
    );
    // The member said yes meanwhile
    rerender(<DeleteUserForm communities={[]} />);
    expect(screen.getByRole('dialog', { name: 'Delete your account?' })).toHaveAccessibleDescription(/^Your posts, comments/);
    expect(dialog().getByRole('button', { name: 'Delete my account' })).toBeVisible();
  });
});

describe('DeleteUserForm (#1344)', () => {
  it('tells what stays and offers the box, not ticked by default', async () => {
    await openDialog();

    expect(screen.getByRole('dialog', { name: 'Delete your account?' })).toHaveAccessibleDescription(
      'Your posts, comments, resources and messages in the communities of other people stay there under the name "Deleted member". Delete what you want removed before you delete your account, or tick the box below. Afterwards, write to contact@example.com to have content removed. This cannot be undone.',
    );
    const box = screen.getByRole('checkbox', { name: 'Also delete my posts, comments and messages' });
    expect(box).not.toBeChecked();
  });

  it('names the operator of the site when the instance gives no contact address (#1653)', async () => {
    delete pageProps.instance;
    await openDialog();

    expect(screen.getByRole('dialog', { name: 'Delete your account?' })).toHaveAccessibleDescription(
      'Your posts, comments, resources and messages in the communities of other people stay there under the name "Deleted member". Delete what you want removed before you delete your account, or tick the box below. Afterwards, write to the operator of this site to have content removed. This cannot be undone.',
    );
  });

  it('with a password and two-factor authentication, asks for the code after the password', async () => {
    await openDialog(deletionState({ proof: 'password', two_factor: true }));

    const password = screen.getByLabelText('Enter your password to confirm.');
    // At the title: the person reads what goes first (#1910)
    expect(dialog().getByRole('button', { name: 'Close' })).toHaveFocus();
    await userEvent.type(password, 'secret');
    await userEvent.type(screen.getByLabelText('Enter the code of your authenticator app or a recovery code.'), '123456');
    await userEvent.click(dialog().getByRole('button', { name: 'Delete my account' }));

    expect(send).toHaveBeenLastCalledWith(
      '/current-user.destroy',
      { password: 'secret', delete_content: false, code: '123456', communities: [] },
      expect.anything(),
    );
  });

  it('with a password and without two-factor authentication, shows no code field', async () => {
    await openDialog(deletionState({ proof: 'password' }));

    expect(screen.queryByLabelText('Enter the code of your authenticator app or a recovery code.')).not.toBeInTheDocument();
  });

  it('sends delete_content false when the box stays off', async () => {
    await openDialog();

    await userEvent.type(screen.getByLabelText(/Enter your password/), 'secret');
    await userEvent.click(dialog().getByRole('button', { name: 'Delete my account' }));

    expect(send).toHaveBeenLastCalledWith(
      '/current-user.destroy',
      { password: 'secret', delete_content: false, code: '', communities: [] },
      expect.anything(),
    );
  });

  it('sends delete_content true when the box is ticked, with the keyboard too', async () => {
    await openDialog();

    await userEvent.type(screen.getByLabelText(/Enter your password/), 'secret');
    const box = screen.getByRole('checkbox', { name: 'Also delete my posts, comments and messages' });
    box.focus();
    await userEvent.keyboard(' ');
    expect(box).toBeChecked();
    await userEvent.click(dialog().getByRole('button', { name: 'Delete my account' }));

    expect(send).toHaveBeenLastCalledWith(
      '/current-user.destroy',
      { password: 'secret', delete_content: true, code: '', communities: [] },
      expect.anything(),
    );
  });

  it('says under the box what stays, and links the line to the box (#1603)', async () => {
    await openDialog();

    const box = screen.getByRole('checkbox', { name: 'Also delete my posts, comments and messages' });
    expect(box).toHaveAccessibleDescription(
      'Your resources, pages and lessons stay, under the name "Deleted member". A post or a comment that has replies stays as an empty marker.',
    );
  });

  it('removes the texts that the account did not send once the account is deleted (#1622)', async () => {
    const text = { fields: { title: 'Draft', body: 'Not sent' }, changedAt: Date.now(), base: null };
    writeKeptText({ account: 'ada1', kind: 'post', place: 's1' }, text);
    writeKeptText({ account: 'bob1', kind: 'post', place: 's1' }, text);
    await openDialog();
    await userEvent.type(screen.getByLabelText(/Enter your password/), 'secret');
    await userEvent.click(dialog().getByRole('button', { name: 'Delete my account' }));
    expect(readKeptText({ account: 'ada1', kind: 'post', place: 's1' })).not.toBeNull();

    act(loadsAnotherPage);

    expect(readKeptText({ account: 'ada1', kind: 'post', place: 's1' })).toBeNull();
    expect(readKeptText({ account: 'bob1', kind: 'post', place: 's1' })).not.toBeNull();
  });

  // The words of the profile form are on the same page (#1580)
  function OtherForm() {
    useAskBeforeReload(true);
    return null;
  }
  const browserAsks = () => {
    const event = new Event('beforeunload', { cancelable: true });
    window.dispatchEvent(event);
    return event.defaultPrevented;
  };

  it('leaves the page without a question of the browser once the account is deleted, and not before', async () => {
    render(<OtherForm />);
    await openDialog();
    await userEvent.type(screen.getByLabelText(/Enter your password/), 'secret');
    // Another answer that loads a page, as the one of the sign-in provider
    act(loadsAnotherPage);
    expect(browserAsks()).toBe(true);

    await userEvent.click(dialog().getByRole('button', { name: 'Delete my account' }));
    expect(browserAsks()).toBe(true);
    act(loadsAnotherPage);

    expect(browserAsks()).toBe(false);
  });

  it('keeps the question after a refusal: the account and the page are still there', async () => {
    writeKeptText(
      { account: 'ada1', kind: 'post', place: 's1' },
      { fields: { title: '', body: 'Mine' }, changedAt: Date.now(), base: null },
    );
    render(<OtherForm />);
    await openDialog();
    await userEvent.type(screen.getByLabelText(/Enter your password/), 'wrong');
    await userEvent.click(dialog().getByRole('button', { name: 'Delete my account' }));
    act(() => (send.mock.lastCall?.[2] as { onFinish: () => void }).onFinish());
    act(loadsAnotherPage);

    expect(browserAsks()).toBe(true);
    expect(readKeptText({ account: 'ada1', kind: 'post', place: 's1' })).not.toBeNull();
    window.localStorage.clear();
  });
});

describe('DeleteUserForm for an account without a password (#1521)', () => {
  it('has no password field: it explains the step and offers to confirm with the provider', async () => {
    await openDialog(deletionState());

    expect(screen.queryByLabelText(/Enter your password/)).not.toBeInTheDocument();
    expect(
      screen.getByText(
        'Your account has no password. To confirm that it is you, sign in again with Example account. You then come back here, and you can delete your account for a few minutes.',
      ),
    ).toBeInTheDocument();
    expect(dialog().queryByRole('button', { name: 'Delete my account' })).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Confirm with Example account' })).toHaveFocus();
    expect(screen.getByRole('checkbox', { name: 'Also delete my posts, comments and messages' })).not.toBeChecked();
  });

  it('starts the proof with a POST that carries the choice of the box', async () => {
    await openDialog(deletionState());

    await userEvent.click(screen.getByRole('checkbox', { name: 'Also delete my posts, comments and messages' }));
    await userEvent.click(screen.getByRole('button', { name: 'Confirm with Example account' }));

    expect(post).toHaveBeenLastCalledWith('/oidc.confirm-deletion', { delete_content: true }, expect.anything());
    expect(send).not.toHaveBeenCalledWith('/current-user.destroy', expect.anything(), expect.anything());
  });

  it('after a valid proof, opens again by itself, says until when it holds, and keeps the box', async () => {
    send.mockClear();
    render(<DeleteUserForm deletion={deletionState({ confirmed_until: UNTIL, status: UNTIL, delete_content: true })} />);

    const status = await screen.findByRole('status');
    expect(status).toHaveTextContent(
      `You confirmed with Example account. You can delete your account until ${formatFullDateTime(new Date(UNTIL), null)}.`,
    );
    expect(screen.queryByRole('button', { name: 'Confirm with Example account' })).not.toBeInTheDocument();
    expect(screen.queryByLabelText(/Enter your password/)).not.toBeInTheDocument();
    const box = screen.getByRole('checkbox', { name: 'Also delete my posts, comments and messages' });
    expect(box).toBeChecked();
    const final = dialog().getByRole('button', { name: 'Delete my account' });
    expect(final).toHaveFocus();

    await userEvent.click(final);
    expect(send).toHaveBeenLastCalledWith(
      '/current-user.destroy',
      { password: '', delete_content: true, code: '', communities: [] },
      expect.anything(),
    );
  });

  it('after a valid proof, asks for the code when two-factor authentication is on', async () => {
    render(<DeleteUserForm deletion={deletionState({ confirmed_until: UNTIL, status: UNTIL, two_factor: true })} />);

    const code = await screen.findByLabelText('Enter the code of your authenticator app or a recovery code.');
    expect(dialog().getByRole('button', { name: 'Close' })).toHaveFocus();
    await userEvent.type(code, '123456');
    await userEvent.click(dialog().getByRole('button', { name: 'Delete my account' }));

    expect(send).toHaveBeenLastCalledWith(
      '/current-user.destroy',
      { password: '', delete_content: false, code: '123456', communities: [] },
      expect.anything(),
    );
  });

  it('after a refused proof, opens again with the reason as an alert and offers to try again, with the box as it was', async () => {
    render(
      <DeleteUserForm deletion={deletionState({ error: 'The sign-in provider did not confirm a new sign-in.', delete_content: true })} />,
    );

    expect(await screen.findByRole('alert')).toHaveTextContent('The sign-in provider did not confirm a new sign-in.');
    expect(screen.getByRole('button', { name: 'Confirm with Example account' })).toHaveFocus();
    expect(screen.getByRole('checkbox', { name: 'Also delete my posts, comments and messages' })).toBeChecked();
  });

  it('when the dialog that opened by itself closes, the focus goes to the button that opens it', async () => {
    render(<DeleteUserForm deletion={deletionState({ error: 'The sign-in provider did not confirm a new sign-in.' })} />);

    await userEvent.click(await screen.findByRole('button', { name: 'Cancel' }));

    await waitFor(() => expect(screen.getByRole('button', { name: 'Delete my account' })).toHaveFocus(), { timeout: 2000 });
  });

  it('without a way to make the proof, shows no button and tells whom to write to', () => {
    render(<DeleteUserForm deletion={deletionState({ proof: 'unavailable', label: null })} />);

    expect(screen.queryByRole('button', { name: 'Delete my account' })).not.toBeInTheDocument();
    expect(
      screen.getByText(
        'This account has no password and no connected sign-in account, so it cannot confirm its deletion here. Write to contact@example.com to have it deleted.',
      ),
    ).toBeInTheDocument();
  });

  it('without a way to make the proof and without a contact address, tells to write to the operator of the site (#1653)', () => {
    pageProps.instance = { operator: 'Example Ltd', contactEmail: '', publisher: null, footerNote: null, footerLinks: [], socialLinks: [] };
    render(<DeleteUserForm deletion={deletionState({ proof: 'unavailable', label: null })} />);

    expect(
      screen.getByText(
        'This account has no password and no connected sign-in account, so it cannot confirm its deletion here. Write to the operator of this site to have it deleted.',
      ),
    ).toBeInTheDocument();
  });
});

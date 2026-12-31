import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { CommunityMember, CommunityRole, EndedOwnershipOffer, OwnershipOffer, Paginated } from '@knowii/common';
import { AppDataProvider, knowiiApiClient, secondFactorIsOn } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import { choiceEnds } from '@/test-utils/choice-ends';
import TransferOwnershipForm from './TransferOwnershipForm';

const member = (cuid: string, name: string, role: CommunityRole): CommunityMember => ({
  cuid,
  name,
  username: name.toLowerCase(),
  headline: '',
  role,
  member_since: '2026-11-01T10:00:00.000000Z',
  tags: [],
  in_member_list: true,
});

const page = (items: CommunityMember[], nextOffset: number | null = null): Paginated<CommunityMember> => ({
  items,
  pagination: {
    limit: 100,
    offset: 0,
    previousOffset: null,
    nextOffset,
    currentPage: 1,
    pageCount: 1,
    totalCount: items.length,
  } as Paginated<CommunityMember>['pagination'],
});

const everyone = [
  member('o', 'Olivia', 'owner'),
  member('a', 'Alan', 'admin'),
  member('g', 'Grace', 'admin'),
  member('m', 'Margaret', 'moderator'),
  member('u', 'Ursula', 'member'),
];

const onChanged = vi.fn();

const offerTo = (cuid: string, name: string, canBecomeMember = false): OwnershipOffer => ({
  cuid: `question-to-${cuid}`,
  owner: { cuid: 'o', name: 'Olivia', username: 'olivia' } as OwnershipOffer['owner'],
  member: { cuid, name, username: name.toLowerCase() } as OwnershipOffer['member'],
  accept_member_role: canBecomeMember,
  created_at: '2026-12-30T09:00:00.000000Z',
  ends_at: '2027-01-06T09:00:00.000000Z',
});

const asked = { ok: true as const, message: '', data: offerTo('u', 'Ursula') };

interface FormProps {
  twoFactor?: boolean;
  hasPlans?: boolean;
  offer?: OwnershipOffer | null;
  ended?: EndedOwnershipOffer | null;
}

const form = (props: FormProps = {}) => (
  <AppDataProvider>
    <TransferOwnershipForm communityCuid="c1" communityName="Tests" offer={null} onChanged={onChanged} {...props} />
    <Toaster />
  </AppDataProvider>
);

const renderForm = (props: FormProps = {}) => render(form(props));

const CODE_LABEL = 'The code of your authenticator app or a recovery code';

async function openDialog() {
  await userEvent.click(screen.getByRole('button', { name: 'Ask a member' }));
  return screen.findByRole('dialog', { name: 'Ask a member to become the owner of Tests' });
}

const newOwnerField = (dialog: HTMLElement) => within(dialog).findByRole('combobox', { name: 'New owner (a member of the community)' });

async function choose(dialog: HTMLElement, name: RegExp) {
  await userEvent.click(await newOwnerField(dialog));
  await userEvent.click(await screen.findByRole('option', { name }));
  await choiceEnds();
}

async function send(dialog: HTMLElement) {
  await userEvent.type(within(dialog).getByLabelText('Your password, to confirm'), 'secret');
  await userEvent.click(within(dialog).getByRole('button', { name: 'Send the question' }));
}

// A date of another year is written with its year
beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-30T12:00:00Z') });
});
afterEach(() => {
  vi.useRealTimers();
});

describe('TransferOwnershipForm', () => {
  beforeEach(() => {
    vi.restoreAllMocks();
    onChanged.mockClear();
    vi.spyOn(knowiiApiClient.communities.members, 'list').mockResolvedValue({ ok: true, message: '', data: page(everyone) });
  });

  it('starts again when it opens again after a list that did not load (#1595)', async () => {
    const list = vi
      .spyOn(knowiiApiClient.communities.members, 'list')
      .mockResolvedValue({ ok: false, status: 500, message: 'x', errors: {} });
    renderForm();
    const dialog = await openDialog();
    expect(await within(dialog).findByText('The members of the community did not load.')).toBeInTheDocument();
    await userEvent.click(within(dialog).getByRole('button', { name: 'Cancel' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());

    list.mockReturnValue(new Promise(() => undefined));
    const again = await openDialog();
    expect(within(again).queryByText('The members of the community did not load.')).not.toBeInTheDocument();
    expect(within(again).queryByRole('button', { name: 'Try again' })).not.toBeInTheDocument();
  });

  it('offers every member and sends the chosen one with the password (#1339, #1910)', async () => {
    const ask = vi.spyOn(knowiiApiClient.communities, 'askNewOwner').mockResolvedValue(asked);
    renderForm();
    expect(
      screen.getByText(/Nothing changes before this person says yes\..* Only the new owner can give it back to you\.$/),
    ).toBeInTheDocument();
    const dialog = await openDialog();

    const field = await newOwnerField(dialog);
    await waitFor(() => expect(field).toHaveFocus());
    await userEvent.click(field);
    const options = await screen.findAllByRole('option');
    expect(options.map((option) => option.textContent)).toEqual([
      'Alan @alan · Admin',
      'Grace @grace · Admin',
      'Margaret @margaret · Moderator',
      'Ursula @ursula · Member',
    ]);
    await userEvent.click(screen.getByRole('option', { name: /^Ursula/ }));
    // Before the password: what both people become
    expect(within(dialog).getByText(/is the owner of/)).toHaveTextContent('After a yes, Ursula (@ursula) is the owner of Tests.');
    expect(within(dialog).getByText('You become an admin.')).toBeInTheDocument();
    expect(field).toHaveAccessibleDescription('After a yes, Ursula (@ursula) is the owner of Tests. You become an admin.');
    await send(dialog);

    await waitFor(() => expect(ask).toHaveBeenCalledWith('c1', { member: 'u', password: 'secret' }));
    await waitFor(() => expect(onChanged).toHaveBeenCalledOnce());
    expect(within(dialog).queryByLabelText(CODE_LABEL)).not.toBeInTheDocument();
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    expect(screen.getByRole('region', { name: 'Status messages' })).toHaveTextContent('You asked Ursula');
  });

  const OR_A_MEMBER =
    'You become an admin, or a member when the team has no free place at that moment. A member cannot manage this community.';

  it.each([
    ['a member', /^Ursula/, 'u', true],
    ['a moderator, who leaves a place', /^Margaret/, 'm', false],
    ['an admin, who leaves a place', /^Alan/, 'a', false],
  ])('says with plans what the owner can become, and sends that they read it: %s', async (_case, name, cuid, canBecomeMember) => {
    const ask = vi.spyOn(knowiiApiClient.communities, 'askNewOwner').mockResolvedValue(asked);
    renderForm({ hasPlans: true });
    const dialog = await openDialog();

    await choose(dialog, name);
    // A screen reader hears the choice
    expect(
      within(dialog)
        .getByText(/is the owner of/)
        .closest('[role="status"]'),
    ).not.toBeNull();
    expect(within(dialog).queryByText(OR_A_MEMBER) !== null).toBe(canBecomeMember);
    expect(within(dialog).queryByText('You become an admin.') !== null).toBe(!canBecomeMember);
    await send(dialog);

    await waitFor(() =>
      expect(ask).toHaveBeenCalledWith('c1', {
        member: cuid,
        password: 'secret',
        ...(canBecomeMember ? { accept_member_role: true } : {}),
      }),
    );
    await waitFor(() => expect(onChanged).toHaveBeenCalledOnce());
  });

  it('asks nobody when the owner did not read what they can become: they read it and press again', async () => {
    const ask = vi.spyOn(knowiiApiClient.communities, 'askNewOwner').mockResolvedValueOnce({
      ok: false,
      status: 400,
      message: 'Invalid',
      errors: { accept_member_role: ['Send `accept_member_role: true` when you agree.'] },
    });
    renderForm();
    const dialog = await openDialog();
    await choose(dialog, /^Ursula/);
    await send(dialog);

    expect(await within(dialog).findByText(OR_A_MEMBER)).toBeInTheDocument();
    expect(within(dialog).getByRole('alert')).toHaveTextContent('The team has no free place now.');
    // The words of the API are for a program
    expect(screen.queryByText(/accept_member_role/)).not.toBeInTheDocument();
    expect(onChanged).not.toHaveBeenCalled();

    // The answer was about Ursula. An admin leaves a place, and the error goes with the other choice
    await choose(dialog, /^Alan/);
    expect(within(dialog).getByText('You become an admin.')).toBeInTheDocument();
    expect(within(dialog).queryByRole('alert')).not.toBeInTheDocument();
    await choose(dialog, /^Ursula/);
    expect(within(dialog).getByText(OR_A_MEMBER)).toBeInTheDocument();

    ask.mockResolvedValueOnce(asked);
    await userEvent.click(within(dialog).getByRole('button', { name: 'Send the question' }));
    await waitFor(() => expect(ask).toHaveBeenLastCalledWith('c1', { member: 'u', password: 'secret', accept_member_role: true }));
    await waitFor(() => expect(onChanged).toHaveBeenCalledOnce());
  });

  it('closes and shows the question of another tab when one is open already', async () => {
    vi.spyOn(knowiiApiClient.communities, 'askNewOwner').mockResolvedValue({
      ok: false,
      status: 409,
      message: 'You asked a member already.',
      errors: {},
    });
    const view = renderForm();
    const dialog = await openDialog();
    await choose(dialog, /^Ursula/);
    await send(dialog);

    await waitFor(() => expect(onChanged).toHaveBeenCalledOnce());
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    expect(screen.getByRole('region', { name: 'Status messages' })).toHaveTextContent('You asked a member already.');

    // The button that opened the dialog is gone: the focus is not lost
    view.rerender(form({ offer: offerTo('a', 'Alan') }));
    expect(screen.queryByRole('button', { name: 'Ask a member' })).not.toBeInTheDocument();
    await waitFor(() => expect(screen.getByText('Alan').closest('[tabindex="-1"]')).toHaveFocus());
  });

  it('says beside the form that the owner asked too often: this is not about the member', async () => {
    const message = 'You asked 5 times today. You can ask again tomorrow.';
    vi.spyOn(knowiiApiClient.communities, 'askNewOwner').mockResolvedValue({
      ok: false,
      status: 422,
      message,
      errors: { questions: [message] },
    });
    renderForm();
    const dialog = await openDialog();
    await choose(dialog, /^Ursula/);
    await send(dialog);

    await waitFor(() => expect(screen.getByRole('region', { name: 'Status messages' })).toHaveTextContent(message));
    expect(within(dialog).queryByRole('alert')).not.toBeInTheDocument();
  });

  it.each([
    [{ member: 'Ursula', said_no: true }, 'Ursula said no to your question. You can ask again.'],
    [{ member: 'Ursula', said_no: false }, 'Your question to Ursula ended without an answer. You can ask again.'],
    [{ member: null, said_no: false }, 'Your last question ended without an answer. You can ask again.'],
  ])('says how the last question ended, beside the button for the next one (%o)', (ended, words) => {
    renderForm({ ended });
    expect(screen.getByText(/You can ask again/)).toHaveTextContent(words);
    expect(screen.getByRole('button', { name: 'Ask a member' })).toBeInTheDocument();
  });

  describe('while a question is open', () => {
    it.each([
      [false, 'After a yes, you become an admin.'],
      [true, 'After a yes, you become an admin, or a member when the team has no free place at that moment.'],
    ])('says whom the owner asked, until when, and what comes after a yes (can become a member: %s)', async (canBecomeMember, words) => {
      const { container } = renderForm({ offer: offerTo('u', 'Ursula', canBecomeMember) });

      expect(screen.getByText(/You asked/).closest('p')).toHaveTextContent(
        /^You asked Ursula \(@ursula\) to become the owner\. The question ends on Wed 6 Jan 2027, 09:00 [^.]+\. Nothing changes before a yes\.$/,
      );
      expect(screen.getByText(words)).toBeInTheDocument();
      expect(screen.queryByRole('button', { name: 'Ask a member' })).not.toBeInTheDocument();
      expect((await axe.run(container, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
    });

    it('takes the question back with one press, and the focus stays in the section', async () => {
      const end = vi.spyOn(knowiiApiClient.communities, 'endOwnershipOffer').mockResolvedValue({ ok: true, message: '', data: undefined });
      const view = renderForm({ offer: offerTo('u', 'Ursula') });
      await userEvent.click(screen.getByRole('button', { name: 'Take the question back' }));

      expect(end).toHaveBeenCalledExactlyOnceWith('c1', 'question-to-u');
      await waitFor(() => expect(onChanged).toHaveBeenCalledOnce());
      expect(screen.getByRole('region', { name: 'Status messages' })).toHaveTextContent('You took the question back');
      view.rerender(form());
      expect(screen.getByRole('button', { name: 'Ask a member' })).toBeInTheDocument();
      expect(document.body).not.toHaveFocus();
    });

    it('takes the question back one time while the answer of the server is under way', async () => {
      const end = vi.spyOn(knowiiApiClient.communities, 'endOwnershipOffer').mockReturnValue(new Promise(() => undefined));
      renderForm({ offer: offerTo('u', 'Ursula') });
      await userEvent.dblClick(screen.getByRole('button', { name: 'Take the question back' }));
      expect(end).toHaveBeenCalledOnce();
    });

    it('leaves the focus where it is when somebody else ends the question', () => {
      const other = document.body.appendChild(document.createElement('button'));
      const view = renderForm({ offer: offerTo('u', 'Ursula') });
      other.focus();
      view.rerender(form());
      expect(other).toHaveFocus();
      other.remove();
    });

    it('says that it is over when somebody answered first, and reads the page again', async () => {
      vi.spyOn(knowiiApiClient.communities, 'endOwnershipOffer').mockResolvedValue({ ok: false, status: 409, message: 'x', errors: {} });
      renderForm({ offer: offerTo('u', 'Ursula') });
      await userEvent.click(screen.getByRole('button', { name: 'Take the question back' }));

      await waitFor(() => expect(onChanged).toHaveBeenCalledOnce());
      expect(screen.getByRole('region', { name: 'Status messages' })).toHaveTextContent('This question is over.');
    });

    it('keeps the question and says why when it could not be taken back', async () => {
      const end = vi.spyOn(knowiiApiClient.communities, 'endOwnershipOffer').mockResolvedValueOnce({
        ok: false,
        status: 500,
        message: 'We could not do it',
        errors: {},
      });
      renderForm({ offer: offerTo('u', 'Ursula') });
      await userEvent.click(screen.getByRole('button', { name: 'Take the question back' }));

      expect(await screen.findByText('We could not do it')).toBeInTheDocument();
      expect(screen.getByRole('button', { name: 'Take the question back' })).toBeInTheDocument();
      expect(onChanged).not.toHaveBeenCalled();
      // The next try starts without the words of the one before
      end.mockReturnValue(new Promise(() => undefined));
      await userEvent.click(screen.getByRole('button', { name: 'Take the question back' }));
      expect(screen.queryByText('We could not do it')).not.toBeInTheDocument();
    });
  });

  it.each([
    [
      'the person left meanwhile',
      { status: 404, message: 'This is not here any more. Reload the page.' },
      'This person is not a member any more. Choose another new owner.',
      false,
    ],
    [
      'the person cannot own a community',
      { status: 422, message: 'This member cannot own a community at the moment. Choose another new owner' },
      'This member cannot own a community at the moment. Choose another new owner',
      true,
    ],
  ])('says at the field that the choice does not work, and the focus goes there: %s', async (_case, refusal, words, isListed) => {
    vi.spyOn(knowiiApiClient.communities, 'askNewOwner').mockResolvedValue({ ok: false, errors: {}, ...refusal });
    renderForm();
    const dialog = await openDialog();
    await choose(dialog, /^Ursula/);
    await send(dialog);

    expect(await within(dialog).findByRole('alert')).toHaveTextContent(words);
    const field = await newOwnerField(dialog);
    await waitFor(() => expect(field).toHaveFocus());
    expect(field).toHaveAttribute('aria-invalid', 'true');
    // Never the name of a person who is gone, in the list or over the password
    expect(within(dialog).queryByText(/is the owner of/) !== null).toBe(isListed);
    await userEvent.click(field);
    const alan = await screen.findByRole('option', { name: /^Alan/ });
    expect(screen.queryByRole('option', { name: /^Ursula/ }) !== null).toBe(isListed);
    expect(onChanged).not.toHaveBeenCalled();
    // The error is about the person before
    await userEvent.click(alan);
    expect(within(dialog).queryByRole('alert')).not.toBeInTheDocument();
  });

  it('finds a person of a small community by the first letters, and says that a search is under way in a large one', async () => {
    const list = vi.mocked(knowiiApiClient.communities.members.list);
    const view = renderForm();
    let dialog = await openDialog();
    await userEvent.type(await newOwnerField(dialog), 'urs');
    expect(await screen.findAllByRole('option')).toHaveLength(1);
    expect(screen.getByRole('option', { name: /^Ursula/ })).toBeInTheDocument();
    view.unmount();

    list.mockImplementation((_community, _limit, _offset, search) =>
      search === undefined ? Promise.resolve({ ok: true, message: '', data: page(everyone, 100) }) : new Promise(() => undefined),
    );
    renderForm();
    dialog = await openDialog();
    await userEvent.type(await newOwnerField(dialog), 'zoe');
    expect((await screen.findAllByText('Searching…')).length).toBeGreaterThan(0);
    expect(screen.queryByText('No member has this name or username')).not.toBeInTheDocument();
  });

  it('finds a person by the username', async () => {
    vi.spyOn(knowiiApiClient.communities.members, 'list').mockResolvedValue({
      ok: true,
      message: '',
      data: page([...everyone, { ...member('n', 'Nele Brandt', 'member'), username: 'greenhouse' }]),
    });
    renderForm();
    const dialog = await openDialog();
    const field = await newOwnerField(dialog);
    for (const words of ['greenhouse', '@greenhouse']) {
      await userEvent.clear(field);
      await userEvent.type(field, words);
      expect(await screen.findAllByRole('option')).toHaveLength(1);
      expect(screen.getByRole('option', { name: /^Nele Brandt/ })).toBeInTheDocument();
    }
  });

  it('keeps nothing of a try after the close', async () => {
    vi.spyOn(knowiiApiClient.communities, 'askNewOwner').mockResolvedValue({
      ok: false,
      status: 400,
      message: 'Invalid',
      errors: {
        accept_member_role: ['No place'],
        password: ['The password is not correct. Try again.'],
        code: ['The code is not correct.'],
      },
    });
    renderForm({ twoFactor: true });
    const dialog = await openDialog();
    await choose(dialog, /^Ursula/);
    await userEvent.type(within(dialog).getByLabelText(CODE_LABEL), '123456');
    await send(dialog);
    // The first field with an error, from the top
    await waitFor(() => expect(within(dialog).getByLabelText('Your password, to confirm')).toHaveFocus());
    expect(within(dialog).getByText(OR_A_MEMBER)).toBeInTheDocument();
    await userEvent.click(within(dialog).getByRole('button', { name: 'Cancel' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());

    const again = await openDialog();
    const field = await newOwnerField(again);
    expect(field).toHaveValue('');
    expect(within(again).getByLabelText('Your password, to confirm')).toHaveValue('');
    expect(within(again).getByLabelText(CODE_LABEL)).toHaveValue('');
    expect(within(again).queryByRole('alert')).not.toBeInTheDocument();
    expect(within(again).queryByText(/is the owner of/)).not.toBeInTheDocument();
    // What the server said about Ursula is over too
    await choose(again, /^Ursula/);
    expect(within(again).getByText('You become an admin.')).toBeInTheDocument();
  });

  it('keeps the choice and the focus of the first field while the form is sent', async () => {
    let answer: (value: { ok: false; status: number; message: string; errors: Record<string, string[]> }) => void = () => undefined;
    const ask = vi.spyOn(knowiiApiClient.communities, 'askNewOwner').mockImplementation(() => new Promise((resolve) => (answer = resolve)));
    renderForm();
    const dialog = await openDialog();
    await userEvent.type(await within(dialog).findByLabelText('Your password, to confirm'), 'secret');
    await choose(dialog, /^Ursula/);
    const field = await newOwnerField(dialog);
    expect(field).toHaveFocus();
    // Enter in the closed field sends the form
    fireEvent.submit(field.closest('form') as HTMLFormElement);
    await waitFor(() => expect(ask).toHaveBeenCalledOnce());
    expect(field).toBeEnabled();
    await choose(dialog, /^Alan/);
    expect(within(dialog).getByText(/is the owner of/)).toHaveTextContent('After a yes, Ursula (@ursula) is the owner of Tests.');

    answer({ ok: false, status: 500, message: 'We could not do it', errors: {} });
    await waitFor(() => expect(within(dialog).getByRole('button', { name: 'Send the question' })).not.toHaveAttribute('aria-busy', 'true'));
    expect(field).toHaveFocus();
  });

  it('offers everybody that the server finds, also when the field alone would not find the name', async () => {
    const found: Record<string, CommunityMember[]> = {
      soren: [member('s', 'Søren', 'member')],
      'jane smith': [member('j', 'Jane Mary Smith', 'member')],
    };
    const list = vi
      .spyOn(knowiiApiClient.communities.members, 'list')
      .mockImplementation((_community, _limit, _offset, search) =>
        Promise.resolve({ ok: true as const, message: '', data: search ? page(found[search] ?? []) : page(everyone, 100) }),
      );
    renderForm();
    const dialog = await openDialog();
    const field = await newOwnerField(dialog);

    await userEvent.type(field, 'soren');
    expect(await screen.findByRole('option', { name: /^Søren/ })).toBeInTheDocument();
    await userEvent.clear(field);
    await userEvent.type(field, 'jane smith');
    expect(await screen.findByRole('option', { name: /^Jane Mary Smith/ })).toBeInTheDocument();
    // An answer counts for its own words
    expect(screen.getAllByRole('option')).toHaveLength(1);
    // The most that the API gives, so that nobody of a common name is left out without a word
    expect(list).toHaveBeenLastCalledWith('c1', 100, 0, 'jane smith');
  });

  it('finds a member of a large community on the server, and says so when the search does not work', async () => {
    const list = vi
      .spyOn(knowiiApiClient.communities.members, 'list')
      .mockImplementation((_community, _limit, _offset, search) =>
        Promise.resolve(
          search === 'zoe'
            ? { ok: true as const, message: '', data: page([member('z', 'Zoe', 'member')]) }
            : search === undefined || search === ''
              ? { ok: true as const, message: '', data: page(everyone, 100) }
              : { ok: false as const, status: 500, message: 'We could not load the members.', errors: {} },
        ),
      );
    renderForm();
    const dialog = await openDialog();
    const field = await newOwnerField(dialog);

    await userEvent.type(field, 'broken');
    expect(await within(dialog).findByRole('alert')).toHaveTextContent('We could not load the members.');
    expect(screen.queryByText('No member has this name or username')).not.toBeInTheDocument();

    await userEvent.clear(field);
    await userEvent.type(field, 'zoe');
    await userEvent.click(await screen.findByRole('option', { name: /^Zoe/ }));
    expect(field).toHaveValue('Zoe');
    expect(within(dialog).getByText(/is the owner of/)).toHaveTextContent('After a yes, Zoe (@zoe) is the owner of Tests.');
    expect(list).toHaveBeenCalledWith('c1', expect.any(Number), 0, 'zoe');
  });

  it('asks the server for no search when the first page holds everybody', async () => {
    const list = vi.mocked(knowiiApiClient.communities.members.list);
    renderForm();
    const dialog = await openDialog();
    await userEvent.type(await newOwnerField(dialog), 'nobody');
    expect((await screen.findAllByText('No member has this name or username')).length).toBeGreaterThan(0);
    await new Promise((resolve) => setTimeout(resolve, 250));
    expect(list).toHaveBeenCalledTimes(1);
  });

  it('asks an owner with two-factor authentication for the code and sends it', async () => {
    const ask = vi.spyOn(knowiiApiClient.communities, 'askNewOwner').mockResolvedValue(asked);
    renderForm({ twoFactor: true });
    const dialog = await openDialog();

    await choose(dialog, /^Alan/);
    await userEvent.type(within(dialog).getByLabelText('Your password, to confirm'), 'secret');
    await userEvent.type(within(dialog).getByLabelText(CODE_LABEL), '123456');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Send the question' }));

    await waitFor(() => expect(ask).toHaveBeenCalledWith('c1', { member: 'a', password: 'secret', code: '123456' }));
    await waitFor(() => expect(onChanged).toHaveBeenCalledTimes(1));
  });

  it('asks for the code only when the second factor of the owner is confirmed, as the settings page passes it', async () => {
    const waiting = { two_factor_enabled: true, two_factor_confirmed_at: null };
    const confirmed = { two_factor_enabled: true, two_factor_confirmed_at: new Date('2026-11-01T10:00:00Z') };
    const off = { two_factor_enabled: false, two_factor_confirmed_at: null };
    expect([secondFactorIsOn(waiting), secondFactorIsOn(confirmed), secondFactorIsOn(off), secondFactorIsOn(null)]).toEqual([
      false,
      true,
      false,
      false,
    ]);

    // A secret that waits for its confirmation: no code field
    renderForm({ twoFactor: secondFactorIsOn(waiting) });
    const dialog = await openDialog();
    await newOwnerField(dialog);
    expect(within(dialog).queryByLabelText(CODE_LABEL)).not.toBeInTheDocument();
  });

  it('shows the code error of the server under the code field, and keeps the dialog open', async () => {
    vi.spyOn(knowiiApiClient.communities, 'askNewOwner').mockResolvedValue({
      ok: false,
      status: 400,
      message: 'Invalid',
      errors: { code: ['Enter the code of your authenticator app or a recovery code.'] },
    });
    renderForm();
    const dialog = await openDialog();

    await choose(dialog, /^Alan/);
    await userEvent.type(within(dialog).getByLabelText('Your password, to confirm'), 'secret');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Send the question' }));

    expect(await within(dialog).findByText('Enter the code of your authenticator app or a recovery code.')).toBeInTheDocument();
    const code = within(dialog).getByLabelText(CODE_LABEL);
    await waitFor(() => expect(code).toHaveFocus());
    expect(code).toHaveAttribute('aria-invalid', 'true');
    expect(code).toHaveAccessibleDescription('Enter the code of your authenticator app or a recovery code.');
    expect(onChanged).not.toHaveBeenCalled();

    // The page did not know the second factor, the server does
    await userEvent.type(code, '123456');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Send the question' }));
    await waitFor(() =>
      expect(knowiiApiClient.communities.askNewOwner).toHaveBeenLastCalledWith('c1', {
        member: 'a',
        password: 'secret',
        code: '123456',
      }),
    );
  });

  it('asks for a new owner before it calls the API (#1339)', async () => {
    const ask = vi.spyOn(knowiiApiClient.communities, 'askNewOwner');
    renderForm();
    const dialog = await openDialog();

    await userEvent.type(await within(dialog).findByLabelText('Your password, to confirm'), 'secret');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Send the question' }));

    expect(await within(dialog).findByText('Choose the new owner.')).toBeInTheDocument();
    expect(await newOwnerField(dialog)).toHaveAccessibleDescription('Choose the new owner.');
    expect(ask).not.toHaveBeenCalled();
  });

  it('shows the password error of the server and keeps the dialog open (#1339)', async () => {
    vi.spyOn(knowiiApiClient.communities, 'askNewOwner').mockResolvedValue({
      ok: false,
      status: 400,
      message: 'Invalid',
      errors: { password: ['The password is not correct. Try again.'] },
    });
    renderForm();
    const dialog = await openDialog();

    await choose(dialog, /^Alan/);
    const password = within(dialog).getByLabelText('Your password, to confirm');
    await userEvent.type(password, 'wrong');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Send the question' }));

    expect(await within(dialog).findByText('The password is not correct. Try again.')).toBeInTheDocument();
    await waitFor(() => expect(password).toHaveFocus());
    expect(password).toHaveAttribute('aria-invalid', 'true');
    expect(password).toHaveAccessibleDescription('The password is not correct. Try again.');
    expect(onChanged).not.toHaveBeenCalled();
    // Nothing about the team
    expect(within(dialog).getByText('You become an admin.')).toBeInTheDocument();
    // Another person changes nothing about the password
    await choose(dialog, /^Grace/);
    expect(within(dialog).getByText('The password is not correct. Try again.')).toBeInTheDocument();
  });

  it.each([
    { field: 'Your password, to confirm', typed: 'secret' },
    { field: CODE_LABEL, typed: '123456' },
  ])('sends the form once, keeps the focus in "$field", and changes and closes nothing while it is sent', async ({ field, typed }) => {
    const refused = { ok: false as const, status: 500, message: 'We could not do it', errors: {} };
    let answer: (value: typeof refused) => void = () => undefined;
    const ask = vi
      .spyOn(knowiiApiClient.communities, 'askNewOwner')
      .mockImplementation(() => new Promise<typeof refused>((resolve) => (answer = resolve)));
    renderForm({ twoFactor: true });
    const dialog = await openDialog();
    await choose(dialog, /^Alan/);
    const input = within(dialog).getByLabelText(field);
    await userEvent.type(input, typed);
    // Enter in the field: jsdom does not know the submit button of the footer, which is outside the form
    fireEvent.submit(input.closest('form') as HTMLFormElement);

    await waitFor(() => expect(ask).toHaveBeenCalledOnce());
    expect(input).toHaveFocus();
    // A browser takes the focus from a disabled field, jsdom does not
    expect(input).toBeEnabled();
    expect(within(dialog).getByRole('button', { name: /Send the question$/ })).toHaveAttribute('aria-busy', 'true');
    // Enter again, and a click outside
    fireEvent.submit(input.closest('form') as HTMLFormElement);
    await userEvent.click(document.querySelector('[class*="bg-black/70"]') as HTMLElement);
    expect(input).toBeInTheDocument();
    expect(input).toHaveFocus();
    await userEvent.keyboard('more');
    expect(input).toHaveValue(typed);

    answer(refused);
    await waitFor(() => expect(within(dialog).getByRole('button', { name: 'Send the question' })).not.toHaveAttribute('aria-busy', 'true'));
    expect(ask).toHaveBeenCalledOnce();
    expect(input).toHaveFocus();
  });

  it('explains what to do when the owner is alone in the community (#1339, #1910)', async () => {
    vi.spyOn(knowiiApiClient.communities.members, 'list').mockResolvedValue({
      ok: true,
      message: '',
      data: page([member('o', 'Olivia', 'owner')]),
    });
    renderForm();
    const dialog = await openDialog();

    expect(await within(dialog).findByText(/You are the only person in this community/)).toBeInTheDocument();
    expect(within(dialog).queryByRole('button', { name: 'Send the question' })).not.toBeInTheDocument();
    expect(within(dialog).queryByLabelText('Your password, to confirm')).not.toBeInTheDocument();
  });
});

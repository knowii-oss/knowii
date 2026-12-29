import { beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { Community, CommunityMember, CommunityRole, Paginated } from '@knowii/common';
import { AppDataProvider, knowiiApiClient, secondFactorIsOn } from '@knowii/common';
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

const page = (items: CommunityMember[]): Paginated<CommunityMember> => ({
  items,
  pagination: {
    limit: 100,
    offset: 0,
    previousOffset: null,
    nextOffset: null,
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

const onTransferred = vi.fn();

function renderForm(twoFactor = false) {
  render(
    <AppDataProvider>
      <TransferOwnershipForm communityCuid="c1" communityName="Tests" onTransferred={onTransferred} twoFactor={twoFactor} />
    </AppDataProvider>,
  );
}

const CODE_LABEL = 'The code of your authenticator app or a recovery code';

async function openDialog() {
  await userEvent.click(screen.getByRole('button', { name: 'Transfer the ownership' }));
  return screen.findByRole('dialog', { name: 'Transfer the ownership of Tests?' });
}

describe('TransferOwnershipForm', () => {
  beforeEach(() => {
    vi.restoreAllMocks();
    onTransferred.mockClear();
    vi.spyOn(knowiiApiClient.communities.members, 'list').mockResolvedValue({ ok: true, message: '', data: page(everyone) });
  });

  it('starts again when it opens again after a list that did not load (#1595)', async () => {
    const list = vi
      .spyOn(knowiiApiClient.communities.members, 'list')
      .mockResolvedValue({ ok: false, status: 500, message: 'x', errors: {} });
    renderForm();
    const dialog = await openDialog();
    expect(await within(dialog).findByText('The admins of the community did not load.')).toBeInTheDocument();
    await userEvent.click(within(dialog).getByRole('button', { name: 'Cancel' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());

    list.mockReturnValue(new Promise(() => undefined));
    const again = await openDialog();
    expect(within(again).queryByText('The admins of the community did not load.')).not.toBeInTheDocument();
    expect(within(again).queryByRole('button', { name: 'Try again' })).not.toBeInTheDocument();
  });

  it('offers only the admins and sends the chosen admin with the password (#1339)', async () => {
    const transfer = vi
      .spyOn(knowiiApiClient.communities, 'transferOwnership')
      .mockResolvedValue({ ok: true, message: '', data: { cuid: 'c1' } as Community });
    renderForm();
    const dialog = await openDialog();

    const select = await within(dialog).findByRole('button', { name: /New owner/ });
    await waitFor(() => expect(select).toHaveFocus());
    await userEvent.click(select);
    const options = await screen.findAllByRole('option');
    expect(options.map((option) => option.textContent)).toEqual(['Alan (@alan)', 'Grace (@grace)']);
    await userEvent.click(screen.getByRole('option', { name: 'Grace (@grace)' }));
    await userEvent.type(within(dialog).getByLabelText('Your password, to confirm'), 'secret');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Transfer' }));

    await waitFor(() => expect(transfer).toHaveBeenCalledWith('c1', 'g', 'secret'));
    await waitFor(() => expect(onTransferred).toHaveBeenCalledTimes(1));
    expect(within(dialog).queryByLabelText(CODE_LABEL)).not.toBeInTheDocument();
  });

  it('asks an owner with two-factor authentication for the code and sends it', async () => {
    const transfer = vi
      .spyOn(knowiiApiClient.communities, 'transferOwnership')
      .mockResolvedValue({ ok: true, message: '', data: { cuid: 'c1' } as Community });
    renderForm(true);
    const dialog = await openDialog();

    await userEvent.click(await within(dialog).findByRole('button', { name: /New owner/ }));
    await userEvent.click(await screen.findByRole('option', { name: 'Alan (@alan)' }));
    await userEvent.type(within(dialog).getByLabelText('Your password, to confirm'), 'secret');
    await userEvent.type(within(dialog).getByLabelText(CODE_LABEL), '123456');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Transfer' }));

    await waitFor(() => expect(transfer).toHaveBeenCalledWith('c1', 'a', 'secret', '123456'));
    await waitFor(() => expect(onTransferred).toHaveBeenCalledTimes(1));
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
    renderForm(secondFactorIsOn(waiting));
    const dialog = await openDialog();
    await within(dialog).findByRole('button', { name: /New owner/ });
    expect(within(dialog).queryByLabelText(CODE_LABEL)).not.toBeInTheDocument();
  });

  it('shows the code error of the server under the code field, and keeps the dialog open', async () => {
    vi.spyOn(knowiiApiClient.communities, 'transferOwnership').mockResolvedValue({
      ok: false,
      status: 400,
      message: 'Invalid',
      errors: { code: ['Enter the code of your authenticator app or a recovery code.'] },
    });
    renderForm();
    const dialog = await openDialog();

    await userEvent.click(await within(dialog).findByRole('button', { name: /New owner/ }));
    await userEvent.click(await screen.findByRole('option', { name: 'Alan (@alan)' }));
    await userEvent.type(within(dialog).getByLabelText('Your password, to confirm'), 'secret');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Transfer' }));

    expect(await within(dialog).findByText('Enter the code of your authenticator app or a recovery code.')).toBeInTheDocument();
    const code = within(dialog).getByLabelText(CODE_LABEL);
    await waitFor(() => expect(code).toHaveFocus());
    expect(code).toHaveAttribute('aria-invalid', 'true');
    expect(code).toHaveAccessibleDescription('Enter the code of your authenticator app or a recovery code.');
    expect(onTransferred).not.toHaveBeenCalled();
  });

  it('asks for a new owner before it calls the API (#1339)', async () => {
    const transfer = vi.spyOn(knowiiApiClient.communities, 'transferOwnership');
    renderForm();
    const dialog = await openDialog();

    await userEvent.type(await within(dialog).findByLabelText('Your password, to confirm'), 'secret');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Transfer' }));

    expect(await within(dialog).findByText('Choose the new owner.')).toBeInTheDocument();
    expect(within(dialog).getByRole('button', { name: /New owner/ })).toHaveAccessibleDescription('Choose the new owner.');
    expect(transfer).not.toHaveBeenCalled();
  });

  it('shows the password error of the server and keeps the dialog open (#1339)', async () => {
    vi.spyOn(knowiiApiClient.communities, 'transferOwnership').mockResolvedValue({
      ok: false,
      status: 400,
      message: 'Invalid',
      errors: { password: ['The password is not correct. Try again.'] },
    });
    renderForm();
    const dialog = await openDialog();

    await userEvent.click(await within(dialog).findByRole('button', { name: /New owner/ }));
    await userEvent.click(await screen.findByRole('option', { name: 'Alan (@alan)' }));
    const password = within(dialog).getByLabelText('Your password, to confirm');
    await userEvent.type(password, 'wrong');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Transfer' }));

    expect(await within(dialog).findByText('The password is not correct. Try again.')).toBeInTheDocument();
    await waitFor(() => expect(password).toHaveFocus());
    expect(password).toHaveAttribute('aria-invalid', 'true');
    expect(password).toHaveAccessibleDescription('The password is not correct. Try again.');
    expect(onTransferred).not.toHaveBeenCalled();
  });

  it.each([
    { field: 'Your password, to confirm', typed: 'secret' },
    { field: CODE_LABEL, typed: '123456' },
  ])('sends the form once, keeps the focus in "$field", and changes and closes nothing while it is sent', async ({ field, typed }) => {
    const refused = { ok: false as const, status: 500, message: 'We could not do it', errors: {} };
    let answer: (value: typeof refused) => void = () => undefined;
    const transfer = vi
      .spyOn(knowiiApiClient.communities, 'transferOwnership')
      .mockImplementation(() => new Promise<typeof refused>((resolve) => (answer = resolve)));
    renderForm(true);
    const dialog = await openDialog();
    await userEvent.click(await within(dialog).findByRole('button', { name: /New owner/ }));
    await userEvent.click(await screen.findByRole('option', { name: 'Alan (@alan)' }));
    const input = within(dialog).getByLabelText(field);
    await userEvent.type(input, typed);
    // Enter in the field: jsdom does not know the submit button of the footer, which is outside the form
    fireEvent.submit(input.closest('form') as HTMLFormElement);

    await waitFor(() => expect(transfer).toHaveBeenCalledOnce());
    expect(input).toHaveFocus();
    // A browser takes the focus from a disabled field, jsdom does not
    expect(input).toBeEnabled();
    expect(within(dialog).getByRole('button', { name: /Transfer$/ })).toHaveAttribute('aria-busy', 'true');
    // Enter again, and a click outside
    fireEvent.submit(input.closest('form') as HTMLFormElement);
    await userEvent.click(document.querySelector('[class*="bg-black/70"]') as HTMLElement);
    expect(input).toBeInTheDocument();
    expect(input).toHaveFocus();
    await userEvent.keyboard('more');
    expect(input).toHaveValue(typed);

    answer(refused);
    await waitFor(() => expect(within(dialog).getByRole('button', { name: 'Transfer' })).not.toHaveAttribute('aria-busy', 'true'));
    expect(transfer).toHaveBeenCalledOnce();
    expect(input).toHaveFocus();
  });

  it('explains what to do when the community has no admin (#1339)', async () => {
    vi.spyOn(knowiiApiClient.communities.members, 'list').mockResolvedValue({
      ok: true,
      message: '',
      data: page([member('o', 'Olivia', 'owner'), member('u', 'Ursula', 'member')]),
    });
    renderForm();
    const dialog = await openDialog();

    expect(await within(dialog).findByText(/This community has no admin/)).toBeInTheDocument();
    expect(within(dialog).queryByRole('button', { name: 'Transfer' })).not.toBeInTheDocument();
    expect(within(dialog).queryByLabelText('Your password, to confirm')).not.toBeInTheDocument();
  });
});

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { AccessGroup, AccessGroupMember, AccessReason } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { AccountTimeZoneProvider, Toaster } from '@/Components/ui';
import { accessReason } from '@/test-utils/access-reasons';
import { daysError, daysOf, lastDayError, lengthOfDays, NO_END } from './AccessEnd';
import { GroupMembersDialog } from './GroupMembersDialog';

vi.mock('@inertiajs/react', () => ({ usePage: () => ({ props: {}, url: '/' }) }));

const club: AccessGroup = { cuid: 'g1', name: 'Club', description: '', for_new_members: false, created_at: '' };
const { members } = knowiiApiClient.communities.accessGroups;
const END = '2027-01-28T22:59:59+00:00';

const ada = (reasons: AccessReason[], endsAt: string | null = null): AccessGroupMember => ({
  cuid: 'u1',
  name: 'Ada Lind',
  username: 'ada',
  avatar_url: null,
  reasons,
  ended_reasons: [],
  ends_at: endsAt,
  reads_every_space: false,
});

const answerWith = (...items: AccessGroupMember[]) => ({
  ok: true as const,
  message: '',
  data: {
    items,
    pagination: { limit: 20, offset: 0, previousOffset: null, nextOffset: null, currentPage: 1, pageCount: 1, totalCount: items.length },
  },
});

/** The words of an element without the marks that isolate a name from the text around it */
const plain = (element: HTMLElement) => element.textContent?.replace(/[\u2066-\u2069]/g, '');

async function openWith(member: AccessGroupMember) {
  const list = vi.spyOn(members, 'list').mockResolvedValue(answerWith(member));
  render(
    <AppDataProvider>
      <AccountTimeZoneProvider value="Europe/Brussels">
        <GroupMembersDialog communityCuid="c1" group={club} byEmail onClose={() => undefined} />
      </AccountTimeZoneProvider>
      <Toaster />
    </AppDataProvider>,
  );
  const dialog = within(await screen.findByRole('dialog', { name: 'Members of Club' }));
  await dialog.findByText('Ada Lind');
  return { dialog, list };
}

/** The date field takes its whole value at once */
async function chooseDay(field: HTMLElement, day: string) {
  await userEvent.clear(field);
  await userEvent.type(field, day);
}

beforeEach(() => {
  vi.restoreAllMocks();
  Element.prototype.scrollIntoView = vi.fn();
  // The clock only: the timers of the components run
  vi.useFakeTimers({ toFake: ['Date'], now: new Date('2027-01-10T23:30:00Z') });
});

afterEach(() => {
  vi.useRealTimers();
});

describe('the length of an access (#1452)', () => {
  it('takes today in the zone of the reader up to ten years later, and no other day', () => {
    const problem = (value: string) => lastDayError({ hasEnd: true, value }, 'Europe/Brussels');
    // It is the 11th in Brussels already
    expect(problem('2027-01-10')).toBe('Choose today or a later day');
    expect(problem('2027-01-11')).toBeNull();
    expect(problem('2037-01-11')).toBeNull();
    expect(problem('2037-01-12')).toBe('Choose a day in the next 10 years');
    expect(problem('')).toBe('Choose the last day');
    expect(lastDayError(NO_END, 'Europe/Brussels')).toBeNull();
  });

  it.each(['', '0', '366', '1.5', '-3', 'ten'])('refuses "%s" as a number of days', (value) => {
    expect(daysError({ hasEnd: true, value })).toBe('Enter a number of days from 1 to 365');
  });

  it('gives the number of days, or null without an end', () => {
    expect(daysError({ hasEnd: true, value: '365' })).toBeNull();
    expect(daysOf({ hasEnd: true, value: '365' })).toBe(365);
    expect(daysError({ hasEnd: false, value: 'ten' })).toBeNull();
    expect(daysOf({ hasEnd: false, value: '30' })).toBeNull();
    expect(lengthOfDays(null)).toEqual(NO_END);
    expect(lengthOfDays(14)).toEqual({ hasEnd: true, value: '14' });
  });
});

describe('"Members of Club" with the dates (#1452)', () => {
  it('adds a person until the end of a day in the zone of the account', async () => {
    const add = vi.spyOn(members, 'add').mockResolvedValue({ ok: true, message: '', data: undefined });
    const { dialog } = await openWith(ada([accessReason('manual')]));

    await userEvent.type(dialog.getByLabelText('Username or email'), 'ben');
    await userEvent.click(dialog.getByRole('radio', { name: 'Until a date' }));
    const day = dialog.getByLabelText('Last day');
    expect(day).toHaveValue('2027-02-10');
    expect(day).toHaveAccessibleDescription('The access ends at the end of this day, Brussels time.');

    await chooseDay(day, '2027-01-10');
    await userEvent.click(dialog.getByRole('button', { name: 'Add' }));
    expect(await dialog.findByText('Choose today or a later day')).toBeInTheDocument();
    await waitFor(() => expect(day).toHaveFocus());
    expect(add).not.toHaveBeenCalled();

    // The last day before the change of the clocks, and the day of it
    await chooseDay(day, '2027-03-28');
    await userEvent.click(dialog.getByRole('button', { name: 'Add' }));
    await waitFor(() => expect(add).toHaveBeenCalledWith('c1', 'g1', { username: 'ben', ends_at: '2027-03-28T21:59:59.000Z' }));
    await waitFor(() => expect(dialog.getByRole('radio', { name: 'Without an end' })).toBeChecked());
  });

  it('takes the end of a person away who is added again without an end', async () => {
    const add = vi.spyOn(members, 'add').mockResolvedValue({ ok: true, message: '', data: undefined });
    const { dialog } = await openWith(ada([accessReason('manual', { ends_at: END })], END));

    await userEvent.type(dialog.getByLabelText('Username or email'), 'ada');
    await userEvent.click(dialog.getByRole('button', { name: 'Add' }));
    await waitFor(() => expect(add).toHaveBeenCalledWith('c1', 'g1', { username: 'ada', ends_at: null }));
  });

  it('shows the end once for one reason, and asks the server for the ends of the next 30 days', async () => {
    const { dialog, list } = await openWith(ada([accessReason('manual', { ends_at: END })], END));
    expect(dialog.getByText('Ends 28 January')).toBeInTheDocument();
    expect(dialog.queryByText(/until 28 January/)).toBeNull();
    expect(list).toHaveBeenLastCalledWith('c1', 'g1', 20, 0, null);

    list.mockResolvedValue(answerWith());
    await userEvent.click(dialog.getByRole('checkbox', { name: 'Ends in the next 30 days' }));
    expect(await dialog.findByText('No access to this group ends in the next 30 days.')).toBeInTheDocument();
    const before = list.mock.lastCall?.[4] ?? '';
    expect(Date.parse(before) - Date.parse('2027-02-09T23:30:00Z')).toBeLessThan(60_000);
    expect(dialog.getByRole('status')).toHaveTextContent('0 people');
  });

  it('moves an end, says before the save what the person has, and gives the focus back to the row', async () => {
    const { dialog, list } = await openWith(ada([accessReason('manual', { ends_at: END })], END));
    const update = vi
      .spyOn(knowiiApiClient.communities.accessGrants, 'update')
      .mockResolvedValue({ ok: true, message: '', data: ada([accessReason('manual')]) });

    await userEvent.click(dialog.getByRole('button', { name: 'Change the end for Ada Lind' }));
    const change = await screen.findByRole('dialog', { name: 'Change the end for Ada Lind' });
    const inside = within(change);
    expect(inside.getByLabelText('Last day')).toHaveValue('2027-01-28');
    expect(inside.queryByRole('group', { name: 'Which reason' })).toBeNull();
    await chooseDay(inside.getByLabelText('Last day'), '2027-02-28');
    expect(plain(inside.getByRole('status'))).toBe('Ada Lind has Club until 28 February.');
    expect((await axe.run(change, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
    await userEvent.click(inside.getByRole('button', { name: 'Save' }));

    await waitFor(() => expect(update).toHaveBeenCalledWith('c1', 'reason-manual', { ends_at: '2027-02-28T22:59:59.000Z' }));
    await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Change the end for Ada Lind' })).toBeNull());
    expect(list).toHaveBeenCalledTimes(2);
    await waitFor(() => expect(dialog.getByText('Ada Lind').closest('li')).toHaveFocus());
  });

  it('takes an end away, and shows a refusal of the server in the dialog', async () => {
    const { dialog } = await openWith(ada([accessReason('manual', { ends_at: END })], END));
    const update = vi
      .spyOn(knowiiApiClient.communities.accessGrants, 'update')
      .mockResolvedValue({ ok: false, status: 404, message: 'Not found', errors: {} });

    await userEvent.click(dialog.getByRole('button', { name: 'Change the end for Ada Lind' }));
    const inside = within(await screen.findByRole('dialog', { name: 'Change the end for Ada Lind' }));
    await userEvent.click(inside.getByRole('radio', { name: 'Without an end' }));
    await userEvent.click(inside.getByRole('button', { name: 'Save' }));

    expect(await inside.findByRole('alert')).toHaveTextContent('This reason ended. Close this window and look at the list again.');
    expect(update).toHaveBeenCalledWith('c1', 'reason-manual', { ends_at: null });
  });

  it('says that another reason keeps the person, and lets the reader choose the reason', async () => {
    const invitation = accessReason('invitation', { ends_at: END });
    const { dialog } = await openWith(ada([accessReason('manual'), invitation, accessReason('rule')]));

    await userEvent.click(dialog.getByRole('button', { name: 'Change the end for Ada Lind' }));
    const inside = within(await screen.findByRole('dialog', { name: 'Change the end for Ada Lind' }));
    // The rule is not of a person: nobody changes it here. The one without an end keeps the person: it comes first
    const reasons = within(inside.getByRole('group', { name: 'Which reason' })).getAllByRole('radio');
    expect(reasons).toHaveLength(2);
    expect(reasons[0]).toBeChecked();
    await userEvent.click(reasons[1] as HTMLElement);
    expect(inside.getByLabelText('Last day')).toHaveValue('2027-01-28');
    expect(plain(inside.getByRole('status'))).toBe('Ada Lind has Club without an end, because another reason has none.');
  });

  it('starts with the reason that ends last, wherever it is in the list, and says its end', async () => {
    const { dialog } = await openWith(
      ada([
        accessReason('invitation', { ends_at: END }),
        accessReason('manual', { ends_at: '2027-02-28T22:59:59+00:00' }),
        accessReason('invite_link', { ends_at: '2027-02-15T22:59:59+00:00' }),
      ]),
    );

    await userEvent.click(dialog.getByRole('button', { name: 'Change the end for Ada Lind' }));
    const inside = within(await screen.findByRole('dialog', { name: 'Change the end for Ada Lind' }));
    expect(inside.getByLabelText('Last day')).toHaveValue('2027-02-28');
    expect(plain(inside.getByRole('status'))).toBe('Ada Lind has Club until 28 February.');
  });

  it('offers "Set an end" for a reason without one', async () => {
    const { dialog } = await openWith(ada([accessReason('manual')]));
    expect(dialog.getByRole('button', { name: 'Set an end for Ada Lind' })).toBeInTheDocument();
  });

  it('has no button for a person whom only a rule keeps', async () => {
    const { dialog } = await openWith(ada([accessReason('rule')]));
    expect(dialog.queryByRole('button', { name: /(Set an|Change the) end/ })).toBeNull();
  });
});

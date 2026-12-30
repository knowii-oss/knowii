import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { AccessGroup, AccessGroupMember, AccessReason } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { AccountTimeZoneProvider, Toaster } from '@/Components/ui';
import { accessReason } from '@/test-utils/access-reasons';
import { badgeWith } from '@/test-utils/badges';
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
    expect(badgeWith('Ends 28 January')).toHaveClass('border-border-strong');
    expect(dialog.queryByText(/until 28 January/)).toBeNull();
    expect(list).toHaveBeenLastCalledWith('c1', 'g1', 20, 0, null);

    list.mockResolvedValue(answerWith());
    await userEvent.click(dialog.getByRole('checkbox', { name: 'Ends in the next 30 days' }));
    expect(await dialog.findByText('No access to this group ends in the next 30 days')).toBeInTheDocument();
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
    await waitFor(() => expect(dialog.getByText('Ada Lind').closest('li')).toHaveFocus());
    // The row has the answer of the server, and the list does not load again
    expect(dialog.queryByText(/until 28 January/)).toBeNull();
    expect(list).toHaveBeenCalledTimes(1);
  });

  it('puts the focus on the first field when Enter in "Last day" adds the person', async () => {
    const { dialog } = await openWith(ada([accessReason('manual')]));
    const add = vi
      .spyOn(members, 'add')
      .mockResolvedValue({ ok: true, message: '', data: { ...ada([accessReason('manual')]), cuid: 'u2' } });
    const who = dialog.getByLabelText('Username or email');

    await userEvent.type(who, 'bo');
    await userEvent.click(dialog.getByRole('radio', { name: 'Until a date' }));
    await chooseDay(dialog.getByLabelText('Last day'), '2027-02-28');
    await userEvent.type(dialog.getByLabelText('Last day'), '{Enter}');

    await waitFor(() => expect(add).toHaveBeenCalledOnce());
    await waitFor(() => expect(who).toHaveFocus());
  });

  describe('in a long list', () => {
    const person = (n: number, day = 10 + n): AccessGroupMember => {
      const end = `2027-01-${String(day)}T22:59:59+00:00`;
      return { ...ada([accessReason('manual', { ends_at: end })], end), cuid: `u${n}`, name: `Person ${n}` };
    };
    const pageOf = (items: AccessGroupMember[], offset: number, nextOffset: number | null) => {
      const answer = answerWith(...items);
      return { ...answer, data: { items, pagination: { ...answer.data.pagination, offset, nextOffset, totalCount: 5 } } };
    };
    const open = async (...pages: ReturnType<typeof pageOf>[]) => {
      const list = vi.spyOn(members, 'list');
      pages.forEach((page) => list.mockResolvedValueOnce(page));
      render(
        <AppDataProvider>
          <AccountTimeZoneProvider value="Europe/Brussels">
            <GroupMembersDialog communityCuid="c1" group={club} byEmail onClose={() => undefined} />
          </AccountTimeZoneProvider>
        </AppDataProvider>,
      );
      const dialog = within(await screen.findByRole('dialog', { name: 'Members of Club' }));
      await dialog.findByText('Person 1');
      return { dialog, list };
    };
    const change = async (dialog: Awaited<ReturnType<typeof open>>['dialog'], n: number, answer: AccessGroupMember) => {
      vi.spyOn(knowiiApiClient.communities.accessGrants, 'update').mockResolvedValue({ ok: true, message: '', data: answer });
      await userEvent.click(dialog.getByRole('button', { name: `Change the end for Person ${n}` }));
      const inside = within(await screen.findByRole('dialog', { name: `Change the end for Person ${n}` }));
      await userEvent.click(inside.getByRole('button', { name: 'Save' }));
      await waitFor(() => expect(screen.queryByRole('dialog', { name: `Change the end for Person ${n}` })).toBeNull());
    };
    const names = (dialog: Awaited<ReturnType<typeof open>>['dialog']) =>
      dialog.getAllByText(/^Person \d$/).map((name) => name.textContent);

    it('changes the row in its place, also on a later page', async () => {
      const { dialog, list } = await open(pageOf([person(1), person(2)], 0, 2), pageOf([person(3), person(4)], 2, 4));
      await userEvent.click(dialog.getByRole('button', { name: 'Show more' }));
      await dialog.findByText('Person 4');

      await change(dialog, 3, person(3, 30));

      expect(names(dialog)).toEqual(['Person 1', 'Person 2', 'Person 3', 'Person 4']);
      await waitFor(() => expect(dialog.getByText('Person 3').closest('li')).toHaveFocus());
      expect(dialog.getByText('Person 3').closest('li')).toHaveTextContent('30 January');
      expect(list).toHaveBeenCalledTimes(2);
      expect(dialog.getByRole('button', { name: 'Show more' })).toBeInTheDocument();
    });

    it.each([
      ['without an end', null],
      ['with a later end', '2027-03-20T22:59:59+00:00'],
      ['with the end that is the limit', '2027-02-09T23:30:00+00:00'],
    ])('takes a person out of "Ends in the next 30 days" %s, and skips nobody after it', async (_what, end) => {
      const { dialog, list } = await open(
        pageOf([person(1)], 0, null),
        pageOf([person(1), person(2)], 0, 2),
        // The next page of the server has one that shows already
        pageOf([person(2), person(3)], 1, null),
      );
      await userEvent.click(dialog.getByRole('checkbox', { name: 'Ends in the next 30 days' }));
      await dialog.findByText('Person 2');

      await change(dialog, 1, { ...person(1), reasons: [accessReason('manual', { ends_at: end })], ends_at: end });
      expect(names(dialog)).toEqual(['Person 2']);
      expect(dialog.getByRole('status')).toHaveTextContent('4 people');
      await waitFor(() => expect(dialog.getByText('Person 2').closest('li')).toHaveFocus());
      expect(list).toHaveBeenCalledTimes(2);

      await userEvent.click(dialog.getByRole('button', { name: 'Show more' }));
      await dialog.findByText('Person 3');
      expect(list).toHaveBeenLastCalledWith('c1', 'g1', 20, 1, expect.any(String));
      expect(names(dialog)).toEqual(['Person 2', 'Person 3']);
      await waitFor(() => expect(dialog.getByText('Person 3').closest('li')).toHaveFocus());
    });

    it('keeps the row of a new end in the next 30 days, and skips nobody after it', async () => {
      const { dialog, list } = await open(
        pageOf([person(1)], 0, null),
        pageOf([person(1), person(2)], 0, 2),
        // On the server, the person stands at the end now
        pageOf([person(3), person(1, 30)], 1, null),
      );
      await userEvent.click(dialog.getByRole('checkbox', { name: 'Ends in the next 30 days' }));
      await dialog.findByText('Person 2');

      await change(dialog, 1, person(1, 30));
      expect(names(dialog)).toEqual(['Person 1', 'Person 2']);
      expect(dialog.getByRole('status')).toHaveTextContent('5 people');
      await userEvent.click(dialog.getByRole('button', { name: 'Show more' }));
      await dialog.findByText('Person 3');
      expect(list).toHaveBeenLastCalledWith('c1', 'g1', 20, 1, expect.any(String));
      expect(names(dialog)).toEqual(['Person 1', 'Person 2', 'Person 3']);
    });

    it.each([
      ['people who show already', [person(1), person(2)]],
      ['nobody', []],
    ])('puts the focus on the last row when the last page has only %s', async (_what, items) => {
      const { dialog } = await open(pageOf([person(1), person(2)], 0, 2), pageOf(items, 2, null));
      await userEvent.click(dialog.getByRole('button', { name: 'Show more' }));

      await waitFor(() => expect(dialog.queryByRole('button', { name: 'Show more' })).toBeNull());
      expect(names(dialog)).toEqual(['Person 1', 'Person 2']);
      await waitFor(() => expect(dialog.getByText('Person 2').closest('li')).toHaveFocus());
    });

    it('puts the focus on the first field when "Show more" brings nobody to an empty list', async () => {
      const { dialog } = await open(pageOf([person(1)], 0, null), pageOf([person(1)], 0, 1), pageOf([], 0, null));
      await userEvent.click(dialog.getByRole('checkbox', { name: 'Ends in the next 30 days' }));
      await dialog.findByRole('button', { name: 'Show more' });
      await change(dialog, 1, { ...person(1), reasons: [accessReason('manual')], ends_at: null });
      await userEvent.click(dialog.getByRole('button', { name: 'Show more' }));

      expect(await dialog.findByText(/^No access to this group ends/)).toBeInTheDocument();
      await waitFor(() => expect(dialog.getByLabelText('Username or email')).toHaveFocus());
    });

    it('does not say that nobody is left while "Show more" has other people', async () => {
      const { dialog } = await open(pageOf([person(1)], 0, null), pageOf([person(1)], 0, 1));
      await userEvent.click(dialog.getByRole('checkbox', { name: 'Ends in the next 30 days' }));
      await dialog.findByRole('button', { name: 'Show more' });

      await change(dialog, 1, { ...person(1), reasons: [accessReason('manual')], ends_at: null });
      expect(dialog.queryByText('Person 1')).toBeNull();
      expect(dialog.queryByText(/^No access to this group ends/)).toBeNull();
      expect(dialog.getByRole('button', { name: 'Show more' })).toBeInTheDocument();
    });
  });

  it('stays open while it saves, so a late answer finds the list that it belongs to', async () => {
    const { dialog } = await openWith(ada([accessReason('manual', { ends_at: END })], END));
    let answer: () => void = () => undefined;
    vi.spyOn(knowiiApiClient.communities.accessGrants, 'update').mockImplementation(
      () =>
        new Promise((resolve) => {
          answer = () => resolve({ ok: true, message: '', data: ada([accessReason('manual')]) });
        }),
    );
    await userEvent.click(dialog.getByRole('button', { name: 'Change the end for Ada Lind' }));
    const change = await screen.findByRole('dialog', { name: 'Change the end for Ada Lind' });
    await userEvent.click(within(change).getByRole('button', { name: 'Save' }));

    expect(within(change).getByRole('button', { name: 'Cancel' })).toBeDisabled();
    await userEvent.keyboard('{Escape}');
    const isGone = waitFor(() => expect(change).not.toBeInTheDocument(), { timeout: 400 });
    await expect(isGone).rejects.toThrow();
    await act(async () => answer());
    await waitFor(() => expect(change).not.toBeInTheDocument());
    expect(dialog.queryByText(/Ends 28 January/)).toBeNull();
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

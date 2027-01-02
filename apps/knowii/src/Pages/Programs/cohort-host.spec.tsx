import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { router } from '@inertiajs/react';
import type { Author, Cohort, CohortCheck, CohortSeat } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { AccountTimeZoneProvider, Toaster } from '@/Components/ui';
import { cohortOf } from '@/test-utils/cohorts';
import { programOf, PROGRAM_COMMUNITY, programStepOf } from '@/test-utils/programs';
import CohortPage from './Cohort';
import CohortFormPage from './CohortForm';
import ProgramPage from './Show';

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  usePage: () => ({ props: { auth: { user: { cuid: 'me', name: 'Mo', username: 'mo' } } } }),
  router: { reload: vi.fn(), visit: vi.fn(), replaceProp: vi.fn(), clearHistory: vi.fn(), on: vi.fn(() => () => undefined) },
}));
vi.mock('@/Layouts/AppLayout', () => ({
  default: ({ children }: { children: React.ReactNode }) => (
    <AccountTimeZoneProvider value="Europe/Brussels">
      <main>{children}</main>
    </AccountTimeZoneProvider>
  ),
}));
vi.mock('@/Components/Spaces/CommunityShell', () => ({ CommunityShell: ({ children }: { children: React.ReactNode }) => <>{children}</> }));
Element.prototype.scrollIntoView = () => undefined;

const ME = { cuid: 'me', name: 'Mo', username: 'mo' };
const ANA = { cuid: 'ana', name: 'Ana', username: 'ana' };
const BEA = { cuid: 'bea', name: 'Bea', username: 'bea' };
const PROGRAM = programOf([programStepOf('a'), programStepOf('b')]);
const of = { community: PROGRAM_COMMUNITY, spaceGroups: [], program: PROGRAM };
const api = knowiiApiClient.communities.cohorts;
const worked = (data?: unknown) => ({ ok: true, message: '', data }) as never;
const refused = (status: number, more = {}) => ({ ok: false, status, message: 'The words of the server.', errors: {}, ...more }) as never;
const listOf = (items: unknown[]) => worked({ items, pagination: { nextOffset: null, totalCount: items.length } });
const basics = { cuid: 'basics', slug: 'basics', name: 'Note basics' };
const CLOSED: CohortCheck = {
  ...{
    steps_count: 2,
    closed: [{ space: basics, steps: [{ cuid: 'b', number: 2, title: 'B' }] }],
    drafts: [],
    unknown: [],
    opened_spaces: [],
  },
  ...{ can_open_spaces: true, openers: [{ ...ME, name: 'Lise' }, ANA], can_let_people_in: true },
};
const OPEN: CohortCheck = { ...CLOSED, closed: [], opened_spaces: [basics] };
const hosted = (changes: Partial<Cohort> = {}, mine: Partial<CohortSeat> = { state: 'host' }) =>
  cohortOf({ state: 'open', entry: 'named', people_count: 2, kept_count: 1, hosts: [ME], notice: null, ...changes }, mine);
const draft = { state: 'draft', phase: 'coming', week: null, people_count: 0, kept_count: 2 } as const;

const here = (page: React.ReactNode) => (
  <AppDataProvider>
    {page}
    <Toaster />
  </AppDataProvider>
);
const host = (cohort: Cohort, canManage = true) => here(<CohortPage {...of} cohort={cohort} canManage={canManage} />);
const form = (cohort: Cohort | null = null) => here(<CohortFormPage {...of} cohort={cohort} />);
const button = (name: string | RegExp) => screen.getByRole('button', { name });
const press = (name: string | RegExp) => userEvent.click(button(name));
const inDialog = async (name: string) => {
  const dialog = await screen.findByRole('dialog');
  await userEvent.click(within(dialog).getByRole('button', { name }));
};
const write = async (label: string, text: string) => {
  await userEvent.clear(screen.getByLabelText(label));
  await userEvent.type(screen.getByLabelText(label), text);
};
const choose = async ({ name }: Author) => userEvent.click(await screen.findByRole('checkbox', { name: new RegExp(`^${name}`) }));
const more = () => userEvent.click(screen.getByRole('radio', { name: 'More' }));

beforeAll(() => {
  const value = (name: string, params?: Record<string, string>) => `/${[name, ...Object.values(params ?? {})].join('/')}`;
  Object.defineProperty(globalThis, 'route', { value, writable: true });
});
beforeEach(() => {
  vi.clearAllMocks();
  vi.useFakeTimers({ toFake: ['Date'], now: new Date('2027-01-02T10:00:00Z') });
  vi.spyOn(api, 'check').mockResolvedValue(worked(CLOSED));
  vi.spyOn(api, 'people').mockImplementation(async (_c, _p, _h, state) => listOf(state === 'in' ? [{ person: ANA }, { person: BEA }] : []));
  vi.spyOn(api, 'places').mockResolvedValue(listOf([{ person: ANA, given_at: new Date('2027-01-02'), declined_at: null }]));
  vi.spyOn(knowiiApiClient.communities.members, 'list').mockResolvedValue(listOf([ME, ANA, BEA]));
});

describe('a new cohort (#2064)', () => {
  it('is on the page of the program for who may, and says before a press why a plan has none', () => {
    const { rerender } = render(here(<ProgramPage {...of} canMakeCohort />));
    expect(screen.getByRole('link', { name: 'New cohort' })).toHaveAttribute('href', '/programs.cohort.create/tests/notes-that-work');
    rerender(here(<ProgramPage {...of} canMakeCohort closed_gates={{ cohorts: { message: 'Cohorts are in a larger plan.' } } as never} />));
    expect(screen.getByText('Cohorts are in a larger plan.')).toBeVisible();
    expect(screen.queryByRole('link', { name: 'New cohort' })).toBeNull();
    rerender(here(<ProgramPage {...of} />));
    expect(screen.queryByText('Cohorts')).toBeNull();
  });

  it('is made with its name, its weeks, the space that it opens and its people, and every default is there', async () => {
    const create = vi.spyOn(api, 'create').mockResolvedValue(worked(hosted({ ...draft, slug: 'spring' })));
    const openSpaces = vi.spyOn(api, 'openSpaces').mockResolvedValue(worked(OPEN));
    const keepPlaces = vi.spyOn(api, 'keepPlaces').mockResolvedValue(worked(hosted(draft)));
    render(form());
    expect(screen.getByText('The last day is Sunday 14 February.')).toHaveAttribute('role', 'status');
    await write('Name', 'Spring');
    await write('Weeks', '2');
    expect(screen.getByText('The last day is Sunday 17 January.')).toBeVisible();
    await userEvent.click(await screen.findByRole('checkbox', { name: 'Open Note basics for this cohort' }));
    // The host takes no place, so they are not in the list
    await choose(ANA);
    await choose(BEA);
    expect(screen.queryByRole('checkbox', { name: /^Mo/ })).toBeNull();
    // A person who becomes a host after their name was chosen takes no place either
    await press('Change the hosts');
    await userEvent.click(await within(screen.getByRole('group', { name: 'Hosts' })).findByRole('checkbox', { name: /^Bea/ }));
    await press('Make the cohort');
    expect(create).toHaveBeenCalledExactlyOnceWith('c1', 'p1', {
      ...{ title: 'Spring', starts_on: '2027-01-04', ends_on: '2027-01-17', time_zone: 'Europe/Brussels', places: null, entry: 'named' },
      hosts: ['me', 'bea'],
    });
    expect(openSpaces).toHaveBeenCalledExactlyOnceWith('c1', 'p1', 'h1', ['basics']);
    expect(keepPlaces).toHaveBeenCalledExactlyOnceWith('c1', 'p1', 'h1', ['ana']);
    expect(router.visit).toHaveBeenCalledWith('/programs.cohort/tests/notes-that-work/spring', expect.objectContaining({ replace: true }));
  });

  it('keeps every word when it is refused, and gives the focus to the field', async () => {
    const create = vi.spyOn(api, 'create').mockResolvedValue(refused(422, { errors: { entry_until: ['Not this day.'] } }));
    const keepPlaces = vi.spyOn(api, 'keepPlaces');
    render(form());
    await write('Name', ' ');
    await press('Make the cohort');
    expect(create).not.toHaveBeenCalled();
    await waitFor(() => expect(screen.getByLabelText('Name')).toHaveFocus());
    await write('Name', 'Spring');
    await userEvent.click(screen.getByRole('radio', { name: /^Everybody/ }));
    await choose(ANA);
    await press('Make the cohort');
    expect(await screen.findByText('Not this day.')).toBeVisible();
    await waitFor(() => expect(screen.getByLabelText('Last day to enter')).toHaveFocus());
    expect(screen.getByLabelText('Name')).toHaveValue('Spring');
    expect(button('Remove Ana')).toBeVisible();
    expect(keepPlaces).not.toHaveBeenCalled();
    expect(router.visit).not.toHaveBeenCalled();
  });

  it('that is made without its people says it on its page, which has the names again', async () => {
    vi.spyOn(api, 'create').mockResolvedValue(worked(hosted({ ...draft, cuid: 'h7' })));
    const keepPlaces = vi.spyOn(api, 'keepPlaces').mockResolvedValue(refused(409));
    const { unmount } = render(form());
    await choose(ANA);
    await press('Make the cohort');
    expect(router.visit).toHaveBeenCalledOnce();
    unmount();
    render(host(hosted({ ...draft, cuid: 'h7' })));
    expect(screen.getByText('The cohort is made, but not everything worked')).toBeVisible();
    expect(screen.getByText('The words of the server.')).toBeVisible();
    await press('Choose the people again');
    // Refused again: the window stays, with the name
    await inDialog('Keep a place');
    expect(await within(screen.getByRole('dialog')).findByText('The words of the server.')).toBeVisible();
    keepPlaces.mockResolvedValue(worked(hosted({ ...draft, cuid: 'h7', kept_count: 3 })));
    await inDialog('Keep a place');
    expect(keepPlaces).toHaveBeenLastCalledWith('c1', 'p1', 'h7', ['ana']);
    await waitFor(() => expect(screen.queryByText('The cohort is made, but not everything worked')).toBeNull());
  });
});

it('keeps what a person changed in the settings while another person saves, and says what the other one changed', async () => {
  const before = hosted({ places: 2 });
  const now = hosted({ places: 9, updated_at: new Date('2027-01-02T09:00:00Z') });
  const update = vi
    .spyOn(api, 'update')
    .mockResolvedValueOnce(refused(409, { current: now }))
    .mockResolvedValue(worked(now));
  const { rerender } = render(form(before));
  await write('Name', 'Spring');
  await press('Save');
  expect(update).toHaveBeenLastCalledWith('c1', 'p1', 'h1', { title: 'Spring', version_at: before.updated_at });
  expect(router.replaceProp).toHaveBeenCalledExactlyOnceWith('cohort', now);
  rerender(form(now));
  expect(screen.getByLabelText('Name')).toHaveValue('Spring');
  expect(screen.getByLabelText('Places')).toHaveValue('9');
  expect(screen.getByText('Places: 9. Before: 2.').closest('[role=status]')).not.toBeNull();
  expect(button('Save')).toHaveFocus();
  await press('Save');
  expect(update).toHaveBeenLastCalledWith('c1', 'p1', 'h1', { title: 'Spring', version_at: now.updated_at });
});

describe('the page of a host (#2064)', () => {
  it('opens a draft only after the question, which says how many people get a message', async () => {
    const opened = hosted({ kept_count: 2, people_count: 0 });
    const open = vi.spyOn(api, 'open').mockResolvedValue(worked(opened));
    const { rerender } = render(host(hosted(draft)));
    expect(screen.getByText(/^Nobody knows of it yet\./)).toBeVisible();
    await press('Open the cohort');
    expect(await screen.findByText('The 2 people whom you named get a message and an email now.')).toBeVisible();
    expect(open).not.toHaveBeenCalled();
    await inDialog('Open it');
    expect(router.replaceProp).toHaveBeenCalledExactlyOnceWith('cohort', opened);
    rerender(host(opened));
    expect(screen.queryByText(/^Nobody knows of it yet\./)).toBeNull();
    await waitFor(() => expect(screen.getByRole('heading', { level: 1 })).toHaveFocus());
  });

  it('has who can open a closed space for its people, and stops nothing', async () => {
    const openSpaces = vi.spyOn(api, 'openSpaces').mockResolvedValue(worked(OPEN));
    const { unmount } = render(host(hosted(draft)));
    expect(await screen.findByText(/^Step 2 is in .*Note basics.*, which is closed for some people\.$/)).toBeVisible();
    expect(button('Open the cohort')).toBeEnabled();
    await press('Open Note basics for this cohort');
    expect(openSpaces).toHaveBeenCalledExactlyOnceWith('c1', 'p1', 'h1', ['basics']);
    await waitFor(() => expect(screen.getByText('The people of this cohort can open every step.')).toHaveFocus());
    unmount();
    vi.spyOn(api, 'check').mockResolvedValue(worked({ ...CLOSED, can_open_spaces: false }));
    render(host(hosted(draft)));
    expect(await screen.findByText(/^Ask .*Lise.* or .*Ana.* to open it\.$/)).toBeVisible();
    expect(screen.queryByRole('button', { name: /^Open Note/ })).toBeNull();
  });

  it('takes a person out after the question, and gives the focus to the next row', async () => {
    const takeOut = vi.spyOn(api, 'takeOut').mockResolvedValue(worked());
    render(host(hosted()));
    await userEvent.click(await screen.findByRole('button', { name: 'Take out: Ana' }));
    expect(screen.getByRole('dialog')).toHaveAccessibleDescription(
      /can no longer open the spaces.*They read that they are not in this cohort any more/,
    );
    expect(takeOut).not.toHaveBeenCalled();
    await inDialog('Take out');
    expect(takeOut).toHaveBeenCalledExactlyOnceWith('c1', 'p1', 'h1', 'ana');
    await waitFor(() => expect(button('Take out: Bea').closest('li')).toHaveFocus());
    expect(screen.queryByRole('button', { name: 'Take out: Ana' })).toBeNull();
    expect(router.reload).toHaveBeenCalledWith(expect.objectContaining({ only: ['cohort'] }));
    // They left a moment ago: the words of the server, and no question that stays
    takeOut.mockResolvedValue(refused(409));
    await press('Take out: Bea');
    await inDialog('Take out');
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(screen.getByText('The words of the server.')).toBeInTheDocument();
  });

  it('takes a place back with one press, and shows who left to a host only', async () => {
    const takeBack = vi.spyOn(api, 'takePlaceBack').mockResolvedValue(worked());
    const { unmount } = render(host(hosted({}, { state: 'none' })));
    await userEvent.click(await screen.findByRole('button', { name: 'Take it back: the place of Ana' }));
    expect(takeBack).toHaveBeenCalledExactlyOnceWith('c1', 'p1', 'h1', 'ana');
    await waitFor(() => expect(screen.queryByRole('heading', { name: 'Kept places' })).toBeNull());
    expect(api.people).not.toHaveBeenCalledWith('c1', 'p1', 'h1', 'ended', expect.anything(), expect.anything());
    unmount();
    const left = { person: BEA, ended_at: new Date('2027-01-01'), end_reason: 'left' };
    vi.mocked(api.people).mockImplementation(async (_c, _p, _h, state) => listOf(state === 'ended' ? [left] : []));
    render(host(hosted()));
    expect(await screen.findByText('Left on 1 January')).toBeVisible();
  });

  it('closes the entry with one press, and asks before it opens again', async () => {
    const closed = hosted({ state: 'closed' });
    const close = vi.spyOn(api, 'close').mockResolvedValue(worked(closed));
    const open = vi.spyOn(api, 'open').mockResolvedValue(worked(hosted()));
    const { rerender } = render(host(hosted()));
    await more();
    await press('Close the entry');
    expect(close).toHaveBeenCalledOnce();
    rerender(host(closed));
    expect(button('Open the entry again')).toHaveFocus();
    await press('Open the entry again');
    expect(open).not.toHaveBeenCalled();
    await inDialog('Open it');
    expect(open).toHaveBeenCalledOnce();
  });

  it('has the hosts and the delete for who writes the programs, and asks before the delete', async () => {
    const remove = vi.spyOn(api, 'remove').mockResolvedValue(worked());
    const setHosts = vi.spyOn(api, 'setHosts').mockResolvedValue(worked([ME, ANA]));
    const { unmount } = render(host(hosted(), false));
    await more();
    expect(screen.queryByRole('button', { name: /hosts|Delete/ })).toBeNull();
    unmount();
    render(host(hosted()));
    await more();
    await press('Change the hosts');
    await choose(ANA);
    await inDialog('Save');
    expect(setHosts).toHaveBeenCalledExactlyOnceWith('c1', 'p1', 'h1', ['me', 'ana']);
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    await press('Delete the cohort');
    expect(remove).not.toHaveBeenCalled();
    await inDialog('Delete the cohort');
    expect(router.visit).toHaveBeenCalledExactlyOnceWith(
      '/programs.show/tests/notes-that-work',
      expect.objectContaining({ replace: true }),
    );
  });

  it('says why nobody can be let in before a press, and has lists to read when it is over', async () => {
    const unknown = [{ cuid: 'b', number: 2 }];
    vi.spyOn(api, 'check').mockResolvedValue(worked({ ...OPEN, unknown, can_open_spaces: false, can_let_people_in: false }));
    const { unmount } = render(host(hosted(draft)));
    expect(await screen.findByText(/^This cohort opens a space that you cannot open/)).toBeVisible();
    expect(screen.getByText(/^Ask .*Lise.* or .*Ana.* to open it\.$/)).toBeVisible();
    expect(screen.queryByRole('button', { name: /^(Add people|Open the cohort)$/ })).toBeNull();
    unmount();
    vi.spyOn(api, 'check').mockResolvedValue(worked(OPEN));
    render(host(hosted({ phase: 'ended', week: null })));
    expect(await screen.findByText('Bea')).toBeVisible();
    expect(screen.queryByRole('button', { name: /^(Add people|Take)/ })).toBeNull();
  });

  it('shows the notice to a host of the community who can enter, when they ask for it', async () => {
    const notice = { version: 1, key: 'k1', title: 'Who sees what you do', lines: [] };
    render(host(hosted({ notice }, { state: 'kept', kept_by: 'Lise', can_enter: true })));
    expect(screen.queryByText('Who sees what you do')).toBeNull();
    await press('See what it is');
    expect(button('Yes, I take my place')).toBeVisible();
    await waitFor(() => expect(screen.getByRole('heading', { level: 1 })).toHaveFocus());
  });
});

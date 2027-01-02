import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import { router } from '@inertiajs/react';
import type { Cohort, CohortSeat, Program, UserCohort } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { changesOf } from '@/Components/Programs/cohort-changes';
import { KeptPlaceCards } from '@/Components/Programs/CohortCards';
import { PROGRAM_WORDS } from '@/Components/Programs/program-words';
import { UserProgramCard } from '@/Components/Programs/UserProgramCard';
import { AccountTimeZoneProvider, Toaster } from '@/Components/ui';
import { followedOf, programOf, PROGRAM_COMMUNITY, programStepOf, userProgramOf } from '@/test-utils/programs';
import { sentenceText } from '@/test-utils/sentence-text';
import CohortPage from './Cohort';
import ProgramPage from './Show';

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  router: {
    reload: vi.fn(),
    visit: vi.fn((_to: string, { onFinish }: { onFinish: () => void }) => onFinish()),
    replaceProp: vi.fn(),
    clearHistory: vi.fn(),
    on: vi.fn(),
  },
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

beforeAll(() => {
  const value = (name: string, params?: Record<string, string>) => `/${[name, ...Object.values(params ?? {})].join('/')}`;
  Object.defineProperty(globalThis, 'route', { value, writable: true });
});
beforeEach(() => vi.clearAllMocks());

const day = new Date('2026-12-20T10:00:00Z');
const nothing = { kept_by: null, entered_at: null, notice_at: null, notice_version: null, refusal: null } as const;
const lines = ['The hosts', 'They do not see', 'The people', 'It ends', 'When you leave', 'The days'].map((subject) => ({
  subject,
  text: 'and more.',
}));
// A cohort that runs, as a person gets it who can enter it
const cohortOf = (changes: Partial<Cohort> = {}, mine: Partial<CohortSeat> = { can_enter: true }): UserCohort => ({
  ...{ cuid: 'h1', slug: 'january', title: 'January 2027', created_at: day, updated_at: day, time_zone: 'Europe/Brussels' },
  ...{ starts_on: '2027-01-04', ends_on: '2027-02-14', entry_until: null, phase: 'running', places: 2, places_left: 1, weeks: 6 },
  week: { number: 3, of: 6, starts_on: '2027-01-18', ends_on: '2027-01-24' },
  hosts: [{ cuid: 'u9', name: 'Lise', username: 'lise' }],
  notice: { version: 1, key: 'k1', title: 'Who sees what you do', lines },
  program: userProgramOf(),
  community: { cuid: 'c1', name: 'Tests', slug: 'tests' },
  ...changes,
  mine: { state: 'none', can_enter: false, ...nothing, ...mine },
});
const isIn: Partial<CohortSeat> = { state: 'in', notice_at: day, entered_at: day };
const isKept: Partial<CohortSeat> = { state: 'kept', kept_by: 'Lise', can_enter: true };
const isFull: Partial<CohortSeat> = { refusal: { reason: 'cohort_full', message: 'The words of the server.' } };
const api = knowiiApiClient.communities.cohorts;
const PROGRAM = { ...programOf([programStepOf('a'), programStepOf('b')]), can_start: true };
const of = { community: PROGRAM_COMMUNITY, spaceGroups: [] };
const refused = (status: number, current?: Cohort) => ({ ok: false, status, message: 'Not now.', errors: {}, current }) as never;
const here = (page: React.ReactNode) => (
  <AppDataProvider>
    {page}
    <Toaster />
  </AppDataProvider>
);
const notice = (cohort: Cohort) => here(<CohortPage {...of} program={PROGRAM} cohort={cohort} />);
const page = (cohorts: Cohort[], program: Program = PROGRAM) => here(<ProgramPage {...of} program={program} cohorts={cohorts} />);
const button = (name: string) => screen.getByRole('button', { name });
const link = (name: string | RegExp) => screen.getByRole('link', { name });
const violations = async () => (await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations;

describe('the page with the notice (#2063)', () => {
  it('says who keeps the place, what the cohort is and who sees what, before the yes, and sends the text that was read', async () => {
    const enter = vi.spyOn(api, 'enter').mockResolvedValue({ ok: true, message: '', data: cohortOf({}, isIn) });
    render(notice(cohortOf({}, isKept)));
    expect(screen.getByRole('heading', { level: 1, name: 'January 2027' })).toBeVisible();
    expect(screen.getByText(sentenceText('Lise keeps a place for you'))).toBeVisible();
    expect(screen.getByText(/^Monday 4 January to Sunday 14 February\. Week 3 of 6 now/)).toBeVisible();
    const text = within(screen.getByRole('region', { name: 'Who sees what you do' })).getAllByRole('listitem');
    expect(text.map((line) => line.textContent)).toEqual(lines.map(({ subject }) => `${subject} and more.`));
    expect(link('Not now')).toHaveAttribute('href', '/communities.show/tests');
    // The days are in the time zone of the account
    expect(screen.queryByText(/These are days in/)).toBeNull();
    expect(await violations()).toEqual([]);
    await userEvent.click(button('Yes, I take my place'));
    expect(enter).toHaveBeenCalledExactlyOnceWith('c1', 'p1', 'h1', 'k1');
    expect(router.visit).toHaveBeenCalledWith('/programs.cohort/tests/notes-that-work/january', expect.objectContaining({ replace: true }));
  });

  it('shows what another person changed, what it was before, and asks again', async () => {
    const before = cohortOf();
    const now = cohortOf({ starts_on: '2027-01-11', ends_on: '2027-02-21', notice: { ...before.notice, key: 'k2' } as Cohort['notice'] });
    const enter = vi.spyOn(api, 'enter').mockResolvedValue(refused(409, now));
    const { rerender } = render(notice(before));
    const spoken = screen.getAllByRole('status').find((region) => region.parentElement?.contains(button('Yes, I take my place')));
    expect(spoken).toBeEmptyDOMElement();
    await userEvent.click(button('Yes, I take my place'));
    expect(router.replaceProp).toHaveBeenCalledExactlyOnceWith('cohort', now);
    rerender(notice(now));
    // The same region: a screen reader says it, one time
    expect(spoken).toHaveTextContent('It is now Monday 11 January to Sunday 21 February. Before: Monday 4 January to Sunday 14 February.');
    expect(screen.getByText('When')).toHaveTextContent('When Changed');
    expect(button('Yes, I take my place')).toHaveFocus();
    await userEvent.click(button('Yes, I take my place'));
    expect(enter).toHaveBeenLastCalledWith('c1', 'p1', 'h1', 'k2');
  });

  it('says that the last place is gone, and gives the focus to what the person can do', async () => {
    const full = cohortOf({ places_left: 0 }, isFull);
    const { rerender } = render(notice(cohortOf()));
    button('Yes, I take my place').focus();
    rerender(notice(full));
    expect(screen.getByText('The words of the server.').closest('[role=status]')).not.toBeNull();
    expect(screen.queryByRole('button', { name: /Yes/ })).toBeNull();
    await waitFor(() => expect(link('Open the program')).toHaveFocus());
    expect(screen.getByText(/You can also do the program alone/)).toBeVisible();
  });

  it('says how long it is before the first day, and shows its state and its people to who runs it', () => {
    vi.spyOn(api, 'people').mockResolvedValue(refused(500));
    const draft = { state: 'draft', phase: 'coming', week: null, notice: null, people_count: 0, kept_count: 1 } as const;
    render(notice(cohortOf(draft, { refusal: { reason: 'cohort_draft', message: 'The words of the server.' } })));
    expect(screen.getByText(/^Monday 4 January to Sunday 14 February, six weeks$/)).toBeVisible();
    expect(screen.getByText(/^It is a draft/)).toBeVisible();
    expect(screen.getByText(/^0 people are in it\. 1 more place is kept\. 2 at most$/)).toBeVisible();
    expect(screen.getByRole('heading', { level: 2, name: 'People' })).toBeVisible();
    expect(screen.queryByText('The words of the server.')).toBeNull();
  });

  it('takes a no for a kept place, looks again when the cohort is gone, and keeps the page after another failure', async () => {
    const decline = vi.spyOn(api, 'decline').mockResolvedValueOnce(refused(500));
    decline.mockResolvedValue({ ok: true, message: '', data: undefined });
    vi.spyOn(api, 'enter').mockResolvedValue(refused(404));
    render(notice(cohortOf({}, isKept)));
    await userEvent.click(button('Yes, I take my place'));
    expect(router.reload).toHaveBeenCalledWith(expect.objectContaining({ only: ['cohort'] }));
    await userEvent.click(button('No, thank you'));
    expect(screen.getByRole('alert')).toHaveTextContent('Not now.');
    vi.mocked(router.visit).mockImplementationOnce(() => undefined);
    await userEvent.click(button('No, thank you'));
    expect(decline).toHaveBeenCalledTimes(2);
    // The live event of the no comes before the home: no second way out, and no second message
    vi.mocked(router.reload).mock.calls[0]?.[0]?.onHttpException?.({ status: 404, data: '' } as never);
    expect(router.visit).toHaveBeenCalledExactlyOnceWith('/communities.show/tests', expect.anything());
    expect(screen.getByText(/You said no to/)).toBeInTheDocument();
    expect(screen.queryByText('This cohort is not here now.')).toBeNull();
  });
});

describe('the cohort on the page of its program (#2063)', () => {
  const started = followedOf(PROGRAM);
  it.each<[string, Partial<Cohort>, string, string | RegExp, boolean]>([
    ['runs', {}, 'Week 3 of 6', '18 to 24 January', false],
    ['starts later', { phase: 'coming', week: null }, 'It starts on Monday 4 January', /^You are in\. The host is .*Lise/, false],
    ['is over', { phase: 'ended', week: null }, 'The cohort is over. Your program goes on.', 'It ended on Sunday 14 February.', true],
  ])('says where a person is in a cohort that %s, and counts their steps only after it', async (_when, changes, title, text, counts) => {
    const { rerender } = render(page([cohortOf(changes, isIn)], started));
    const now = within(screen.getByText(title).closest('section') as HTMLElement);
    expect(now.getByText(text)).toBeVisible();
    expect(now.queryByText(PROGRAM_WORDS.stepsDone(0, 2)) !== null).toBe(counts);
    expect(screen.queryByText(/Only you see your progress/)).toBeNull();
    expect(screen.getByText(/The hosts of .* see it too|You and the hosts of .* see your progress/)).toBeVisible();
    expect(await violations()).toEqual([]);
    // The start of a person who is in one is not "alone", also beside another cohort
    rerender(page([cohortOf(changes, isIn), cohortOf({ cuid: 'h2' })]));
    expect(button('Start this program')).toBeVisible();
    expect(screen.queryByText(/Only you see your progress/)).toBeNull();
  });

  it('puts a cohort that the person can enter before a start alone, and says when one is full', () => {
    const full = cohortOf({ cuid: 'h2', title: 'February', places_left: 0 }, isFull);
    const { rerender } = render(page([cohortOf(), full]));
    expect(link('See what it is: January 2027')).toHaveAttribute('href', '/programs.cohort/tests/notes-that-work/january');
    expect(within(screen.getByRole('region', { name: 'January 2027' })).getByText(/1 of 2 places is free\./)).toBeVisible();
    expect(button('Start alone, at your own pace')).toBeVisible();
    expect(screen.getByRole('region', { name: 'February' })).toHaveTextContent('The words of the server.');
    expect(screen.queryByRole('link', { name: /February/ })).toBeNull();
    rerender(page([]));
    expect(button('Start this program')).toBeVisible();
    expect(document.body).not.toHaveTextContent(/cohort|January/i);
  });

  it('has the people by name, and the next ones after "Load more"', async () => {
    const answer = (cuid: string, nextOffset: number | null) =>
      ({ ok: true, data: { items: [{ person: { cuid, name: cuid } }], pagination: { nextOffset, totalCount: 2 } } }) as never;
    const people = vi.spyOn(api, 'people').mockResolvedValueOnce(refused(500));
    people.mockResolvedValueOnce(answer('Ana', 1)).mockResolvedValue(answer('Bob', null));
    const { rerender } = render(page([cohortOf({ people_count: 2 }, isIn)], started));
    await userEvent.click(screen.getByText('People, and who sees what you do'));
    await userEvent.click(await screen.findByRole('button', { name: 'Try again' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Load more' }));
    await waitFor(() => expect(screen.getByText('Bob').closest('li')).toHaveFocus());
    expect(screen.getByText('Ana')).toBeVisible();
    rerender(page([cohortOf({ people_count: 3 }, isIn)], started));
    await waitFor(() => expect(people).toHaveBeenCalledTimes(4));
  });

  it('asks before the person leaves, and then gives the focus to the title of the page', async () => {
    const leave = vi.spyOn(api, 'leave').mockResolvedValue({ ok: true, message: '', data: undefined });
    const { rerender } = render(page([cohortOf({}, isIn)], started));
    vi.mocked(router.visit).mockImplementationOnce((_to, options) => {
      rerender(page([], started));
      options?.onFinish?.({} as never);
    });
    await userEvent.click(button('Leave the cohort'));
    const question = within(screen.getByRole('dialog'));
    expect(leave).not.toHaveBeenCalled();
    await userEvent.click(question.getByRole('button', { name: 'Leave the cohort' }));
    expect(leave).toHaveBeenCalledExactlyOnceWith('c1', 'p1', 'h1');
    await waitFor(() => expect(screen.getByRole('heading', { level: 1 })).toHaveFocus());
  });
});

it('has the kept places on the home, and the week in the card of the program', () => {
  const cohorts = [cohortOf({}, isIn), cohortOf({ cuid: 'h2', slug: 'march', title: 'March' }, isKept)];
  const { rerender } = render(here(<KeptPlaceCards cohorts={[cohortOf({}, { ...isKept, kept_by: null })]} />));
  expect(screen.getByRole('region', { name: 'A host keeps a place for you' })).toBeVisible();
  rerender(here(<KeptPlaceCards cohorts={cohorts} showCommunity />));
  expect(screen.getAllByRole('link')).toEqual([link('See what it is: March')]);
  expect(screen.getByRole('region', { name: /Lise.* keeps a place for you/ })).toHaveTextContent('Tests');
  render(here(<UserProgramCard program={userProgramOf()} reloads={[]} cohort={cohorts[0]} />));
  expect(screen.getByText(sentenceText('January 2027, week 3 of 6'))).toBeVisible();
  expect(screen.queryByText(PROGRAM_WORDS.stepsDone(3, 7))).toBeNull();
});

it('finds each change of a notice, and nothing when its key is the same', () => {
  const read = cohortOf();
  const now = cohortOf({ hosts: [], time_zone: 'Asia/Tokyo', notice: { ...read.notice, version: 2, key: 'k2' } as Cohort['notice'] });
  expect(changesOf(read, now).map(({ what }) => what)).toEqual(['zone', 'hosts', 'text']);
  expect(changesOf(read, { ...now, notice: read.notice })).toEqual([]);
});

import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import axe from 'axe-core';
import type { Community, CommunityPlan } from '@knowii/common';
import { AppDataProvider } from '@knowii/common';
import { actOf, givenPlanOf, limitOf, planOf } from '@/Components/Communities/plan-fixtures';
import CommunityPlanPage from './Plan';

const page = vi.hoisted(() => ({ props: { instance: { contactEmail: 'hello@example.com' } as { contactEmail: string } | undefined } }));
vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  router: { visit: vi.fn(), reload: vi.fn() },
  usePage: () => page,
}));

vi.mock('@/Layouts/AppLayout', () => ({
  default: ({ children }: { children: React.ReactNode }) => <main>{children}</main>,
}));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (name: string, params?: Record<string, string>) => `/${name}/${Object.values(params ?? {}).join('/')}`,
    writable: true,
  });
});
beforeEach(() => {
  page.props.instance = { contactEmail: 'hello@example.com' };
});

const community = { cuid: 'c1', name: 'Notes & Friends', slug: 'garden', visibility: 'public' } as Community;

const renderPage = (plan: CommunityPlan, isOwner = true) =>
  render(
    <AppDataProvider>
      <CommunityPlanPage community={community} plan={plan} isOwner={isOwner} />
    </AppDataProvider>,
  );

const card = (name: string) => screen.getByRole('region', { name });
const items = (name: string) =>
  within(card(name))
    .getAllByRole('listitem')
    .map((item) => item.textContent);

describe('the page "Plan" (#1910)', () => {
  it('says what the first plan has, how much is used, and what the larger plans have', async () => {
    renderPage(planOf());

    expect(screen.getByRole('heading', { level: 1, name: 'Plan' })).toBeInTheDocument();
    expect(card('Your plan')).toHaveTextContent('FreeEvery community here starts with this plan. It has no last day.');
    expect(card('Your plan')).not.toHaveTextContent('Why');
    expect(items('In use')).toEqual([
      'Members212 of 500 in useThe owner and everybody who joined.',
      'Team1 of 3 in useThe admins and the moderators, without the owner.',
      'Spaces5 of 10 in useEvery space, of every kind.',
      'Storage717 MB of 2 GB in useText, profile pictures and exports do not count.See the files',
    ]);
    expect(within(card('In use')).getByRole('link', { name: 'See the files' })).toHaveAttribute('href', '/communities.storage/garden');
    expect(items('What you can use')).toEqual(['Every kind of space']);
    expect(card('What you can use')).toHaveTextContent(
      'Standard also has a private or invitation-only community, programs, and live rooms.',
    );
    expect(screen.queryByRole('region', { name: 'What the team of this site did' })).toBeNull();
    expect(
      (await axe.run(document.body, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } })).violations,
    ).toEqual([]);
  });

  it('shows the plans of the site with their prices, each one with what comes on top, and marks the one of the community', () => {
    renderPage(givenPlanOf());
    const plans = within(card('The plans of this site'));

    expect(plans.getAllByRole('heading', { level: 3 }).map((heading) => heading.parentElement?.textContent)).toEqual([
      'Free',
      'StandardYour plan',
      'Plus',
    ]);
    const [free, standard, larger] = plans.getAllByRole('heading', { level: 3 }).map((heading) => heading.closest('li')?.textContent);
    expect(free).toBe(
      'FreeIt costs nothing500 members3 admins and moderators10 spaces2 GB of storageEvery kind of spaceEverybody can find and join the community',
    );
    expect(standard).toBe(
      'StandardYour planEUR 59 a monthor EUR 590 a year, without taxNo limit on members10 admins and moderators30 spaces200 GB of storageEverything in Free, and:A private community, or by invitation onlyProgramsLive rooms',
    );
    expect(larger).toBe(
      'PlusEUR 149 a monthor EUR 1,490 a year, without taxNo limit on members50 admins and moderators100 spaces500 GB of storageEverything in Standard',
    );
    // Nothing is sold here
    expect(plans.queryByRole('button')).toBeNull();
  });

  it('says why a plan by hand is there and until when, and what the team of this site did', () => {
    renderPage(
      givenPlanOf({ acts: [actOf({ kind: 'changed', on: '2026-12-20' }), actOf({ kind: 'last_day', on: '2026-12-10', reason: null })] }),
    );

    expect(card('Your plan')).toHaveTextContent(
      'StandardThe team of this site gave this plan to your community. Its last day is 30 June 2027.Why: Pilot of the writing course',
    );
    expect(items('What you can use')).toEqual([
      'Every kind of space',
      'A private community, or by invitation only',
      'Programs',
      'Live rooms',
    ]);
    expect(items('What the team of this site did')).toEqual([
      'The last day of Standard is now 30 June 202720 December 2026. Why: Pilot of the writing course',
      // Nobody did this one: no reason
      'Standard reached its last day10 December 2026',
    ]);
  });

  it('never promises that a plan by hand or an exemption has no end', () => {
    const { container, unmount } = renderPage(givenPlanOf({ ends_on: null }));
    expect(card('Your plan')).toHaveTextContent('It has no last day.');
    expect(container).not.toHaveTextContent(/no end|for ever|always/i);
    unmount();

    renderPage(
      givenPlanOf({ plan: { key: 'all', name: null }, source: 'exemption', ends_on: null, reason: 'Run by the team of this site' }),
    );
    expect(card('Your plan')).toHaveTextContent(
      'EverythingThis community has everything that this site has, without a plan. It has no last day.Why: Run by the team of this site',
    );
    expect(within(card('The plans of this site')).queryByText('Your plan')).toBeNull();
  });

  it('says what the community keeps of before, with the lower number of its plan', () => {
    renderPage(
      planOf({
        kept_plan: { key: 'standard', name: 'Standard', since: '2027-03-12', private: true, features: ['programs'] },
        limits: [limitOf('spaces', 14, 30, { of_the_plan: 10 })],
      }),
    );

    expect(card('Your plan')).toHaveTextContent(
      /You keep what you had beforeFree has no private or invitation-only community and no programs\. .* at least 14 days before\./,
    );
    expect(items('In use')).toEqual(['Spaces14 of 30 in useEvery space, of every kind. Free has 10.']);
  });

  it('shows a bar for a limit only, and no bar can be larger than its place', () => {
    renderPage(planOf({ limits: [limitOf('members', 700, 500, { state: 'full' }), limitOf('team', 4, null), limitOf('spaces', 0, 10)] }));

    expect(screen.getByTestId('members-bar').firstElementChild).toHaveStyle({ width: '100%' });
    expect(screen.queryByTestId('team-bar')).toBeNull();
    expect(screen.getByTestId('spaces-bar')).toBeEmptyDOMElement();
    expect(screen.getByText('Nobody new can join. Everybody who is in stays.')).toBeInTheDocument();
  });

  it('lets the owner write to the team of the site, and tells an admin who can ask', () => {
    const { unmount } = renderPage(planOf());
    expect(screen.getByText('To change your plan, write to the team of this site.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Write to the team of this site' })).toHaveAttribute(
      'href',
      'mailto:hello@example.com?subject=The%20plan%20of%20Notes%20%26%20Friends',
    );
    unmount();

    renderPage(planOf(), false);
    expect(screen.getByText('The owner of this community can ask for another plan.')).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: /Write to/ })).toBeNull();
  });

  it('has no button without an address of the site', () => {
    page.props.instance = undefined;
    renderPage(planOf());

    expect(screen.queryByRole('link', { name: /Write to/ })).toBeNull();
  });

  it('says that a community has no plan yet, and that nothing is missing', () => {
    renderPage(planOf({ plan: null, source: null, can_be_private: true, features: [{ feature: 'rooms', allowed: true }] }));

    expect(card('Your plan')).toHaveTextContent('No plan yetThis community can use everything until it gets a plan.');
    expect(card('What you can use')).not.toHaveTextContent('also has');
  });

  it('gives the names and the reasons of people their own direction', () => {
    renderPage(givenPlanOf({ plan: { key: 'grove', name: 'חורש' }, reason: 'קורס כתיבה', acts: [actOf({ reason: 'קורס כתיבה' })] }));

    expect(card('Your plan')).toHaveTextContent('\u2068חורש\u2069');
    expect(screen.getAllByText('קורס כתיבה').map((reason) => reason.tagName)).toEqual(['BDI', 'BDI']);
  });
});

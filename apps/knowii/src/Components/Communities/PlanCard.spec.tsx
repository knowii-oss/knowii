import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { CommunityPlan } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { givenPlanOf, limitOf, planOf } from './plan-fixtures';
import { PlanCard } from './PlanCard';

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (name: string, params?: Record<string, string>) => `/${name}/${Object.values(params ?? {}).join('/')}`,
    writable: true,
  });
});

afterEach(() => {
  vi.restoreAllMocks();
});

const answer = (data: CommunityPlan) => ({ ok: true as const, message: '', data });
const renderCard = () =>
  render(
    <AppDataProvider>
      <PlanCard community={{ cuid: 'c1', slug: 'garden' }} />
    </AppDataProvider>,
  );

describe('the card "Plan" of the settings (#1910)', () => {
  it('shows the plan with its last day, and links to the page', async () => {
    const read = vi.spyOn(knowiiApiClient.communities, 'plan').mockResolvedValue(answer(givenPlanOf()));
    renderCard();

    expect(screen.getByRole('status')).toHaveTextContent('The plan loads');
    expect(await screen.findByText('Standard')).toBeInTheDocument();
    expect(read).toHaveBeenCalledWith('c1');
    expect(screen.queryByRole('status')).not.toBeInTheDocument();
    expect(screen.getByRole('region', { name: 'Plan' })).toHaveTextContent('Standard until 30 June 2027');
    // Nothing is nearly used up
    expect(screen.queryByRole('list')).not.toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'See the plan' })).toHaveAttribute('href', '/communities.plan/garden');
  });

  it('names only the limits that are nearly used up', async () => {
    const limits = [
      limitOf('members', 461, 500, { state: 'nearly_full' }),
      limitOf('team', 1, 3),
      limitOf('spaces', 10, 10, { state: 'full' }),
      limitOf('storage', 0, null),
    ];
    vi.spyOn(knowiiApiClient.communities, 'plan').mockResolvedValue(answer(planOf({ limits })));
    renderCard();

    expect(await screen.findByText('Free')).toBeInTheDocument();
    expect(screen.getAllByRole('listitem').map((item) => item.textContent)).toEqual([
      'Members: 461 of 500 in use',
      'Spaces: 10 of 10 in use',
    ]);
  });

  it('has words for an exemption, and for a community without a plan', async () => {
    const read = vi.spyOn(knowiiApiClient.communities, 'plan').mockResolvedValueOnce(answer(planOf({ plan: { key: 'all', name: null } })));
    const { unmount } = renderCard();
    expect(await screen.findByText('Everything')).toBeInTheDocument();
    unmount();

    read.mockResolvedValueOnce(answer(planOf({ plan: null, source: null })));
    renderCard();
    expect(await screen.findByText('No plan now')).toBeInTheDocument();
  });

  it('says that the plan did not load, and tries again', async () => {
    const read = vi.spyOn(knowiiApiClient.communities, 'plan').mockResolvedValueOnce({ ok: false, status: 0, message: '', errors: {} });
    renderCard();

    expect(await screen.findByRole('alert')).toHaveTextContent('The plan did not load.');
    let give: (data: ReturnType<typeof answer>) => void = () => undefined;
    read.mockReturnValueOnce(new Promise((resolve) => (give = resolve)));
    await userEvent.click(screen.getByRole('button', { name: /Try again/ }));
    // It waits, and the message stays until there is an answer
    expect(screen.getByRole('alert')).toHaveTextContent('Loading again');
    give(answer(planOf()));
    expect(await screen.findByText('Free')).toBeInTheDocument();
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    await waitFor(() => expect(screen.getByText('Plan')).toHaveFocus());
  });
});

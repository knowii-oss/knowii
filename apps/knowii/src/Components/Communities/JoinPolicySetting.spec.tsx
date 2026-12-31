import { afterEach, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { ApiResult, Community, PlanNotice } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { JoinPolicySetting } from './JoinPolicySetting';

const community = {
  cuid: 'c1',
  name: 'Tests',
  slug: 'tests',
  description: '',
  visibility: 'private',
  join_policy: 'invitation',
  created_at: new Date(),
  updated_at: new Date(),
} as Community;

const QUESTION = 'Open this community to anyone with an account?';

const violations = async () => (await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations;

function renderSetting(value: Community = community, onSaved = vi.fn(), closed?: PlanNotice, onRefusedByPlan = vi.fn()) {
  render(
    <AppDataProvider>
      <JoinPolicySetting community={value} onSaved={onSaved} closed={closed} onRefusedByPlan={onRefusedByPlan} />
    </AppDataProvider>,
  );
  return onSaved;
}

// The status of the choice. The pause under it has a status of its own
const saveStatus = () => screen.getAllByRole('status')[0]!;
const byInvitation = () => screen.getByRole('radio', { name: /By invitation/ });
const open = () => screen.getByRole('radio', { name: /Open/ });

afterEach(() => {
  vi.restoreAllMocks();
});

describe('JoinPolicySetting (#1486, #1569)', () => {
  it('shows the two choices, says what "open" means, and has an empty status', () => {
    renderSetting();

    expect(byInvitation()).toBeChecked();
    // The team, not "a manager" (#1594)
    expect(byInvitation().closest('label')).toHaveTextContent('People join when the team invites them.');
    expect(open()).not.toBeChecked();
    expect(open()).toHaveAccessibleDescription('Anyone with an account can join this community and read its members-only spaces.');
    expect(saveStatus()).toHaveTextContent('');
  });

  it.each(['open', 'invitation'] as const)(
    'has "Nobody new for 7 days" under the choice, and gives its answer to the page: %s (#1910)',
    async (join_policy) => {
      const paused = { ...community, join_policy, joins_paused_until: '2031-01-06T13:05:27Z' };
      vi.spyOn(knowiiApiClient.communities, 'pauseJoins').mockResolvedValue({ ok: true, message: '', data: paused });
      const onSaved = renderSetting({ ...community, join_policy });
      await userEvent.click(
        within(screen.getByRole('region', { name: 'Who can join' })).getByRole('button', { name: 'Nobody new for 7 days' }),
      );

      expect(screen.getByRole('button', { name: 'End the pause' })).toBeInTheDocument();
      expect(onSaved).toHaveBeenCalledExactlyOnceWith(paused);
      expect(join_policy === 'open' ? open() : byInvitation()).toBeChecked();
    },
  );

  it('shows "Open" for an open community', () => {
    renderSetting({ ...community, join_policy: 'open' });

    expect(open()).toBeChecked();
  });

  it('asks before it opens the community, and saves nothing before the yes', async () => {
    const update = vi.spyOn(knowiiApiClient.communities, 'updateJoinPolicy');
    renderSetting();

    byInvitation().focus();
    await userEvent.keyboard('{ArrowDown}');

    const dialog = await screen.findByRole('dialog', { name: QUESTION });
    expect(dialog).toHaveAccessibleDescription(
      'Anyone with an account can then join without an invitation. If you change it back later, the people who joined stay members.',
    );
    expect(within(dialog).getByRole('button', { name: 'Open the community' })).toBeInTheDocument();
    await waitFor(() => expect(within(dialog).getByRole('button', { name: 'Cancel' })).toHaveFocus());
    expect(update).not.toHaveBeenCalled();
    expect(byInvitation()).toBeChecked();
  });

  it('during a pause of the joins, the question says that people can join after it (#1910)', async () => {
    renderSetting({ ...community, joins_paused_until: '2031-01-06T13:05:27Z' });
    await userEvent.click(open());

    expect(await screen.findByRole('dialog', { name: QUESTION })).toHaveAccessibleDescription(
      'After the pause, anyone with an account can join without an invitation. If you change it back later, the people who joined stay members.',
    );
  });

  it('"Cancel" keeps "By invitation" and gives the focus back to the choice', async () => {
    const update = vi.spyOn(knowiiApiClient.communities, 'updateJoinPolicy');
    const onSaved = renderSetting();

    await userEvent.click(open());
    await userEvent.click(within(await screen.findByRole('dialog', { name: QUESTION })).getByRole('button', { name: 'Cancel' }));

    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    await waitFor(() => expect(open()).toHaveFocus());
    expect(byInvitation()).toBeChecked();
    expect(open()).not.toBeChecked();
    expect(update).not.toHaveBeenCalled();
    expect(onSaved).not.toHaveBeenCalled();
  });

  it('Escape keeps "By invitation" and gives the focus back to the choice', async () => {
    const update = vi.spyOn(knowiiApiClient.communities, 'updateJoinPolicy');
    renderSetting();

    byInvitation().focus();
    await userEvent.keyboard('{ArrowDown}');
    await screen.findByRole('dialog', { name: QUESTION });
    await userEvent.keyboard('{Escape}');

    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    await waitFor(() => expect(open()).toHaveFocus());
    expect(byInvitation()).toBeChecked();
    expect(update).not.toHaveBeenCalled();
  });

  it('"Open the community" saves, says "Saved", and gives the focus back to the choice', async () => {
    const saved = { ...community, join_policy: 'open' } as Community;
    const update = vi.spyOn(knowiiApiClient.communities, 'updateJoinPolicy').mockResolvedValue({ ok: true, message: '', data: saved });
    const onSaved = renderSetting();

    byInvitation().focus();
    await userEvent.keyboard('{ArrowDown}');
    await userEvent.click(
      within(await screen.findByRole('dialog', { name: QUESTION })).getByRole('button', { name: 'Open the community' }),
    );

    expect(update).toHaveBeenCalledWith('c1', 'open');
    await waitFor(() => expect(saveStatus()).toHaveTextContent('Saved'));
    expect(onSaved).toHaveBeenCalledWith(saved);
    expect(open()).toBeChecked();
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    await waitFor(() => expect(open()).toHaveFocus());
  });

  it('saves "By invitation" at once, without a question: "Saving", then "Saved"', async () => {
    const saved = { ...community, join_policy: 'invitation' } as Community;
    let answer: (result: ApiResult<Community>) => void = () => undefined;
    const update = vi
      .spyOn(knowiiApiClient.communities, 'updateJoinPolicy')
      .mockReturnValue(new Promise<ApiResult<Community>>((resolve) => (answer = resolve)));
    const onSaved = renderSetting({ ...community, join_policy: 'open' });

    open().focus();
    await userEvent.keyboard('{ArrowUp}');

    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    expect(update).toHaveBeenCalledWith('c1', 'invitation');
    expect(byInvitation()).toBeChecked();
    expect(screen.getByRole('group', { name: 'Who can join this community' })).toHaveAttribute('aria-busy', 'true');
    expect(saveStatus()).toHaveTextContent('Saving');

    answer({ ok: true, message: '', data: saved });

    await waitFor(() => expect(saveStatus()).toHaveTextContent('Saved'));
    expect(onSaved).toHaveBeenCalledWith(saved);
    expect(byInvitation()).toBeChecked();
    expect(byInvitation()).toHaveFocus();
  });

  it('goes back to the saved value and says the error when the save fails', async () => {
    vi.spyOn(knowiiApiClient.communities, 'updateJoinPolicy').mockResolvedValue({
      ok: false,
      status: 403,
      message: 'Failed to save who can join.',
      errors: {},
    });
    const readAgain = vi.fn();
    const onSaved = renderSetting({ ...community, join_policy: 'open' }, vi.fn(), undefined, readAgain);

    await userEvent.click(byInvitation());

    await waitFor(() => expect(saveStatus()).toHaveTextContent('Failed to save who can join.'));
    expect(readAgain).not.toHaveBeenCalled();
    expect(open()).toBeChecked();
    expect(onSaved).not.toHaveBeenCalled();
    expect(screen.queryByRole('alert')).toBeNull();
  });

  describe('on a plan without "By invitation" (#1910)', () => {
    const closed: PlanNotice = { message: 'A community by invitation only is in the plan Oak.', plan_url: '/tests/plan' };
    const openOne = { ...community, join_policy: 'open' } as Community;

    it('an open community reads why "By invitation" is off, with the way to the plans, and a press does nothing', async () => {
      const update = vi.spyOn(knowiiApiClient.communities, 'updateJoinPolicy');
      renderSetting(openOne, vi.fn(), closed);

      expect(byInvitation()).toHaveAttribute('aria-disabled', 'true');
      expect(byInvitation()).toBeEnabled();
      expect(byInvitation()).toHaveAccessibleDescription(`People join when the team invites them. ${closed.message}`);
      expect(open()).not.toHaveAttribute('aria-disabled');
      expect(open()).toHaveAccessibleDescription('Anyone with an account can join this community and read its members-only spaces.');
      expect(screen.getAllByText(closed.message)).toHaveLength(1);
      expect(screen.getByRole('link', { name: 'See the plans' })).toHaveAttribute('href', '/tests/plan');
      expect(screen.queryByRole('alert')).toBeNull();
      expect(await violations()).toEqual([]);

      await userEvent.click(byInvitation());
      open().focus();
      await userEvent.keyboard('{ArrowUp}');

      expect(update).not.toHaveBeenCalled();
      expect(open()).toBeChecked();
      expect(saveStatus()).toHaveTextContent('');
    });

    it('a community by invitation keeps it and reads nothing, until the question before "Open": there is no way back', async () => {
      const update = vi.spyOn(knowiiApiClient.communities, 'updateJoinPolicy').mockResolvedValue({ ok: true, message: '', data: openOne });
      renderSetting(community, vi.fn(), closed);

      expect(byInvitation()).not.toHaveAttribute('aria-disabled');
      expect(byInvitation()).toHaveAccessibleDescription('People join when the team invites them.');
      expect(screen.queryByText(closed.message)).toBeNull();

      await userEvent.click(open());
      const dialog = await screen.findByRole('dialog', { name: QUESTION });
      expect(dialog).toHaveAccessibleDescription(
        'Anyone with an account can then join without an invitation. You cannot change it back on your plan.',
      );
      expect(update).not.toHaveBeenCalled();
      await userEvent.click(within(dialog).getByRole('button', { name: 'Open the community' }));

      expect(update).toHaveBeenCalledExactlyOnceWith('c1', 'open');
      // From now on, the choice is off
      await waitFor(() => expect(byInvitation()).toHaveAttribute('aria-disabled', 'true'));
      expect(screen.getByText(closed.message)).toBeInTheDocument();
      expect(saveStatus()).toHaveTextContent('Saved');
    });

    it('keeps the refusal when the notice of the page comes, and forgets it when the plan gives it again', async () => {
      const ofPlan: ApiResult<Community> = {
        ok: false,
        status: 403,
        message: closed.message,
        errors: { join_policy: [closed.message] },
        isRule: true,
        isOfPlan: true,
        planUrl: '/tests/plan',
      };
      vi.spyOn(knowiiApiClient.communities, 'updateJoinPolicy').mockResolvedValue(ofPlan);
      const settingOf = (notice?: PlanNotice) => (
        <AppDataProvider>
          <JoinPolicySetting community={openOne} closed={notice} />
        </AppDataProvider>
      );
      const { rerender } = render(settingOf());
      await userEvent.click(byInvitation());
      expect(await screen.findByRole('alert')).toHaveTextContent(closed.message);

      rerender(settingOf(closed));
      expect(screen.getByRole('alert')).toHaveTextContent(closed.message);
      expect(screen.getAllByText(closed.message)).toHaveLength(1);
      expect(await violations()).toEqual([]);

      rerender(settingOf());
      expect(screen.queryByText(closed.message)).toBeNull();
      expect(byInvitation()).toHaveAccessibleDescription('People join when the team invites them.');
    });

    it('a page that is older than the end of the plan says the refusal once, and lets the person try again', async () => {
      const update = vi.spyOn(knowiiApiClient.communities, 'updateJoinPolicy').mockResolvedValueOnce({
        ok: false,
        status: 403,
        message: closed.message,
        errors: { join_policy: [closed.message] },
        isRule: true,
        isOfPlan: true,
        planUrl: '/tests/plan',
      });
      const readAgain = vi.fn();
      renderSetting(openOne, vi.fn(), undefined, readAgain);

      await userEvent.click(byInvitation());

      expect(await screen.findByRole('alert')).toHaveTextContent(closed.message);
      expect(readAgain).toHaveBeenCalledOnce();
      expect(screen.getAllByText(closed.message)).toHaveLength(1);
      expect(saveStatus()).toHaveTextContent('');
      expect(screen.getByRole('link', { name: /^See the plans/ })).toHaveAttribute('href', '/tests/plan');
      expect(byInvitation()).toHaveAccessibleDescription(`People join when the team invites them. ${closed.message}`);
      expect(open()).toBeChecked();

      update.mockResolvedValueOnce({ ok: true, message: '', data: community });
      await userEvent.click(byInvitation());

      await waitFor(() => expect(saveStatus()).toHaveTextContent('Saved'));
      expect(screen.queryByRole('alert')).toBeNull();
      expect(byInvitation()).toBeChecked();
    });
  });
});

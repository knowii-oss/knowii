import { beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { ApiResult, Community, PlanNotice } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { UpdateCommunityForm } from './UpdateCommunityForm';

// The guards that the form gives to the router ("before")
const router = vi.hoisted(() => ({ guards: new Set<unknown>() }));
vi.mock('@inertiajs/react', () => ({
  router: {
    visit: vi.fn(),
    on: (_type: string, guard: unknown) => {
      router.guards.add(guard);
      return () => router.guards.delete(guard);
    },
  },
}));

const community = {
  cuid: 'c1',
  name: 'Tests',
  slug: 'tests',
  description: 'Old description',
  visibility: 'private',
  moderator_permissions: { manage_spaces: false, manage_members: false, pin_posts: true, delete_content: true },
  created_at: new Date(),
  updated_at: new Date(),
} as Community;

const violations = async () => (await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations;

function renderForm(value: Community = community, onSaved = vi.fn(), closed?: PlanNotice, onRefusedByPlan = vi.fn()) {
  render(
    <AppDataProvider>
      <UpdateCommunityForm community={value} onSaved={onSaved} closed={closed} onRefusedByPlan={onRefusedByPlan} />
    </AppDataProvider>,
  );
  return onSaved;
}

describe('UpdateCommunityForm', () => {
  beforeEach(() => {
    vi.restoreAllMocks();
    vi.spyOn(knowiiApiClient.communities, 'isNameAvailable').mockResolvedValue({ ok: true, message: '', data: { available: true } });
  });

  it('saves the changed details and keeps Save disabled until something changes (#1129)', async () => {
    const saved = { ...community, name: 'Renamed', visibility: 'public' as const };
    const update = vi.spyOn(knowiiApiClient.communities, 'update').mockResolvedValue({ ok: true, message: '', data: saved });
    const onSaved = renderForm();

    expect(screen.getByRole('button', { name: 'Save' })).toBeDisabled();
    await userEvent.clear(screen.getByLabelText('Name'));
    await userEvent.type(screen.getByLabelText('Name'), 'Renamed');
    await userEvent.click(screen.getByRole('radio', { name: /Public/ }));
    expect(await screen.findByText('This name is available.')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Save' }));

    await waitFor(() =>
      expect(update).toHaveBeenCalledWith('c1', { name: 'Renamed', description: 'Old description', visibility: 'public' }),
    );
    await waitFor(() => expect(onSaved).toHaveBeenCalledWith(saved));
  });

  it('asks before a link of the page or a reload loses the changes (#1595, #1580)', async () => {
    const link = () => {
      let isStopped = false;
      const visit = { url: new URL('http://localhost/dashboard'), method: 'get', only: [], except: [] };
      act(() => {
        for (const guard of [...router.guards]) {
          (guard as (event: object) => void)({ detail: { visit }, preventDefault: () => (isStopped = true) });
        }
      });
      return isStopped;
    };
    const reload = () => {
      const event = new Event('beforeunload', { cancelable: true });
      window.dispatchEvent(event);
      return event.defaultPrevented;
    };
    vi.spyOn(knowiiApiClient.communities, 'update').mockResolvedValue({
      ok: true,
      message: '',
      data: { ...community, description: 'Old description, new end' },
    });
    renderForm();
    expect(reload()).toBe(false);
    expect(link()).toBe(false);
    await userEvent.type(screen.getByLabelText(/Description/), ', new end');
    expect(reload()).toBe(true);
    expect(link()).toBe(true);
    expect(await screen.findByRole('dialog', { name: 'Discard your changes?' })).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Keep editing' }));
    expect(screen.getByLabelText(/Description/)).toHaveValue('Old description, new end');

    await userEvent.click(await screen.findByRole('button', { name: 'Save' }));
    await waitFor(() => expect(reload()).toBe(false));
    expect(link()).toBe(false);
  });

  it('does not ask while the changes are sent, and asks again after a refusal (#1580)', async () => {
    let refuse: () => void = () => undefined;
    vi.spyOn(knowiiApiClient.communities, 'update').mockReturnValue(
      new Promise((resolve) => {
        refuse = () =>
          resolve({ ok: false, status: 400, message: 'Invalid', errors: { description: ['The description is not possible'] } });
      }),
    );
    renderForm();
    await userEvent.type(screen.getByLabelText(/Description/), ', new end');
    expect(router.guards.size).toBe(1);

    await userEvent.click(screen.getByRole('button', { name: 'Save' }));
    await waitFor(() => expect(router.guards.size).toBe(0));
    await act(async () => refuse());

    expect(await screen.findByText('The description is not possible')).toBeInTheDocument();
    expect(router.guards.size).toBe(1);
  });

  it('follows the change of another manager, and keeps what the person typed', async () => {
    const formOf = (value: Community) => (
      <AppDataProvider>
        <UpdateCommunityForm community={value} onSaved={vi.fn()} />
      </AppDataProvider>
    );
    const { rerender } = render(formOf(community));
    await userEvent.type(screen.getByLabelText('Name'), ' of mine');
    rerender(formOf({ ...community, name: 'Renamed', description: 'New description', visibility: 'public' }));

    expect(screen.getByLabelText('Name')).toHaveValue('Tests of mine');
    expect(screen.getByLabelText(/Description/)).toHaveValue('New description');
    expect(screen.getByRole('radio', { name: /Public/ })).toBeChecked();
    await waitFor(() => expect(screen.getByRole('button', { name: 'Save' })).toBeEnabled());
  });

  it('has nothing to save when another manager made the same change', async () => {
    const formOf = (value: Community) => (
      <AppDataProvider>
        <UpdateCommunityForm community={value} onSaved={vi.fn()} />
      </AppDataProvider>
    );
    const { rerender } = render(formOf(community));
    await userEvent.click(screen.getByRole('radio', { name: /Public/ }));
    await waitFor(() => expect(screen.getByRole('button', { name: 'Save' })).toBeEnabled());
    rerender(formOf({ ...community, visibility: 'public' }));

    await waitFor(() => expect(screen.getByRole('button', { name: 'Save' })).toBeDisabled());
  });

  it('keeps the error of a field when another manager saves another one', async () => {
    const formOf = (value: Community) => (
      <AppDataProvider>
        <UpdateCommunityForm community={value} onSaved={vi.fn()} />
      </AppDataProvider>
    );
    const { rerender } = render(formOf(community));
    await userEvent.clear(screen.getByLabelText('Name'));
    await userEvent.type(screen.getByLabelText('Name'), 'ab');
    await userEvent.click(screen.getByRole('button', { name: 'Save' }));
    expect(await screen.findByText(/^Use between \d+ and \d+ characters$/)).toBeInTheDocument();
    rerender(formOf({ ...community, description: 'New description' }));

    expect(screen.getByLabelText(/Description/)).toHaveValue('New description');
    expect(screen.getByText(/^Use between \d+ and \d+ characters$/)).toBeInTheDocument();
  });

  it('says at "Public" what a link to the community shows when anyone can join, before the save (#1910)', async () => {
    renderForm();
    const group = screen.getByRole('radiogroup', { name: 'Visibility' });
    const words = /When "Who can join" is "Open", a link to the community also shows its name and "Join" to anyone with an account\./;
    expect(group).not.toHaveAccessibleDescription(words);

    await userEvent.click(screen.getByRole('radio', { name: /Public/ }));

    expect(group).toHaveAccessibleDescription(words);
    expect(group).toHaveAccessibleDescription(/Each space says who can read it\.$/);
  });

  it('refuses a name that is too short before calling the API (#1129)', async () => {
    const update = vi.spyOn(knowiiApiClient.communities, 'update');
    renderForm();

    await userEvent.clear(screen.getByLabelText('Name'));
    await userEvent.type(screen.getByLabelText('Name'), 'ab');
    await userEvent.click(screen.getByRole('button', { name: 'Save' }));

    expect(await screen.findByText(/^Use between \d+ and \d+ characters$/)).toBeInTheDocument();
    expect(update).not.toHaveBeenCalled();
  });

  it('gives the focus to the choice of the visibility when the server refuses it', async () => {
    vi.spyOn(knowiiApiClient.communities, 'update').mockResolvedValue({
      ok: false,
      status: 400,
      message: 'Invalid',
      errors: { visibility: ['This visibility is not possible'] },
    });
    renderForm();
    await userEvent.click(screen.getByRole('radio', { name: /Public/ }));
    await userEvent.click(screen.getByRole('button', { name: 'Save' }));

    expect(await screen.findByText('This visibility is not possible')).toBeInTheDocument();
    await waitFor(() => expect(screen.getByRole('radio', { name: /Public/ })).toHaveFocus());
  });

  describe('on a plan without private communities (#1910)', () => {
    const closed: PlanNotice = { message: 'A private community is in the plan Oak.', plan_url: '/tests/plan' };
    const publicOne = { ...community, visibility: 'public' } as Community;
    const QUESTION = 'Make this community public?';
    const choice = (name: RegExp) => screen.getByRole('radio', { name });

    it('a public community reads why "Private" is off, with the way to the plans, and a press does nothing', async () => {
      renderForm(publicOne, vi.fn(), closed);

      expect(choice(/Private/)).toHaveAttribute('aria-disabled', 'true');
      expect(choice(/Private/)).toHaveAccessibleDescription(closed.message);
      expect(choice(/Public/)).not.toHaveAttribute('aria-disabled');
      expect(choice(/Public/)).not.toHaveAccessibleDescription();
      expect(await violations()).toEqual([]);
      expect(screen.getAllByText(closed.message)).toHaveLength(1);
      expect(screen.queryByRole('alert')).toBeNull();
      // In a new tab: the form can hold words
      const plans = screen.getByRole('link', { name: 'See the plans (in a new tab)' });
      expect(plans).toHaveAttribute('href', '/tests/plan');
      expect(plans).toHaveAttribute('target', '_blank');

      await userEvent.click(choice(/Private/));

      expect(choice(/Public/)).toBeChecked();
      expect(screen.getByRole('button', { name: 'Save' })).toBeDisabled();
    });

    it('a public community saves its other details without a question', async () => {
      const update = vi.spyOn(knowiiApiClient.communities, 'update').mockResolvedValue({ ok: true, message: '', data: publicOne });
      renderForm(publicOne, vi.fn(), closed);

      await userEvent.type(screen.getByLabelText('Description'), ' and more');
      await userEvent.click(screen.getByRole('button', { name: 'Save' }));

      await waitFor(() => expect(update).toHaveBeenCalledOnce());
      expect(screen.queryByRole('dialog')).toBeNull();
    });

    it('a private community can choose "Public", and "Private" again, before the save', async () => {
      renderForm(community, vi.fn(), closed);

      await userEvent.click(choice(/Public/));
      expect(choice(/Private/)).not.toHaveAttribute('aria-disabled');
      await userEvent.click(choice(/Private/));

      expect(choice(/Private/)).toBeChecked();
      await waitFor(() => expect(screen.getByRole('button', { name: 'Save' })).toBeDisabled());
    });

    it('"Make it public" sends everything that the person changed, and the focus is at the choice after the save', async () => {
      const saved = { ...community, name: 'Renamed', visibility: 'public' as const };
      const update = vi.spyOn(knowiiApiClient.communities, 'update').mockResolvedValue({ ok: true, message: '', data: saved });
      renderForm(community, vi.fn(), closed);
      await userEvent.clear(screen.getByLabelText('Name'));
      await userEvent.type(screen.getByLabelText('Name'), 'Renamed');
      await userEvent.click(choice(/Public/));
      expect(await screen.findByText('This name is available.')).toBeInTheDocument();
      await userEvent.click(screen.getByRole('button', { name: 'Save' }));
      await userEvent.click(within(await screen.findByRole('dialog', { name: QUESTION })).getByRole('button', { name: 'Make it public' }));

      await waitFor(() =>
        expect(update).toHaveBeenCalledExactlyOnceWith('c1', { name: 'Renamed', description: 'Old description', visibility: 'public' }),
      );
      // "Save" is off again, so it cannot have the focus
      await waitFor(() => expect(screen.getByRole('button', { name: 'Save' })).toBeDisabled());
      await waitFor(() => expect(choice(/Public/)).toHaveFocus());
      expect(update).toHaveBeenCalledOnce();
    });

    it('a field that the server refuses after the question has the focus, and the dialog does not take it back', async () => {
      const update = vi.spyOn(knowiiApiClient.communities, 'update').mockResolvedValue({
        ok: false,
        status: 400,
        message: 'Invalid',
        errors: { description: ['The description is not possible'] },
      });
      renderForm(community, vi.fn(), closed);
      await userEvent.type(screen.getByLabelText('Description'), ' and more');
      await userEvent.click(choice(/Public/));
      await userEvent.click(screen.getByRole('button', { name: 'Save' }));
      await userEvent.click(within(await screen.findByRole('dialog', { name: QUESTION })).getByRole('button', { name: 'Make it public' }));

      expect(await screen.findByText('The description is not possible')).toBeInTheDocument();
      await waitFor(() => expect(screen.getByLabelText(/Description/)).toHaveFocus());
      // The dialog gives the focus back a quarter of a second after it closed
      await act(() => new Promise((resolve) => setTimeout(resolve, 350)));
      expect(screen.getByLabelText(/Description/)).toHaveFocus();
      expect(update).toHaveBeenCalledOnce();

      // The yes of before does not count for the next question
      await userEvent.click(screen.getByRole('button', { name: 'Save' }));
      await userEvent.click(within(await screen.findByRole('dialog', { name: QUESTION })).getByRole('button', { name: 'Cancel' }));
      await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
      await act(() => new Promise((resolve) => setTimeout(resolve, 350)));
      expect(update).toHaveBeenCalledOnce();
    });

    it('a question that opens again while the one of before fades needs its own yes', async () => {
      const update = vi.spyOn(knowiiApiClient.communities, 'update').mockResolvedValue({ ok: true, message: '', data: publicOne });
      renderForm(community, vi.fn(), closed);
      await userEvent.click(choice(/Public/));
      const save = screen.getByRole('button', { name: 'Save' });
      await userEvent.click(save);
      const yes = within(await screen.findByRole('dialog', { name: QUESTION })).getByRole('button', { name: 'Make it public' });

      // A screen reader can press "Save" behind a dialog that is on its way out
      fireEvent.click(yes);
      fireEvent.click(save);
      await userEvent.click(await screen.findByRole('button', { name: 'Cancel' }));
      await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
      await act(() => new Promise((resolve) => setTimeout(resolve, 350)));

      expect(update).not.toHaveBeenCalled();
    });

    it('says a refusal also when the notice of the page came before the press, and forgets it when the plan gives it again', async () => {
      const ofPlan: ApiResult<Community> = {
        ok: false,
        status: 403,
        message: closed.message,
        errors: { visibility: [closed.message] },
        isRule: true,
        isOfPlan: true,
        planUrl: '/tests/plan',
      };
      const update = vi.spyOn(knowiiApiClient.communities, 'update').mockResolvedValue(ofPlan);
      const formOf = (notice?: PlanNotice) => (
        <AppDataProvider>
          <UpdateCommunityForm community={publicOne} onSaved={vi.fn()} closed={notice} />
        </AppDataProvider>
      );
      const { rerender } = render(formOf());
      await userEvent.type(screen.getByLabelText('Description'), ' and more');
      await userEvent.click(choice(/Private/));
      rerender(formOf(closed));
      expect(screen.queryByRole('alert')).toBeNull();
      await userEvent.click(screen.getByRole('button', { name: 'Save' }));

      // The description is not saved either, and the refusal says it
      expect(await screen.findByRole('alert')).toHaveTextContent(`Your changes are not saved. ${closed.message}`);
      expect(screen.getAllByText(closed.message, { exact: false })).toHaveLength(1);
      expect(screen.getByLabelText('Description')).toHaveValue('Old description and more');
      expect(update).toHaveBeenCalledOnce();

      // The same notice again: the refusal stays. Then the community gets a larger plan
      rerender(formOf({ ...closed }));
      expect(screen.getByRole('alert')).toBeInTheDocument();
      rerender(formOf());
      expect(screen.queryByText(closed.message, { exact: false })).toBeNull();
      expect(choice(/Private/)).toBeChecked();
    });

    it('a private community keeps it and reads nothing: its other details save without a question', async () => {
      const update = vi.spyOn(knowiiApiClient.communities, 'update').mockResolvedValue({ ok: true, message: '', data: community });
      renderForm(community, vi.fn(), closed);

      expect(choice(/Private/)).toBeChecked();
      expect(choice(/Private/)).not.toHaveAccessibleDescription();
      expect(screen.queryByText(closed.message)).toBeNull();

      await userEvent.type(screen.getByLabelText('Description'), ' and more');
      await userEvent.click(screen.getByRole('button', { name: 'Save' }));

      await waitFor(() =>
        expect(update).toHaveBeenCalledExactlyOnceWith('c1', {
          name: 'Tests',
          description: 'Old description and more',
          visibility: 'private',
        }),
      );
      expect(screen.queryByRole('dialog')).toBeNull();
    });

    it('asks before a private community becomes public, because there is no way back, and "Cancel" saves nothing', async () => {
      const update = vi.spyOn(knowiiApiClient.communities, 'update').mockResolvedValue({ ok: true, message: '', data: publicOne });
      const onSaved = renderForm(community, vi.fn(), closed);

      await userEvent.click(choice(/Public/));
      await userEvent.click(screen.getByRole('button', { name: 'Save' }));

      const dialog = await screen.findByRole('dialog', { name: QUESTION });
      expect(dialog).toHaveAccessibleDescription('You cannot change it back on your plan.');
      await userEvent.click(within(dialog).getByRole('button', { name: 'Cancel' }));
      await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
      expect(update).not.toHaveBeenCalled();
      expect(choice(/Public/)).toBeChecked();

      await userEvent.click(screen.getByRole('button', { name: 'Save' }));
      await userEvent.click(within(await screen.findByRole('dialog', { name: QUESTION })).getByRole('button', { name: 'Make it public' }));

      await waitFor(() => expect(onSaved).toHaveBeenCalledExactlyOnceWith(publicOne));
      expect(update).toHaveBeenCalledExactlyOnceWith('c1', { name: 'Tests', description: 'Old description', visibility: 'public' });
      await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    });

    it('a page that is older than the end of the plan says the refusal once at the choice, keeps the words, and lets the person try again', async () => {
      const update = vi.spyOn(knowiiApiClient.communities, 'update').mockResolvedValue({
        ok: false,
        status: 403,
        message: closed.message,
        errors: { visibility: [closed.message] },
        isRule: true,
        isOfPlan: true,
        planUrl: '/tests/plan',
      });
      const readAgain = vi.fn();
      renderForm(publicOne, vi.fn(), undefined, readAgain);

      await userEvent.type(screen.getByLabelText('Description'), ' and more');
      await userEvent.click(choice(/Private/));
      await userEvent.click(screen.getByRole('button', { name: 'Save' }));

      // The description is not saved either, and the refusal says it
      expect(await screen.findByRole('alert')).toHaveTextContent(`Your changes are not saved. ${closed.message}`);
      expect(screen.getAllByText(closed.message, { exact: false })).toHaveLength(1);
      expect(screen.getByRole('link', { name: 'See the plans (in a new tab)' })).toHaveAttribute('href', '/tests/plan');
      expect(screen.getByLabelText('Description')).toHaveValue('Old description and more');
      expect(choice(/Private/)).toBeChecked();
      expect(choice(/Private/)).toHaveAccessibleDescription(`Your changes are not saved. ${closed.message}`);
      await waitFor(() => expect(choice(/Private/)).toHaveFocus());
      expect(readAgain).toHaveBeenCalledOnce();
      expect(await violations()).toEqual([]);

      const saved = { ...publicOne, description: 'Old description and more' };
      update.mockResolvedValue({ ok: true, message: '', data: saved });
      await userEvent.click(choice(/Public/));
      // Another choice: the words of the refusal are not about it, and "Private" can be tried again
      expect(screen.queryByRole('alert')).toBeNull();
      expect(choice(/Private/)).not.toHaveAttribute('aria-disabled');
      expect(choice(/Private/)).not.toHaveAccessibleDescription();
      await userEvent.click(screen.getByRole('button', { name: 'Save' }));

      await waitFor(() => expect(update).toHaveBeenCalledTimes(2));
      expect(screen.queryByRole('alert')).toBeNull();
    });
  });

  it('makes a private community public without a question where the plan gives both, or without plans', async () => {
    const saved = { ...community, visibility: 'public' as const };
    const update = vi.spyOn(knowiiApiClient.communities, 'update').mockResolvedValue({ ok: true, message: '', data: saved });
    renderForm();

    expect(screen.getByRole('radio', { name: /Private/ })).not.toHaveAccessibleDescription();
    await userEvent.click(screen.getByRole('radio', { name: /Public/ }));
    await userEvent.click(screen.getByRole('button', { name: 'Save' }));

    await waitFor(() => expect(update).toHaveBeenCalledOnce());
    expect(screen.queryByRole('dialog')).toBeNull();
  });

  it('shows the field errors of the server (#1129)', async () => {
    vi.spyOn(knowiiApiClient.communities, 'update').mockResolvedValue({
      ok: false,
      status: 400,
      message: 'Invalid',
      errors: { name: ['The name is not available'] },
    });
    renderForm();

    await userEvent.type(screen.getByLabelText('Name'), ' two');
    await screen.findByText('This name is available.');
    await userEvent.click(screen.getByRole('button', { name: 'Save' }));

    expect(await screen.findByText('The name is not available')).toBeInTheDocument();
    await waitFor(() => expect(screen.getByLabelText('Name')).toHaveFocus());
    expect(screen.getByRole('button', { name: 'Save' })).toBeEnabled();
  });

  it('offers no visibility change for a personal community (#1129)', () => {
    renderForm({ ...community, visibility: 'personal' });

    expect(screen.queryByRole('radio')).not.toBeInTheDocument();
    expect(
      screen.getByText('Only you. A place for your own notes and resources. It cannot become a shared community: create one from Home.'),
    ).toBeInTheDocument();
  });

  it('checks a new name with the cuid of the community and blocks Save while the name is taken (#1136)', async () => {
    const check = vi
      .spyOn(knowiiApiClient.communities, 'isNameAvailable')
      .mockResolvedValue({ ok: true, message: '', data: { available: false } });
    renderForm();

    await userEvent.type(screen.getByLabelText('Name'), ' two');

    expect(await screen.findByText('This name is already taken. Choose another one.')).toBeInTheDocument();
    expect(check).toHaveBeenCalledTimes(1);
    expect(check).toHaveBeenCalledWith({ name: 'Tests two', community: 'c1' }, expect.any(AbortSignal));
    expect(screen.getByLabelText('Name')).toHaveAttribute('aria-invalid', 'true');
    expect(screen.getByRole('button', { name: 'Save' })).toBeDisabled();
  });

  it('does not check the current name or the name of a personal community (#1136)', async () => {
    const check = vi.spyOn(knowiiApiClient.communities, 'isNameAvailable');
    renderForm();
    await userEvent.type(screen.getByLabelText('Description'), ' and more');
    expect(screen.getByRole('button', { name: 'Save' })).toBeEnabled();

    cleanup();
    renderForm({ ...community, cuid: 'p1', visibility: 'personal' });
    await userEvent.type(screen.getByLabelText('Name'), ' two');
    await new Promise((resolve) => setTimeout(resolve, 400));

    expect(check).not.toHaveBeenCalled();
  });
});

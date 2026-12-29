import { beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { Community } from '@knowii/common';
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

function renderForm(value: Community = community, onSaved = vi.fn()) {
  render(
    <AppDataProvider>
      <UpdateCommunityForm community={value} onSaved={onSaved} />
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

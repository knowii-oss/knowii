import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import { sentenceText } from '@/test-utils/sentence-text';
import DeleteCommunityForm from './DeleteCommunityForm';

const { visit } = vi.hoisted(() => ({ visit: vi.fn() }));
vi.mock('@inertiajs/react', () => ({ router: { visit } }));

const AXE_OPTIONS = { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } };

function renderForm(name = 'Knowledge Builders') {
  render(
    <AppDataProvider>
      <DeleteCommunityForm communityCuid="c1" communityName={name} />
      <Toaster />
    </AppDataProvider>,
  );
}

async function openDialog() {
  await userEvent.click(screen.getByRole('button', { name: 'Delete the community' }));
  return screen.findByRole('dialog', { name: 'Delete Knowledge Builders?' });
}

describe('DeleteCommunityForm', () => {
  beforeEach(() => {
    vi.restoreAllMocks();
    visit.mockClear();
    vi.stubGlobal(
      'route',
      vi.fn((name: string) => `/${name}`),
    );
  });

  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it('names the community, says what goes, and puts the focus in the field (#1577)', async () => {
    renderForm();
    const dialog = await openDialog();

    expect(dialog).toHaveAccessibleDescription(
      "All its spaces, posts, comments, chat messages, direct messages, events, replays, pages, courses, resources and members' progress are deleted. Its members lose access. This cannot be undone.",
    );
    const field = within(dialog).getByRole('textbox', { name: 'Type the name of the community to confirm: Knowledge Builders' });
    await waitFor(() => expect(field).toHaveFocus());
    // The name in the title and in the label, each in its own direction of writing
    const names = within(dialog).getAllByText('Knowledge Builders');
    expect(names.map((name) => name.getAttribute('dir'))).toEqual(['auto', 'auto']);
    expect((await axe.run(document.body, AXE_OPTIONS)).violations).toEqual([]);
  });

  it('accepts a name with signs, as the server does: the case and the spaces around it do not count', async () => {
    const name = 'C++ (beginners) [2026]';
    renderForm(name);
    await userEvent.click(screen.getByRole('button', { name: 'Delete the community' }));
    const dialog = await screen.findByRole('dialog', { name: `Delete ${name}?` });

    await userEvent.click(within(dialog).getByRole('textbox'));
    await userEvent.paste(' c++ (BEGINNERS) [2026] ');
    expect(within(dialog).getByRole('button', { name: 'Delete the community' })).toBeEnabled();
  });

  it('keeps the button off until the name of the community is typed', async () => {
    const remove = vi.spyOn(knowiiApiClient.communities, 'delete').mockResolvedValue({ ok: true, message: '', data: undefined });
    renderForm();
    const dialog = await openDialog();
    const confirm = within(dialog).getByRole('button', { name: 'Delete the community' });

    expect(confirm).toBeDisabled();
    await userEvent.type(within(dialog).getByRole('textbox'), 'Knowledge');
    expect(confirm).toBeDisabled();
    expect(remove).not.toHaveBeenCalled();
  });

  it('sends the name that the member typed with the request, so that the server checks it again', async () => {
    const remove = vi.spyOn(knowiiApiClient.communities, 'delete').mockResolvedValue({ ok: true, message: '', data: undefined });
    renderForm();
    const dialog = await openDialog();

    await userEvent.type(within(dialog).getByRole('textbox'), 'knowledge builders');
    const confirm = within(dialog).getByRole('button', { name: 'Delete the community' });
    await waitFor(() => expect(confirm).toBeEnabled());
    await userEvent.click(confirm);

    await waitFor(() => expect(remove).toHaveBeenCalledWith({ community: { cuid: 'c1' }, name: 'knowledge builders' }));
    await waitFor(() => expect(visit).toHaveBeenCalled());
    expect(await screen.findByText(sentenceText('Knowledge Builders deleted'))).toBeInTheDocument();
    // The dashboard loads: the dialog stays busy
    expect(confirm).toHaveAttribute('aria-busy', 'true');
    // The visit ended without another page (no network): the question can be used again
    const options = visit.mock.lastCall?.[1] as { onFinish: () => void };
    act(() => options.onFinish());
    expect(confirm).not.toHaveAttribute('aria-busy', 'true');
  });

  it.each([
    [
      'its message',
      { ok: false, status: 403, message: 'You cannot delete this community', errors: {} },
      'You cannot delete this community',
    ],
    [
      'the reason of the name',
      { ok: false, status: 422, message: 'Invalid', errors: { name: ['Give the name of the community to delete it'] } },
      'Give the name of the community to delete it',
    ],
  ] as const)('stays on the page when the server refuses, and shows %s', async (_what, result, words) => {
    vi.spyOn(knowiiApiClient.communities, 'delete').mockResolvedValue({ ...result, errors: result.errors as Record<string, string[]> });
    renderForm();
    const dialog = await openDialog();

    await userEvent.type(within(dialog).getByRole('textbox'), 'Knowledge Builders{Enter}');

    expect(await within(dialog).findByRole('alert')).toHaveTextContent(words);
    expect(visit).not.toHaveBeenCalled();
    expect(screen.queryByText(sentenceText('Knowledge Builders deleted'))).not.toBeInTheDocument();
  });

  it('is empty again the next time it opens', async () => {
    renderForm();
    const dialog = await openDialog();
    await userEvent.type(within(dialog).getByRole('textbox'), 'Knowledge Builders');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Cancel' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());

    expect(within(await openDialog()).getByRole('textbox')).toHaveValue('');
  });
});

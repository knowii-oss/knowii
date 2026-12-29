import { useState } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import { router } from '@inertiajs/react';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import { spaceFixture } from '@/test-utils/spaces';
import { FirstSpaceDialog } from './FirstSpaceDialog';

vi.mock('@inertiajs/react', () => ({ router: { visit: vi.fn() } }));

function renderDialog(personal = false) {
  const onClose = vi.fn();
  function Page() {
    const [open, setOpen] = useState(false);
    return (
      <>
        <button type="button" onClick={() => setOpen(true)}>
          Add your first space
        </button>
        <FirstSpaceDialog
          open={open}
          communityCuid="c1"
          personal={personal}
          spaceHref={(space) => `/space/${space.slug}`}
          onClose={() => {
            onClose();
            setOpen(false);
          }}
          onRefusedByPlan={vi.fn()}
        />
        <Toaster />
      </>
    );
  }
  render(
    <AppDataProvider>
      <Page />
    </AppDataProvider>,
  );
  return onClose;
}

async function openDialog() {
  screen.getByRole('button', { name: 'Add your first space' }).focus();
  await userEvent.keyboard('{Enter}');
  return within(await screen.findByRole('dialog', { name: 'Your first space' }));
}

/**
 * Enter on the chosen type. A browser sends the form then; user-event does it only from a text field
 */
function pressEnterOnTheType() {
  const radio = document.activeElement as HTMLInputElement;
  expect(radio).toHaveAttribute('type', 'radio');
  fireEvent.submit(radio.form as HTMLFormElement);
}

const created = () =>
  vi.spyOn(knowiiApiClient.communities.spaces, 'create').mockResolvedValue({ ok: true, message: '', data: spaceFixture('general') });

describe('FirstSpaceDialog (#1575)', () => {
  beforeEach(() => {
    vi.restoreAllMocks();
    vi.mocked(router.visit).mockReset();
  });

  it('needs one Enter: the type and the name are filled in, and the space opens', async () => {
    const create = created();
    renderDialog();
    const dialog = await openDialog();
    await waitFor(() => expect(dialog.getByRole('radio', { name: /^Discussion/ })).toHaveFocus());
    expect(dialog.getByRole('radio', { name: /^Discussion/ })).toBeChecked();
    expect(dialog.getByLabelText('Name')).toHaveValue('General');

    pressEnterOnTheType();

    await waitFor(() => expect(router.visit).toHaveBeenCalledExactlyOnceWith('/space/general', expect.anything()));
    // No space group: the server takes the first one, or makes it
    expect(create).toHaveBeenCalledExactlyOnceWith('c1', {
      name: 'General',
      description: '',
      emoji: '',
      type: 'discussion',
      visibility: 'members',
      posting_policy: 'members',
    });
  });

  it('makes one space with two Enters, and stays busy and open until the page of the space is there', async () => {
    const create = created();
    const onClose = renderDialog();
    const dialog = await openDialog();
    await waitFor(() => expect(dialog.getByRole('radio', { name: /^Discussion/ })).toHaveFocus());
    // A name that the person wrote: while the space is made, there is nothing to lose and no question
    fireEvent.change(dialog.getByLabelText('Name'), { target: { value: 'Field notes' } });

    pressEnterOnTheType();
    pressEnterOnTheType();
    await waitFor(() => expect(router.visit).toHaveBeenCalledTimes(1));
    pressEnterOnTheType();
    await userEvent.keyboard('{Escape}');
    expect(screen.queryByText('Discard your text?')).toBeNull();

    expect(create).toHaveBeenCalledTimes(1);
    expect(router.visit).toHaveBeenCalledTimes(1);
    expect(dialog.getByRole('button', { name: /Add the space/ })).toHaveAttribute('aria-disabled', 'true');
    expect(onClose).not.toHaveBeenCalled();

    act(() => vi.mocked(router.visit).mock.calls[0]?.[1]?.onFinish?.({} as never));
    expect(onClose).toHaveBeenCalledTimes(1);
  });

  it('suggests a name for each type until the person writes one', async () => {
    created();
    renderDialog();
    const dialog = await openDialog();
    const name = dialog.getByLabelText('Name');
    const suggestions: [RegExp, string][] = [
      [/^Chat/, 'Chat'],
      [/^Pages/, 'Guides'],
      [/^Course/, 'First course'],
      [/^Resources/, 'Resources'],
      [/^Events/, 'Events'],
      [/^Discussion/, 'General'],
    ];
    for (const [type, suggestion] of suggestions) {
      await userEvent.click(dialog.getByRole('radio', { name: type }));
      expect(name).toHaveValue(suggestion);
    }

    // The suggestion is selected: the first letter replaces it
    await userEvent.tab();
    expect(name).toHaveFocus();
    await userEvent.keyboard('Field notes');
    expect(name).toHaveValue('Field notes');
    await userEvent.click(dialog.getByRole('radio', { name: /^Chat/ }));
    expect(name).toHaveValue('Field notes');
  });

  it('starts with pages called "Notes" in a personal community', async () => {
    const create = created();
    renderDialog(true);
    const dialog = await openDialog();
    expect(dialog.getByRole('radio', { name: /^Pages/ })).toBeChecked();
    expect(dialog.getByLabelText('Name')).toHaveValue('Notes');
    await userEvent.click(dialog.getByRole('radio', { name: /^Discussion/ }));
    expect(dialog.getByLabelText('Name')).toHaveValue('Journal');
    await userEvent.click(dialog.getByRole('button', { name: 'Add the space' }));

    await waitFor(() => expect(create).toHaveBeenCalledWith('c1', expect.objectContaining({ name: 'Journal', type: 'discussion' })));
  });

  it.each([
    ['the team plans the events of a shared community (ADR 0053)', false, 'moderators'],
    ['one person has the personal community', true, 'members'],
  ])('sends who can post for "Events": %s', async (_why, personal, policy) => {
    const create = created();
    renderDialog(personal);
    const dialog = await openDialog();
    await userEvent.click(dialog.getByRole('radio', { name: /^Events/ }));
    await userEvent.click(dialog.getByRole('button', { name: 'Add the space' }));

    await waitFor(() => expect(create).toHaveBeenCalledWith('c1', expect.objectContaining({ type: 'events', posting_policy: policy })));
  });

  it('offers no link space: a page outside Knowii is no first place', async () => {
    renderDialog();
    const dialog = await openDialog();
    expect(dialog.getAllByRole('radio').map((radio) => radio.getAttribute('value'))).toEqual([
      'discussion',
      'chat',
      'pages',
      'course',
      'resources',
      'events',
    ]);
    expect(dialog.getByText('Dated events, with a host and a place to meet')).toBeInTheDocument();
  });

  it('says what is wrong with a name, at the field', async () => {
    const create = created();
    renderDialog();
    const dialog = await openDialog();
    const name = dialog.getByLabelText('Name');
    await userEvent.clear(name);
    await userEvent.type(name, 'a{Enter}');

    expect(await dialog.findByText('Use between 2 and 64 characters')).toBeInTheDocument();
    expect(name).toHaveAttribute('aria-invalid', 'true');
    expect(name).toHaveAccessibleDescription('Use between 2 and 64 characters');
    expect(name).toHaveFocus();
    expect(create).not.toHaveBeenCalled();
  });

  it('keeps the words of the person after a refusal, and lets them try again', async () => {
    const create = vi
      .spyOn(knowiiApiClient.communities.spaces, 'create')
      .mockResolvedValueOnce({ ok: false, message: 'A community can have at most 200 spaces', status: 422, errors: {} } as never)
      .mockResolvedValueOnce({ ok: true, message: '', data: spaceFixture('general') });
    renderDialog();
    const dialog = await openDialog();
    await userEvent.clear(dialog.getByLabelText('Name'));
    await userEvent.type(dialog.getByLabelText('Name'), 'Field notes{Enter}');

    expect(await screen.findByText('A community can have at most 200 spaces')).toBeInTheDocument();
    expect(dialog.getByLabelText('Name')).toHaveValue('Field notes');
    expect(dialog.getByLabelText('Name')).toHaveFocus();
    expect(router.visit).not.toHaveBeenCalled();

    await userEvent.click(dialog.getByRole('button', { name: 'Add the space' }));
    await waitFor(() => expect(router.visit).toHaveBeenCalledTimes(1));
    expect(create).toHaveBeenCalledTimes(2);
  });

  it('shows what the server says about the name at the field', async () => {
    vi.spyOn(knowiiApiClient.communities.spaces, 'create').mockResolvedValue({
      ok: false,
      message: 'The name is not possible',
      status: 400,
      errors: { name: ['Use another name'] },
    } as never);
    renderDialog();
    const dialog = await openDialog();
    await userEvent.click(dialog.getByRole('button', { name: 'Add the space' }));

    expect(await dialog.findByText('Use another name')).toBeInTheDocument();
    expect(dialog.getByLabelText('Name')).toHaveAccessibleDescription('Use another name');
  });

  it('asks before it loses a name that the person wrote (#1563)', async () => {
    const onClose = renderDialog();
    const dialog = await openDialog();
    await userEvent.clear(dialog.getByLabelText('Name'));
    await userEvent.type(dialog.getByLabelText('Name'), 'Field notes{Escape}');

    expect(await screen.findByRole('dialog', { name: 'Discard your text?' })).toBeInTheDocument();
    expect(onClose).not.toHaveBeenCalled();
  });

  it('selects the suggestion when the name gets the focus, so that the first letter replaces it', async () => {
    renderDialog();
    const dialog = await openDialog();
    const name = dialog.getByLabelText<HTMLInputElement>('Name');
    name.setSelectionRange(0, 0);
    act(() => name.focus());
    expect([name.selectionStart, name.selectionEnd]).toEqual([0, 'General'.length]);
  });

  it('gives each type 44 px', async () => {
    renderDialog();
    const dialog = await openDialog();
    dialog.getAllByRole('radio').forEach((radio) => expect(radio.closest('label')).toHaveClass('min-h-11'));
  });

  it('starts again with the suggestion after "Cancel"', async () => {
    renderDialog();
    const dialog = await openDialog();
    await userEvent.click(dialog.getByRole('radio', { name: /^Chat/ }));
    await userEvent.click(dialog.getByRole('button', { name: 'Cancel' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());

    const again = await openDialog();
    expect(again.getByRole('radio', { name: /^Discussion/ })).toBeChecked();
    expect(again.getByLabelText('Name')).toHaveValue('General');
  });

  it('has no accessibility problem', async () => {
    renderDialog();
    await openDialog();
    expect(
      (await axe.run(document.body, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } })).violations,
    ).toEqual([]);
  });
});

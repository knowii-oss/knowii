import { expect, it, vi } from 'vitest';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { SpaceGroup } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { SpaceGroupDialog } from './SpaceGroupDialog';

it('creates the space group with the same name after a refusal, and never with an empty name', async () => {
  const create = vi
    .spyOn(knowiiApiClient.communities.spaceGroups, 'create')
    .mockResolvedValueOnce({ ok: false, status: 400, message: 'The input is not valid', errors: { name: ['Choose another name'] } })
    .mockResolvedValue({ ok: true, message: '', data: { cuid: 'sg1', name: 'Courses' } as SpaceGroup });
  const onSaved = vi.fn();
  render(
    <AppDataProvider>
      <SpaceGroupDialog open communityCuid="c1" onClose={vi.fn()} onSaved={onSaved} />
    </AppDataProvider>,
  );
  const dialog = await screen.findByRole('dialog', { name: 'New space group' });
  const save = within(dialog).getByRole('button', { name: 'Create' });
  expect(save).toBeDisabled();
  await userEvent.type(within(dialog).getByLabelText('Name'), 'Courses');

  await userEvent.click(save);
  expect(await within(dialog).findByRole('alert')).toHaveTextContent('Choose another name');
  expect(within(dialog).getByLabelText('Name')).toHaveAccessibleDescription('Choose another name');
  expect(save).toBeEnabled();

  await userEvent.click(save);
  await waitFor(() => expect(onSaved).toHaveBeenCalledOnce());
  expect(create.mock.calls.map(([, values]) => values.name)).toEqual(['Courses', 'Courses']);
});

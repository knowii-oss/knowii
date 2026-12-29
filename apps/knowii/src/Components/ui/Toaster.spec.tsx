import { useAppData, AppDataProvider } from '@knowii/common';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { Dialog } from './Dialog';
import { Toaster } from './Toaster';

const closed = vi.fn();

function Page() {
  const { showToast } = useAppData();
  return (
    <Dialog open onClose={closed} title="New space group">
      <input aria-label="Name" defaultValue="Courses" />
      <button type="button" onClick={() => showToast({ severity: 'error', summary: 'We could not create the space group. Try again.' })}>
        Create
      </button>
    </Dialog>
  );
}

describe('a message beside an open dialog', () => {
  it('goes away with a press on its button, and the dialog stays with what the person wrote', async () => {
    const user = userEvent.setup();
    render(
      <AppDataProvider>
        <Toaster />
        <Page />
      </AppDataProvider>,
    );
    await user.click(screen.getByRole('button', { name: 'Create' }));

    await user.click(await screen.findByRole('button', { name: 'Dismiss notification' }));

    expect(screen.queryByRole('button', { name: 'Dismiss notification' })).toBeNull();
    expect(closed).not.toHaveBeenCalled();
    expect(screen.getByLabelText('Name')).toHaveValue('Courses');
  });
});

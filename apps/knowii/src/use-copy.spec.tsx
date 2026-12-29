import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { AppDataProvider } from '@knowii/common';
import { expect, it, vi } from 'vitest';
import { Toaster } from '@/Components/ui';
import { useCopyLink } from './use-copy';

function Links() {
  const copy = useCopyLink();
  return ['/one', '/two'].map((url) => (
    <button key={url} onClick={() => void copy(url)}>
      Copy {url}
    </button>
  ));
}

it('says that a link is not copied, with its address, until the same link is copied', async () => {
  const user = userEvent.setup();
  const writeText = vi.spyOn(navigator.clipboard, 'writeText').mockRejectedValueOnce(new Error('refused')).mockResolvedValue();
  render(
    <AppDataProvider>
      <Toaster />
      <Links />
    </AppDataProvider>,
  );

  await user.click(screen.getByRole('button', { name: 'Copy /one' }));
  expect(await screen.findByText('Could not copy the link')).toBeInTheDocument();
  expect(screen.getByText('/one')).toBeInTheDocument();

  await user.click(screen.getByRole('button', { name: 'Copy /two' }));
  expect(await screen.findByText('Link copied')).toBeInTheDocument();
  expect(screen.getByText('Could not copy the link')).toBeInTheDocument();

  await user.click(screen.getByRole('button', { name: 'Copy /one' }));
  await waitFor(() => expect(screen.queryByText('Could not copy the link')).toBeNull());
  expect(writeText).toHaveBeenLastCalledWith('/one');
});

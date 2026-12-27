import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { storageOf } from './storage-fixtures';
import { StorageCard } from './StorageCard';

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (name: string, params?: Record<string, string>) => `/${name}/${Object.values(params ?? {}).join('/')}`,
    writable: true,
  });
});

afterEach(() => {
  vi.restoreAllMocks();
});

const renderCard = () =>
  render(
    <AppDataProvider>
      <StorageCard community={{ cuid: 'c1', slug: 'garden' }} />
    </AppDataProvider>,
  );

describe('the card "Storage" of the settings (#1909)', () => {
  it('shows the use, and links to the page', async () => {
    const read = vi.spyOn(knowiiApiClient.communities, 'storage').mockResolvedValue({ ok: true, message: '', data: storageOf() });
    renderCard();

    expect(screen.getByRole('status')).toHaveTextContent('The storage loads');
    expect(await screen.findByText('3.0 GB')).toBeInTheDocument();
    expect(read).toHaveBeenCalledWith('c1');
    expect(screen.getByRole('region', { name: 'Storage' })).toHaveTextContent('3.0 GB of 10 GB used');
    expect(screen.queryByRole('list')).not.toBeInTheDocument();
    expect(screen.queryByText(/room for new files/)).not.toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'See the files' })).toHaveAttribute('href', '/communities.storage/garden');
  });

  it('says when there is almost no room, with the words of the page', async () => {
    vi.spyOn(knowiiApiClient.communities, 'storage').mockResolvedValue({ ok: true, message: '', data: storageOf({ state: 'full' }) });
    renderCard();

    expect(await screen.findByText('There is almost no room for new files')).toBeInTheDocument();
  });

  it('says that the storage did not load, and tries again', async () => {
    const read = vi.spyOn(knowiiApiClient.communities, 'storage').mockResolvedValueOnce({ ok: false, status: 0, message: '', errors: {} });
    renderCard();

    expect(await screen.findByRole('alert')).toHaveTextContent('The storage did not load.');
    read.mockResolvedValueOnce({ ok: true, message: '', data: storageOf() });
    await userEvent.click(screen.getByRole('button', { name: /Try again/ }));
    expect(await screen.findByText('3.0 GB')).toBeInTheDocument();
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    await waitFor(() => expect(screen.getByText('Storage')).toHaveFocus());
  });
});

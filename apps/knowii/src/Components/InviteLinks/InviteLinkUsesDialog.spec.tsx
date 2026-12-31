import { expect, it, vi } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { InviteLink } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import { InviteLinkUsesDialog } from './InviteLinkUsesDialog';
import { INVITE_LINK_WORDS } from './invite-link-words';

const pageOf = (names: string[], nextOffset: number | null) =>
  ({
    ok: true,
    message: '',
    data: {
      items: names.map((name) => ({ member: { cuid: name, name, avatar_url: null }, joined_at: '2026-12-01T10:00:00Z' })),
      pagination: { nextOffset },
    },
  }) as never;

it('goes to the first new person when the last page takes "Load more" away', async () => {
  vi.spyOn(knowiiApiClient.communities.inviteLinks, 'uses')
    .mockResolvedValueOnce(pageOf(['Ada', 'Bob'], 2))
    .mockResolvedValueOnce(pageOf(['Cleo', 'Dan'], null));
  render(<InviteLinkUsesDialog communityCuid="c1" link={{ cuid: 'l1', name: 'Friends' } as InviteLink} open onClose={vi.fn()} />);

  await userEvent.click(await screen.findByRole('button', { name: INVITE_LINK_WORDS.loadMore }));

  expect(await screen.findByText('Dan')).toBeInTheDocument();
  expect(screen.queryByRole('button', { name: INVITE_LINK_WORDS.loadMore })).toBeNull();
  await waitFor(() => expect(screen.getByText('Cleo').closest('li')).toHaveFocus());
});

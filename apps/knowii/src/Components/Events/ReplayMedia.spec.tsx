import { afterEach, describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { keepFilmPlace } from '@knowii/common';
import { stubFilm } from '@/test-utils/film';
import { ReplayMedia } from './ReplayMedia';

vi.mock('@knowii/common', async (original) => ({
  ...(await original<object>()),
  useTypedPage: () => ({ props: { auth: { user: { cuid: 'ada' } } } }),
}));

afterEach(() => {
  vi.restoreAllMocks();
  window.localStorage.clear();
});

const media = (film: string) => (
  <ReplayMedia
    ids={['c1', 's1', 'e1']}
    media={{ url: null, video: null, film: { url: `/film?film=${film}`, duration_ms: 3_720_000 } }}
    title="Weekly review"
    onChanged={vi.fn()}
  />
);

describe('ReplayMedia (#1937)', () => {
  it('gives another film its own player: it stands still, at the place of this film', async () => {
    const player = stubFilm(3720);
    keepFilmPlace('ada', 'f2', 1450, 3720);
    const { rerender } = render(media('f1'));
    await userEvent.click(screen.getByRole('button', { name: 'Play' }));
    expect(screen.getByRole('button', { name: 'Pause' })).toBeInTheDocument();
    const first = player.video();

    rerender(media('f2'));

    expect(player.video()).not.toBe(first);
    expect(player.video()).toHaveAttribute('src', '/film?film=f2');
    expect(screen.getByRole('button', { name: 'Go on at 24:10' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Pause' })).toBeNull();
  });
});

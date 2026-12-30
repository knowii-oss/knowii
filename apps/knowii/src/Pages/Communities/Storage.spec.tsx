import { beforeAll, describe, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import axe from 'axe-core';
import type { Community, CommunityStorage, StorageFile } from '@knowii/common';
import { AppDataProvider } from '@knowii/common';
import { fileOf, GB, storageOf } from '@/Components/Communities/storage-fixtures';
import CommunityStoragePage from './Storage';

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  router: { visit: vi.fn(), reload: vi.fn() },
}));

vi.mock('@/Layouts/AppLayout', () => ({
  default: ({ children }: { children: React.ReactNode }) => <main>{children}</main>,
}));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (name: string, params?: Record<string, string>) => `/${name}/${Object.values(params ?? {}).join('/')}`,
    writable: true,
  });
});

const community = { cuid: 'c1', name: 'The Note Garden', slug: 'garden', visibility: 'private' } as Community;

const renderPage = (changes: Partial<CommunityStorage> = {}) =>
  render(
    <AppDataProvider>
      <CommunityStoragePage community={community} storage={storageOf(changes)} />
    </AppDataProvider>,
  );

// The marks that keep the direction of a name do not show
const shown = (item: HTMLElement) => item.textContent?.replaceAll(/[\u2068\u2069]/g, '');
const files = () => within(screen.getByRole('region', { name: 'Largest files' })).getAllByRole('listitem');

describe('the page "Storage" (#1909)', () => {
  it('says how much is used, by kind, with no warning while there is room', async () => {
    renderPage();

    expect(screen.getByRole('heading', { level: 1, name: 'Storage' })).toBeInTheDocument();
    const use = screen.getByRole('region', { name: 'In use' });
    expect(use).toHaveTextContent('3.0 GB of 10 GB used');
    expect(
      within(use)
        .getAllByRole('listitem')
        .map((item) => item.textContent),
    ).toEqual([
      'Films of replays0 films0 KB',
      'Images in posts, comments, chats, pages and events2,814 images2.0 GB',
      'Files of courses1 file1.0 GB',
      'Images of saved articles0 articles0 KB',
    ]);
    expect(screen.queryByText(/left/)).not.toBeInTheDocument();
    expect(
      (await axe.run(document.body, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } })).violations,
    ).toEqual([]);
  });

  it('gives each kind a color of its own, the same in the bar and in the list, and in the same order (#1602)', () => {
    const kinds = storageOf().kinds.map((one) => ({ ...one, bytes: GB, files: 1 }));
    renderPage({ kinds });

    const colorOf = (element: Element | null | undefined) => element?.className.match(/bg-tag-\w+/)?.[0];
    const inBar = [...screen.getByTestId('storage-bar').children].map(colorOf);
    const lines = within(screen.getByRole('region', { name: 'In use' })).getAllByRole('listitem');
    expect(inBar).toEqual(lines.map((line) => colorOf(line.firstElementChild)));
    expect(new Set(inBar).size).toBe(4);
    expect(inBar).not.toContain(undefined);
    // A contrast theme keeps them: they join a part of the bar and its line
    const marks = [...screen.getByTestId('storage-bar').children, ...lines.map((line) => line.firstElementChild)];
    marks.forEach((mark) => expect(mark).toHaveClass('forced-color-adjust-none'));
  });

  it('says how much is left from 80 %, and what happens when it is full', () => {
    renderPage({ used_bytes: 8.5 * GB, left_bytes: 1.5 * GB, state: 'nearly_full' });

    expect(screen.getByText('1.5 GB left')).toBeInTheDocument();
    expect(
      screen.getByText('Nothing changes until the storage is full. Then nobody can add a file, and everything else goes on.'),
    ).toBeInTheDocument();
  });

  it.each([0, 5 * 1024 ** 2])('says the same thing about a full community with %i bytes left, and how to make room', (left) => {
    renderPage({ used_bytes: 10 * GB - left, left_bytes: left, state: 'full' });

    expect(screen.getByText('There is almost no room for new files')).toBeInTheDocument();
    expect(
      screen.getByText(
        /When a file finds no room, people still write, comment, learn and join as before\..*Nothing is deleted.*the largest files are below/,
      ),
    ).toBeInTheDocument();
  });

  it('says nothing about a limit when there is none', () => {
    const { container } = renderPage({ limit_bytes: null, left_bytes: null, state: null });

    expect(screen.getByRole('region', { name: 'In use' })).toHaveTextContent('3.0 GB used');
    expect(screen.queryByTestId('storage-bar')).not.toBeInTheDocument();
    expect(container).not.toHaveTextContent(/limit|left|full| of 10/i);
  });

  it('says that the personal communities of an account count together', () => {
    renderPage({ scope: 'account', community_bytes: GB, used_bytes: 10 * GB, left_bytes: 0, state: 'full' });

    expect(screen.getByText('All your personal communities count together. This one takes 1.0 GB.')).toBeInTheDocument();
    expect(screen.getByText(/When a file finds no room, you still write as before\./)).toBeInTheDocument();
  });

  it('says to the owner of a personal community what they cannot do when the storage is full', () => {
    renderPage({ scope: 'account', used_bytes: 8.5 * GB, left_bytes: 1.5 * GB, state: 'nearly_full' });

    expect(
      screen.getByText('Nothing changes until the storage is full. Then you cannot add a file, and everything else goes on.'),
    ).toBeInTheDocument();
    expect(screen.queryByText(/nobody/)).toBeNull();
  });

  it('gives each file its place, and when its room comes back', () => {
    const place = fileOf().place;
    renderPage({
      largest_files: [
        fileOf({ place: place && { ...place, others: 2 } }),
        fileOf({ place: place && { ...place, kind: 'comment', community: 'My other notes', others: 1 } }),
        fileOf({
          kind: 'course_files',
          name: 'Week 3.pdf',
          place: place && { ...place, kind: 'course', title: null, space: 'Writing course' },
        }),
        fileOf({
          kind: 'article_images',
          name: 'A commonplace book',
          place: place && { ...place, kind: 'article', title: null, space: 'Good reads' },
        }),
      ],
    });

    expect(files().map(shown)).toEqual([
      'An imageAfter one yearIntroductions, and 2 more places6.1 MB',
      'An imageA comment on "After one year"Introductions, in My other notes, and 1 more place6.1 MB',
      'Week 3.pdfWhole courseWriting course6.1 MB',
      'A commonplace bookThe images of the articleOpen the articleGood reads6.1 MB',
    ]);
    expect(within(files()[0] as HTMLElement).getByRole('link')).toHaveAttribute('href', '/posts/after-one-year');
    expect(
      screen.getByText(
        /The room of a film, a course file or an article is back at once\. The room of an image is back in the next night, once the image is 7 days old\./,
      ),
    ).toBeInTheDocument();
  });

  it('gives an image of a private conversation its size only, and an unused one the night in which it goes', () => {
    renderPage({
      largest_files: [fileOf({ place: null, is_private: true }), fileOf({ place: null, goes_on: '2027-01-02T03:30:00.000000Z' })],
    });

    expect(files().map(shown)).toEqual([
      'An image in a private conversationOnly the people of the conversation see it6.1 MB',
      expect.stringMatching(/^An image that nothing showsIt goes by itself in the night of [12] January6\.1 MB$/),
    ]);
    expect(within(screen.getByRole('region', { name: 'Largest files' })).queryByRole('link')).not.toBeInTheDocument();
  });

  it('gives the film of a replay the event as its place', () => {
    const place = {
      kind: 'event' as const,
      title: 'Winter review',
      space: 'Meetings',
      community: null,
      url: '/events/winter-review',
      others: 0,
    };
    renderPage({ largest_files: [fileOf({ kind: 'replays', place }), fileOf({ kind: 'replays', place: null, is_private: true })] });

    expect(files().map(shown)).toEqual([
      'The film of a replayWinter reviewMeetings6.1 MB',
      'The film of a replayOnly the people who can open its event see it6.1 MB',
    ]);
    expect(within(files()[0] as HTMLElement).getByRole('link')).toHaveAttribute('href', '/events/winter-review');
  });

  it('gives each name and each title its own direction', () => {
    const place = {
      ...(fileOf().place as NonNullable<StorageFile['place']>),
      title: 'סיור בגן',
      space: 'الحديقة',
      community: 'דוד',
      kind: 'comment' as const,
    };
    renderPage({ largest_files: [fileOf({ kind: 'course_files', name: 'מפה', place })] });

    expect(screen.getByText('מפה')).toHaveAttribute('dir', 'auto');
    expect(files()[0]).toHaveTextContent('A comment on "\u2068סיור בגן\u2069"');
    expect(files()[0]).toHaveTextContent('\u2068الحديقة\u2069, in \u2068דוד\u2069');
  });

  it('says that there is no file yet', () => {
    renderPage({ used_bytes: 0, largest_files: [] });

    expect(screen.getByText('No files yet')).toBeInTheDocument();
    expect(screen.queryByText(/The room of/)).not.toBeInTheDocument();
  });
});

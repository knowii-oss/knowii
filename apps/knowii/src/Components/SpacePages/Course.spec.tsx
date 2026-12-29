import { beforeAll, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { Community, Page, Space } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { VideoPlayer } from '@/Components/Video/VideoPlayer';
import { PageEditor } from './PageEditor';
import { PageList } from './PageList';

vi.mock('@inertiajs/react', () => ({
  // Nobody is signed in: the editors keep no text in the browser (#1622)
  usePage: () => ({ props: { auth: { user: null } } }),
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  router: { reload: vi.fn(), visit: vi.fn() },
}));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (_name: string, params: Record<string, string>) => `/lesson/${params['pageSlug']}`,
    writable: true,
    configurable: true,
  });
});

const now = new Date();
const community = { cuid: 'c1', slug: 'tests', name: 'Tests' } as Community;
const course = { cuid: 's1', slug: 'osc', name: 'Obsidian Starter Course', type: 'course' } as Space;
const youtube = {
  provider: 'youtube' as const,
  id: 'dQw4w9WgXcQ',
  url: 'https://youtu.be/dQw4w9WgXcQ',
  embed_url: 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ',
};
const row = (cuid: string, title: string, kind: 'page' | 'section', video = false): Page => ({
  cuid,
  kind,
  title,
  slug: cuid,
  position: 0,
  video: video ? youtube : null,
  created_at: now,
  updated_at: now,
});

describe('Course spaces (#1188)', () => {
  it('shows the outline: sections as headings, lessons numbered without them, the videos, and "Start the course"', () => {
    render(
      <AppDataProvider>
        <PageList
          community={community}
          space={course}
          canManagePages={false}
          pages={[
            row('s-a', 'Getting started', 'section'),
            row('install', 'Install Obsidian', 'page', true),
            row('s-b', 'Linking', 'section'),
            row('links', 'Links', 'page'),
          ]}
        />
      </AppDataProvider>,
    );

    expect(screen.getByText('2 lessons')).toBeInTheDocument();
    expect(screen.getAllByRole('heading', { level: 2 }).map((heading) => heading.textContent)).toEqual(['Getting started', 'Linking']);
    const links = screen.getByRole('link', { name: 'Links' }).closest('li');
    expect(links).toHaveTextContent('2.');
    expect(
      within(screen.getByRole('link', { name: 'Install Obsidian' }).closest('li') as HTMLElement).getByText('Video'),
    ).toBeInTheDocument();
    expect(screen.getByRole('link', { name: /Start the course/ })).toHaveAttribute('href', '/lesson/install');
    expect(screen.queryByRole('button', { name: /Add a lesson/ })).toBeNull();
  });

  it('loads the video player only when the member presses Play', async () => {
    render(<VideoPlayer video={youtube} title="Install Obsidian" />);

    expect(document.querySelector('iframe')).toBeNull();
    expect(screen.getByText('The YouTube player loads when you press Play.')).toBeInTheDocument();

    await userEvent.click(screen.getByRole('button', { name: 'Play the video: Install Obsidian' }));

    const player = screen.getByTitle('Video: Install Obsidian');
    expect(player).toHaveAttribute('src', 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?autoplay=1');
    // One attribute says it: a browser warns when the frame has "allowfullscreen" too
    expect(player.getAttribute('allow')).toContain('fullscreen');
    expect(player).not.toHaveAttribute('allowfullscreen');
    expect(player).toHaveAttribute('referrerpolicy', 'strict-origin-when-cross-origin');
  });

  it('does not ask the Vimeo player to start on its own (some browsers refuse it)', async () => {
    const vimeo = {
      provider: 'vimeo' as const,
      id: '76979871',
      url: 'https://vimeo.com/76979871',
      embed_url: 'https://player.vimeo.com/video/76979871?dnt=1',
    };
    render(<VideoPlayer video={vimeo} title="Links" />);

    await userEvent.click(screen.getByRole('button', { name: 'Play the video: Links' }));

    expect(screen.getByTitle('Video: Links')).toHaveAttribute('src', 'https://player.vimeo.com/video/76979871?dnt=1');
  });

  it('asks a lesson for a YouTube or Vimeo address, and a section for a title only', async () => {
    const create = vi
      .spyOn(knowiiApiClient.communities.pages, 'create')
      .mockResolvedValue({ ok: true, message: '', data: row('new', 'Part one', 'section') });
    const { rerender } = render(
      <AppDataProvider>
        <PageEditor
          readers={null}
          open
          communityCuid="c1"
          spaceCuid="s1"
          spaceName="OSC"
          mode="lesson"
          onClose={vi.fn()}
          onSaved={vi.fn()}
        />
      </AppDataProvider>,
    );

    await userEvent.type(screen.getByLabelText('Video (optional)'), 'https://example.com/video.mp4');
    expect(await screen.findByText('Use the address of a YouTube or Vimeo video')).toBeInTheDocument();

    rerender(
      <AppDataProvider>
        <PageEditor
          readers={null}
          open
          communityCuid="c1"
          spaceCuid="s1"
          spaceName="OSC"
          mode="section"
          onClose={vi.fn()}
          onSaved={vi.fn()}
        />
      </AppDataProvider>,
    );
    const dialog = screen.getByRole('dialog', { name: 'New section in OSC' });
    expect(within(dialog).queryByLabelText('Text')).toBeNull();
    await userEvent.clear(within(dialog).getByLabelText('Title'));
    await userEvent.type(within(dialog).getByLabelText('Title'), 'Part one');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Create' }));

    await waitFor(() => expect(create).toHaveBeenCalledWith('c1', 's1', { kind: 'section', title: 'Part one' }));
  });

  it('shows the progress of the member: checks, the count and "Continue" to the first lesson not done (#1304)', () => {
    render(
      <AppDataProvider>
        <PageList
          community={community}
          space={course}
          canManagePages={false}
          pages={[row('s-a', 'Getting started', 'section'), row('install', 'Install Obsidian', 'page'), row('links', 'Links', 'page')]}
          progress={{ total: 2, completed: 1, completed_lessons: ['install'], next_lesson: 'links' }}
        />
      </AppDataProvider>,
    );

    expect(screen.getByText('2 lessons · 1 of 2 done')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: /Continue/ })).toHaveAttribute('href', '/lesson/links');
    expect(screen.queryByRole('link', { name: /Start the course/ })).toBeNull();
    expect(screen.getByRole('link', { name: /^Install Obsidian\s*\(done\)$/ })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: /^Links\s*\(not done\)$/ })).toBeInTheDocument();
  });

  it('offers "Review the course" when every lesson is done, and no marks without a progress (#1304)', () => {
    const pages = [row('install', 'Install Obsidian', 'page')];
    const { unmount } = render(
      <AppDataProvider>
        <PageList
          community={community}
          space={course}
          canManagePages={false}
          pages={pages}
          progress={{ total: 1, completed: 1, completed_lessons: ['install'], next_lesson: null }}
        />
      </AppDataProvider>,
    );
    expect(screen.getByRole('link', { name: /Review the course/ })).toHaveAttribute('href', '/lesson/install');
    unmount();

    render(
      <AppDataProvider>
        <PageList community={community} space={course} canManagePages={false} pages={pages} progress={null} />
      </AppDataProvider>,
    );
    expect(screen.getByRole('link', { name: /Start the course/ })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Install Obsidian' })).toBeInTheDocument();
    expect(screen.queryByText(/done/)).toBeNull();
  });
});

describe('the lesson editor asks before it loses the text (#1563)', () => {
  function renderLessonEditor(onClose: () => void) {
    render(
      <AppDataProvider>
        <PageEditor
          readers={null}
          open
          communityCuid="c1"
          spaceCuid="s1"
          spaceName="OSC"
          mode="lesson"
          onClose={onClose}
          onSaved={vi.fn()}
        />
      </AppDataProvider>,
    );
    return screen.getByRole('dialog', { name: 'New lesson in OSC' });
  }

  it('asks on "Cancel" after the manager typed', async () => {
    const onClose = vi.fn();
    const dialog = renderLessonEditor(onClose);
    await userEvent.type(within(dialog).getByLabelText('Title'), 'Install Obsidian');

    await userEvent.click(within(dialog).getByRole('button', { name: 'Cancel' }));

    expect(await screen.findByRole('dialog', { name: 'Discard your text?' })).toBeInTheDocument();
    expect(onClose).not.toHaveBeenCalled();
  });

  it('closes at once on Escape when nothing was typed', async () => {
    const onClose = vi.fn();
    renderLessonEditor(onClose);

    await userEvent.keyboard('{Escape}');

    expect(onClose).toHaveBeenCalledOnce();
    expect(screen.queryByRole('dialog', { name: 'Discard your text?' })).not.toBeInTheDocument();
  });
});

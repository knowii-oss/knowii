import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { ApiResult, Community, FreePreview } from '@knowii/common';
import { AppDataProvider, freePreviewSchema, knowiiApiClient } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import FreePreviewPage from './Preview';

/*
 * A free lesson, for a member who does not read its space (#1881, design 9.4)
 */
const shell = vi.hoisted(() => ({ active: undefined as string | undefined, breadcrumb: [] as { label: string; href?: string }[] }));

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  router: { reload: vi.fn(), visit: vi.fn(), on: vi.fn() },
  usePage: () => ({ props: { auth: { user: { cuid: 'u1' } } }, url: '/' }),
}));
vi.mock('@/Layouts/AppLayout', () => ({
  default: ({ children, breadcrumbItems }: { children: React.ReactNode; breadcrumbItems: { label: string; href?: string }[] }) => {
    shell.breadcrumb = breadcrumbItems.map(({ label, href }) => (href === undefined ? { label } : { label, href }));
    return <main>{children}</main>;
  },
}));
vi.mock('@/Components/Spaces/CommunityShell', () => ({
  CommunityShell: ({ children, activeSpaceCuid }: { children: React.ReactNode; activeSpaceCuid?: string }) => {
    shell.active = activeSpaceCuid;
    return <div>{children}</div>;
  },
}));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (name: string, params?: Record<string, string>) => `/${name}${params ? `/${Object.values(params).join('/')}` : ''}`,
    writable: true,
  });
});

beforeEach(() => {
  vi.restoreAllMocks();
});

const community = { cuid: 'c1', name: 'Writers Club', slug: 'writers', visibility: 'private' } as Community;
const lesson = freePreviewSchema.parse({
  cuid: 'p1',
  slug: 'what-a-text-is-for',
  title: 'What a text is for',
  type: 'lesson',
  body_html: '<p>One reader.</p>',
  video: null,
  author: { cuid: 'u2', name: 'Ada', username: 'ada', avatar_url: null },
  created_at: '2026-12-01T10:00:00Z',
  updated_at: '2026-12-02T10:00:00Z',
  materials: [
    {
      cuid: 'm1',
      kind: 'file',
      title: 'Three lines',
      url: null,
      file_name: 'three-lines.pdf',
      mime_type: 'application/pdf',
      size_bytes: 2048,
      download_path: '/api/v1/communities/c1/free-previews/p1/materials/m1/download',
    },
    {
      cuid: 'm2',
      kind: 'link',
      title: 'A letter',
      url: 'https://example.com/letter',
      file_name: null,
      mime_type: null,
      size_bytes: null,
      download_path: null,
    },
  ],
  has_quiz: false,
  done: false,
  space: { cuid: 's1', name: 'Writing course', slug: 'writing', emoji: '✍️', type: 'course', space_group_cuid: 'g1', locked: true },
});
const hidden: FreePreview['space'] = { name: 'Writing course', slug: 'writing', type: 'course', locked: false };

function renderPage(more: Partial<FreePreview> = {}) {
  const { materials, has_quiz, done, space, ...page } = { ...lesson, ...more };
  return render(
    <AppDataProvider>
      <Toaster />
      <FreePreviewPage
        community={community}
        spaceGroups={[]}
        {...{ page, materials, done, space }}
        hasQuiz={has_quiz}
        program={null}
        inProgram={null}
      />
    </AppDataProvider>,
  );
}

const refused = (status: number, message: string) => ({ ok: false, status, message, errors: {} }) as ApiResult<never>;

describe('The page of a free lesson', () => {
  it('shows the lesson, its files and the way to get access', async () => {
    const { container } = renderPage();

    expect(screen.getByRole('heading', { level: 1, name: 'What a text is for' })).toBeTruthy();
    expect(screen.getByText('Free preview').closest('p')?.textContent).toBe('Free previewLesson');
    expect(screen.getByText('One reader.')).toBeTruthy();
    const materials = within(screen.getByRole('region', { name: 'Materials' }));
    expect(materials.getByRole('link', { name: /^Three lines ?\(download\)$/ }).getAttribute('href')).toBe(
      lesson.materials[0]?.download_path,
    );
    expect(materials.getByRole('link', { name: /^A letter ?\(opens in a new tab\)$/ }).getAttribute('href')).toBe(
      'https://example.com/letter',
    );
    expect(screen.getByText(/This is a free lesson of/).textContent).toContain('Writing course');
    expect(screen.getByRole('link', { name: 'How to get access' }).getAttribute('href')).toBe('/spaces.show/writers/writing');
    expect(shell.active).toBe('s1');
    expect((await axe.run(container, { rules: { region: { enabled: false } } })).violations).toEqual([]);
  });

  it('names a hidden space without a link to it', () => {
    renderPage({ space: hidden, materials: [] });

    expect(shell.breadcrumb.map((item) => item.label)).toEqual(['Writers Club', 'Writing course', 'What a text is for']);
    expect(shell.breadcrumb[1]?.href).toBeUndefined();
    expect(shell.active).toBeUndefined();
    expect(screen.getByRole('link', { name: 'Ask the team' }).getAttribute('href')).toBe('/communities.about/writers');
    expect(screen.queryByRole('region', { name: 'Materials' })).toBeNull();
  });

  it('marks the lesson as done and takes the mark back, with the same button', async () => {
    const markDone = vi
      .spyOn(knowiiApiClient.communities.freePreviews, 'markDone')
      .mockResolvedValue({ ok: true, data: { done: true } } as never);
    const takeBack = vi
      .spyOn(knowiiApiClient.communities.freePreviews, 'takeMarkBack')
      .mockResolvedValue({ ok: true, data: undefined } as never);
    renderPage();
    const button = screen.getByRole('button', { name: 'Mark as done' });

    await userEvent.click(button);
    expect(markDone).toHaveBeenCalledWith('c1', 'p1');
    expect(screen.getByRole('status').textContent).toBe('Lesson done');
    expect(screen.getByRole('button', { name: 'Undo' })).toBe(button);
    expect(document.activeElement).toBe(button);

    await userEvent.click(button);
    expect(takeBack).toHaveBeenCalledWith('c1', 'p1');
    expect(screen.getByRole('button', { name: 'Mark as done' })).toBe(button);
  });

  it('says that the lesson is not free any more, and gives each other message of the server', async () => {
    const markDone = vi.spyOn(knowiiApiClient.communities.freePreviews, 'markDone').mockResolvedValueOnce(refused(404, 'Not found'));
    renderPage();
    await userEvent.click(screen.getByRole('button', { name: 'Mark as done' }));
    expect(await screen.findByText('This lesson is not free any more.')).toBeTruthy();

    markDone.mockResolvedValueOnce(refused(429, 'Too many requests'));
    await userEvent.click(screen.getByRole('button', { name: 'Mark as done' }));
    expect(await screen.findByText('Too many requests')).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Mark as done' })).toBeTruthy();
  });

  it('a page has no mark of its own', () => {
    renderPage({ type: 'page', space: { ...hidden, type: 'pages' } });
    expect(screen.queryByRole('button', { name: 'Mark as done' })).toBeNull();
    expect(screen.getByText(/This is a free page of/)).toBeTruthy();
  });
});

import { beforeAll, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { CommunityResource } from '@knowii/common';
import { AppDataProvider } from '@knowii/common';
import { ResourceDetails } from './ResourceDetails';

vi.mock('@inertiajs/react', () => ({
  Link: ({
    children,
    href,
    preserveState: _preserveState,
    ...props
  }: {
    children: React.ReactNode;
    href: string;
    preserveState?: boolean;
  }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
}));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (_name: string, params: Record<string, string>) => `/community/${params['communitySlug']}/member/${params['username']}`,
    writable: true,
  });
});

function resource(
  overrides: Partial<CommunityResource['resource']> = {},
  curator: CommunityResource['curator'] = { cuid: 'u', name: 'Ada', username: 'ada', can_open: true },
) {
  return {
    cuid: 'r',
    name: 'Smart notes',
    slug: 'smart-notes',
    description: 'Read it before your first note.',
    curator,
    created_at: new Date().toISOString(),
    level: 'beginner',
    type: 'article',
    capture_status: 'captured',
    capture: { markdown: null, word_count: 1200, reading_time: 6, source: 'server', captured_at: new Date().toISOString() },
    resource: {
      name: 'How to Take Smart Notes - Example',
      description: 'A guide.',
      url: 'https://www.example.com/smart',
      keywords: ['zettelkasten', 'notes'],
      published_at: null,
      cover_image_thumbnail_url: '/storage/resources/r/cover.webp',
      cover_image_alt: 'A notebook',
      favicon_url: null,
      ...overrides,
    },
  } as unknown as CommunityResource;
}

function renderDetails(item: CommunityResource, onCaptureAgain?: () => void) {
  return render(
    <AppDataProvider>
      <ResourceDetails communitySlug="tests" resource={item} shareUrl="https://knowii.test/r" onCaptureAgain={onCaptureAgain} />
    </AppDataProvider>,
  );
}

describe('ResourceDetails', () => {
  it('shows the community name, the page title, the metadata and who added it (#1133)', () => {
    renderDetails(resource());

    // A long word wraps at 360 px
    expect(screen.getByRole('heading', { level: 1, name: 'Smart notes' })).toHaveClass('min-w-0', 'wrap-anywhere');
    expect(screen.getByText('How to Take Smart Notes - Example')).toBeInTheDocument();
    expect(screen.getByText('example.com')).toBeInTheDocument();
    // The facts on one line, in words, without a box and without an icon (#1602)
    const facts = screen.getByText('6 min read').closest('[data-slot="meta-line"]');
    expect(facts).toHaveTextContent(/^Beginner · Article · 6 min read$/);
    expect(facts?.querySelector('svg, [class*="border"]')).toBeNull();
    expect(screen.getByRole('img', { name: 'A notebook' })).toHaveAttribute('src', '/storage/resources/r/cover.webp');
    expect(screen.getByRole('list', { name: 'Keywords' })).toHaveTextContent('zettelkasten');
    expect(screen.getByRole('link', { name: 'Ada' })).toHaveAttribute('href', '/community/tests/member/ada');
    expect(document.querySelector('[data-slot="member-identity"]')).toHaveTextContent(/^AAdaadded .+ ago$/);
    expect(screen.getByRole('link', { name: 'Open the article' })).toHaveAttribute('href', 'https://www.example.com/smart');
  });

  it('keeps its buttons inside the page with large text on a phone', () => {
    renderDetails({ ...resource(), capture_status: 'captured' } as CommunityResource, vi.fn());
    const buttons = [
      screen.getByRole('link', { name: 'Open the article' }),
      screen.getByRole('button', { name: 'Copy the link' }),
      screen.getByRole('button', { name: 'Save a new copy of the page' }),
    ];
    cleanup();
    renderDetails({ ...resource(), capture_status: 'skipped', capture: null } as CommunityResource, vi.fn());
    buttons.push(screen.getByRole('button', { name: 'Save a copy of the page' }));
    cleanup();
    renderDetails({ ...resource(), capture_status: 'failed', capture: null } as CommunityResource, vi.fn());
    buttons.push(screen.getByRole('button', { name: 'Save a copy of the page' }));
    expect(buttons).toHaveLength(5);
    for (const button of buttons) {
      expect(button).toHaveClass('max-w-full', 'whitespace-normal');
    }
  });

  it('copies the link of the page (#1133)', async () => {
    const user = userEvent.setup();
    const writeText = vi.spyOn(navigator.clipboard, 'writeText').mockResolvedValue();
    renderDetails(resource());

    await user.click(screen.getByRole('button', { name: 'Copy the link' }));

    expect(writeText).toHaveBeenCalledWith('https://knowii.test/r');
  });

  it('never links to a non-web address and handles a deleted curator', () => {
    renderDetails(resource({ url: 'ftp://example.com/file' }, null));

    expect(screen.queryByRole('link', { name: 'Open the article' })).not.toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Ada' })).not.toBeInTheDocument();
    expect(screen.getByText('Deleted member')).toBeInTheDocument();
  });

  it('writes the name of a curator who left the community as text (#1586)', () => {
    renderDetails(resource({}, { cuid: 'u', name: 'Ada', username: 'ada', can_open: false }));

    expect(screen.getByText('Ada')).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Ada' })).toBeNull();
  });

  it('shows a failed capture with its reason, and "Save a copy of the page" to the members who may (ADR 0018)', async () => {
    const onCaptureAgain = vi.fn();
    renderDetails(
      { ...resource(), capture_status: 'failed', capture_failure_reason: 'The page does not exist any more' } as CommunityResource,
      onCaptureAgain,
    );

    expect(screen.getByRole('heading', { name: 'Could not save a copy of the page' })).toBeInTheDocument();
    expect(screen.getByText('The page does not exist any more')).toBeInTheDocument();

    await userEvent.click(screen.getByRole('button', { name: 'Save a copy of the page' }));
    expect(onCaptureAgain).toHaveBeenCalledOnce();
  });

  it('hides "Save a copy of the page" from the other members, and shows a running capture', () => {
    renderDetails({ ...resource(), capture_status: 'failed', capture_failure_reason: null } as CommunityResource);
    expect(screen.queryByRole('button', { name: /copy of the page/ })).toBeNull();
  });

  it('says that Knowii did not open a link kept without capture, and offers "Save a copy of the page" (#1294)', async () => {
    const onCaptureAgain = vi.fn();
    renderDetails({ ...resource(), capture_status: 'skipped', capture: null } as CommunityResource, onCaptureAgain);

    expect(screen.getByText('Knowii did not open this page. The member who added it kept only the link.')).toBeInTheDocument();
    expect(screen.queryByRole('heading', { name: 'From the page' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Save a new copy of the page' })).toBeNull();

    await userEvent.click(screen.getByRole('button', { name: 'Save a copy of the page' }));
    expect(onCaptureAgain).toHaveBeenCalledOnce();
  });

  it('offers a new copy of a page that has one (#1247)', async () => {
    const onCaptureAgain = vi.fn();
    renderDetails({ ...resource(), capture_status: 'captured' } as CommunityResource, onCaptureAgain);

    await userEvent.click(screen.getByRole('button', { name: 'Save a new copy of the page' }));
    expect(onCaptureAgain).toHaveBeenCalledOnce();
  });

  it('shows a capture that runs', () => {
    renderDetails({ ...resource(), capture_status: 'capturing', capture: null } as CommunityResource);
    expect(screen.getByText('Saving a copy of the page…')).toBeInTheDocument();
  });

  it('names each type of the fixed list (#1246)', () => {
    for (const [type, name] of [
      ['video', 'Video'],
      ['audio', 'Audio or podcast'],
      ['paper', 'Paper'],
      ['tool', 'Tool or website'],
    ] as const) {
      const { unmount } = render(
        <AppDataProvider>
          <ResourceDetails communitySlug="tests" resource={{ ...resource(), type } as CommunityResource} shareUrl="https://knowii.test/r" />
        </AppDataProvider>,
      );
      expect(screen.getByText('6 min read').parentElement).toHaveTextContent(`Beginner · ${name} · 6 min read`);
      unmount();
    }
  });

  it('shows the level, and nothing for a resource without a level (#1592)', () => {
    const { container, unmount } = render(
      <AppDataProvider>
        <ResourceDetails communitySlug="tests" resource={resource()} shareUrl="https://knowii.test/r" />
      </AppDataProvider>,
    );
    expect(container).toHaveTextContent('Beginner');
    unmount();

    const { container: withoutLevel } = render(
      <AppDataProvider>
        <ResourceDetails
          communitySlug="tests"
          resource={{ ...resource(), level: 'unknown' } as CommunityResource}
          shareUrl="https://knowii.test/r"
        />
      </AppDataProvider>,
    );
    expect(withoutLevel).not.toHaveTextContent(/Unknown|❓/);
  });

  it('has the program under the title, and both before the picture on a phone only (#1865)', () => {
    const show = (program?: string) => (
      <AppDataProvider>
        <ResourceDetails communitySlug="tests" resource={resource()} shareUrl="https://knowii.test/r" program={program} />
      </AppDataProvider>
    );
    const { rerender } = render(show());
    const header = () => screen.getByRole('heading', { level: 1 }).closest('header');
    expect(header()).not.toHaveClass('max-md:order-first');

    rerender(show('Step 4 of 8'));
    expect(header()).toHaveClass('max-md:order-first');
    expect(header()?.nextElementSibling).toBe(screen.getByText('Step 4 of 8'));
    expect(screen.getByText('Step 4 of 8')).toHaveClass('max-md:order-first');
    expect(screen.getByRole('img', { name: 'A notebook' })).not.toHaveClass('max-md:order-first');
  });
});

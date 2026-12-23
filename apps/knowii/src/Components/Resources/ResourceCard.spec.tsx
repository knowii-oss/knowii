import { describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import type { CommunityResource } from '@knowii/common';
import { ResourceCard } from './ResourceCard';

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

function resource(images: { cover?: string | null; favicon?: string | null }, url = 'https://example.com/a'): CommunityResource {
  return {
    cuid: 'a',
    name: 'Smart notes',
    slug: 'a',
    description: 'Why it matters',
    level: 'beginner',
    resource: {
      name: 'Generic title',
      url,
      description: '',
      cover_image_thumbnail_url: images.cover ?? null,
      favicon_url: images.favicon ?? null,
    },
  } as unknown as CommunityResource;
}

describe('ResourceCard', () => {
  it('shows the stored cover as a decorative image, and no icon of the site (#1063, #1592)', () => {
    const { container } = render(
      <ResourceCard
        resource={resource({ cover: '/storage/resources/r/cover.webp', favicon: '/storage/resources/r/favicon.webp' })}
        href="/r"
      />,
    );

    const images = Array.from(container.querySelectorAll('img'));
    expect(images.map((image) => image.getAttribute('src'))).toEqual(['/storage/resources/r/cover.webp']);
    expect(images.every((image) => image.getAttribute('alt') === '')).toBe(true);
    expect(screen.getByRole('link', { name: /^Smart notes Why it matters Beginner$/ })).toHaveAttribute('href', '/r');
    // A long word wraps at 360 px
    expect(screen.getByText('Smart notes')).toHaveClass('min-w-0', 'wrap-anywhere');
  });

  it('works without images and never links to a non-web address', () => {
    const { container } = render(<ResourceCard resource={resource({}, 'ftp://example.com/file')} href="/r" />);

    expect(container.querySelectorAll('img')).toHaveLength(0);
    expect(screen.queryByRole('link', { name: /new tab/ })).not.toBeInTheDocument();
  });

  const card = (fields: Partial<CommunityResource>) =>
    render(<ResourceCard resource={{ ...resource({}), ...fields } as CommunityResource} href="/r" />);

  it('shows the level and the type in one line, and only the icon of the type before the title (#1592)', () => {
    card({ type: 'article' });

    expect(screen.getByText('Beginner · Article')).toBeInTheDocument();
    // The type is said once: the icon is decorative here
    expect(screen.getByRole('link', { name: /^Smart notes Why it matters Beginner · Article$/ })).toBeInTheDocument();
    expect(screen.getByRole('heading', { level: 3 }).querySelectorAll('svg')).toHaveLength(1);
    expect(screen.queryByText('🌱')).toBeNull();
  });

  it('says nothing for a resource without a level (#1592)', () => {
    const { container } = card({ level: 'unknown', type: 'video' });

    expect(screen.getByText('Video', { selector: 'p' })).toBeInTheDocument();
    expect(container).not.toHaveTextContent(/Unknown|❓|·/);
  });

  it('leaves no empty line without a level and with a type that this version does not know (#1592)', () => {
    const { container } = card({ level: 'unknown', type: 'podcast' as CommunityResource['type'] });

    // The description only
    expect(Array.from(container.querySelectorAll('p')).map((line) => line.textContent)).toEqual(['Why it matters']);
  });

  it('says when a copy is being saved or failed, and nothing for a link without a copy (#1592)', () => {
    const { container, unmount } = card({ type: 'article', capture_status: 'skipped' });
    expect(container).not.toHaveTextContent('Link only');
    unmount();

    card({ type: 'article', capture_status: 'failed' });
    expect(screen.getByRole('status')).toHaveTextContent('Could not save a copy of the page');
  });
});

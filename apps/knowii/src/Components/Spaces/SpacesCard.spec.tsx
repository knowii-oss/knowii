import { beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import axe from 'axe-core';
import type { Community } from '@knowii/common';
import { lockedSpaceFixture, spaceFixture } from '@/test-utils/spaces';
import { SpacesCard } from './SpacesCard';

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, className }: { children: React.ReactNode; href: string; className?: string }) => (
    <a href={href} className={className}>
      {children}
    </a>
  ),
}));

const community = { cuid: 'c1', slug: 'garden', name: 'Garden Club' } as Community;

describe('SpacesCard (#1575)', () => {
  beforeEach(() => {
    Object.defineProperty(globalThis, 'route', {
      value: (name: string, params: Record<string, string>) => `/${name}/${Object.values(params).join('/')}`,
      writable: true,
      configurable: true,
    });
  });

  it('links to the spaces in the order of the navigation, with what each one is', async () => {
    render(
      <SpacesCard
        community={community}
        spaces={[spaceFixture('general', { name: 'General', emoji: '🌱' }), spaceFixture('guides', { name: 'Guides', type: 'pages' })]}
      />,
    );

    const links = screen.getAllByRole('link');
    expect(links.map((link) => link.getAttribute('href'))).toEqual(['/spaces.show/garden/general', '/spaces.show/garden/guides']);
    expect(links[0]).toHaveTextContent('🌱GeneralPosts with comments and reactions');
    expect(links[1]).toHaveTextContent('📄GuidesGuides and notes, in a fixed order');
    links.forEach((link) => expect(link).toHaveClass('min-h-11'));
    expect((await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
  });

  it('says that a space is locked, and links to its lock page', () => {
    render(<SpacesCard community={community} spaces={[lockedSpaceFixture('patrons', { name: 'Patrons', type: 'link' })]} />);

    const link = screen.getByRole('link', { name: 'Patrons, locked' });
    expect(link).toHaveAttribute('href', '/spaces.show/garden/patrons');
    // Not "opens a page outside Knowii": a locked space opens its lock page
    expect(link).not.toHaveTextContent(/outside Knowii/);
  });

  it('opens a link space outside Knowii, in a new tab', () => {
    render(
      <SpacesCard community={community} spaces={[spaceFixture('shop', { name: 'Shop', type: 'link', url: 'https://example.com/shop' })]} />,
    );

    const link = screen.getByRole('link', { name: /^Shop/ });
    expect(link).toHaveAttribute('href', 'https://example.com/shop');
    expect(link).toHaveAttribute('target', '_blank');
    expect(link).toHaveAttribute('rel', 'noreferrer');
    expect(link).toHaveTextContent('(opens in a new tab)');
  });

  it('opens the page of a link space whose address is no web address: that page explains it', () => {
    const url = ['javascript', 'alert(1)'].join(':');
    render(<SpacesCard community={community} spaces={[spaceFixture('shop', { name: 'Shop', type: 'link', url })]} />);
    expect(screen.getByRole('link', { name: /^Shop/ })).toHaveAttribute('href', '/spaces.show/garden/shop');
  });

  it('shows eight spaces, and says where the others are', () => {
    const spaces = Array.from({ length: 10 }, (_, at) => spaceFixture(`s${at}`));
    const { rerender } = render(<SpacesCard community={community} spaces={spaces.slice(0, 8)} />);
    expect(screen.getAllByRole('link')).toHaveLength(8);
    expect(screen.queryByText(/list of spaces/)).toBeNull();

    rerender(<SpacesCard community={community} spaces={spaces} />);
    expect(screen.getAllByRole('link')).toHaveLength(8);
    expect(screen.getByText('The list of spaces shows all 10.')).toBeInTheDocument();
  });
});

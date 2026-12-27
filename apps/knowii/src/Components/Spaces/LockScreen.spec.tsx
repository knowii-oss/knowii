import { beforeAll, describe, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import axe from 'axe-core';
import type { SpaceLockScreen } from '@knowii/common';
import { LockScreen } from './LockScreen';

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
}));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (name: string, params?: Record<string, string>) => `/${name}${params ? `/${Object.values(params).join('/')}` : ''}`,
    writable: true,
  });
});

const AXE_OPTIONS = { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } };

const space: SpaceLockScreen['space'] = {
  cuid: 's1',
  name: 'Advanced course',
  slug: 'advanced-course',
  emoji: '',
  type: 'course',
  space_group_cuid: 'g1',
  locked: true,
};

const full: SpaceLockScreen = {
  space,
  title: 'Join the advanced course',
  body_html: '<p>Six <strong>weeks</strong> of practice.</p>',
  image: {
    url: '/storage/uploads/offer.jpg',
    width: 1200,
    height: 600,
    srcset: '/storage/uploads/offer-640.jpg 640w',
    sizes: '(min-width: 48rem) 48rem, 100vw',
    alt: 'Three members at work',
  },
  ways_in: [
    { name: 'Buy the course', text: 'Lifetime access', url: 'https://shop.example.com/course' },
    { name: 'Join the yearly plan', text: '', url: 'http://example.com/yearly' },
    { name: 'Write to us', text: 'We answer in a day', url: 'mailto:team@example.com' },
  ],
};

const empty: SpaceLockScreen = { space, title: 'Advanced course', body_html: '', image: null, ways_in: [] };

describe('The lock screen (#1421, design 6.2)', () => {
  it('a full lock screen: the outline, the lock line, the image, the text and the ways in', async () => {
    const { container } = render(
      <main>
        <LockScreen lockScreen={full} communitySlug="atlas" />
      </main>,
    );

    // One h1 (the title), one h2 ("Ways in")
    expect(screen.getByRole('heading', { level: 1, name: 'Join the advanced course' })).toBeInTheDocument();
    expect(screen.getAllByRole('heading', { level: 2 }).map((heading) => heading.textContent)).toEqual(['Ways in']);
    expect(screen.getAllByRole('heading')).toHaveLength(2);
    // The title differs from the name: the line of the space, with the emoji of its type
    expect(screen.getByText('Advanced course')).toBeInTheDocument();
    expect(screen.getByText('🎓')).toHaveAttribute('aria-hidden', 'true');
    // The lock is said in words, the icon is skipped
    expect(screen.getByText('Locked: you do not have access to this space.')).toBeInTheDocument();
    expect(screen.getByText('Locked: you do not have access to this space.').querySelector('svg')).toHaveAttribute('aria-hidden', 'true');

    const image = screen.getByRole('img', { name: 'Three members at work' });
    expect(image).toHaveAttribute('width', '1200');
    expect(image).toHaveAttribute('height', '600');
    expect(image).toHaveAttribute('srcset', '/storage/uploads/offer-640.jpg 640w');
    // The sizes come from the server with the srcset: the page holds no copy of the value
    expect(image).toHaveAttribute('sizes', '(min-width: 48rem) 48rem, 100vw');
    expect(screen.getByText('weeks').tagName).toBe('STRONG');

    // A list of three items; each name that has an http or https address is the one link of its item
    const list = screen.getByRole('list');
    const items = within(list).getAllByRole('listitem');
    expect(items).toHaveLength(3);
    const buy = within(items[0] as HTMLElement).getByRole('link', { name: 'Buy the course (opens in a new tab)' });
    expect(buy).toHaveAttribute('href', 'https://shop.example.com/course');
    expect(buy).toHaveAttribute('target', '_blank');
    expect(buy).toHaveAttribute('rel', 'noopener noreferrer');
    expect(within(items[0] as HTMLElement).getByText('Lifetime access')).toBeInTheDocument();
    expect(within(items[1] as HTMLElement).getByRole('link', { name: 'Join the yearly plan (opens in a new tab)' })).toHaveAttribute(
      'href',
      'http://example.com/yearly',
    );
    // An address that is not http or https is no link
    expect(within(items[2] as HTMLElement).queryByRole('link')).toBeNull();
    expect(within(items[2] as HTMLElement).getByText('Write to us')).toBeInTheDocument();
    expect(screen.getAllByRole('link')).toHaveLength(2);
    // With ways in, no line about the team
    expect(screen.queryByText(/how to get access/)).toBeNull();

    expect((await axe.run(container, AXE_OPTIONS)).violations).toEqual([]);
  });

  it('an empty lock screen: the name of the space as the title, the sentence of the space, and the team of "About"', async () => {
    const { container } = render(
      <main>
        <LockScreen lockScreen={empty} communitySlug="atlas" />
      </main>,
    );

    expect(screen.getByRole('heading', { level: 1, name: 'Advanced course' })).toBeInTheDocument();
    // The title is the name: no second line with the name
    expect(screen.getAllByText('Advanced course')).toHaveLength(1);
    expect(screen.getByText('This space is open to some members only.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'the team of the community' })).toHaveAttribute('href', '/communities.about/atlas');
    expect(screen.getByText(/how to get access\./)).toBeInTheDocument();
    expect(screen.queryByRole('heading', { level: 2 })).toBeNull();
    expect(screen.queryByRole('img')).toBeNull();
    expect((await axe.run(container, AXE_OPTIONS)).violations).toEqual([]);
  });

  it('as a preview inside a page with its own h1: the headings one level down, and ids of their own', () => {
    const { container } = render(
      <main>
        <h1>Lock screen of Advanced course</h1>
        <LockScreen lockScreen={full} communitySlug="atlas" headingLevel={2} idPrefix="preview" />
        <LockScreen lockScreen={full} communitySlug="atlas" />
      </main>,
    );

    expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(2);
    const preview = container.querySelector('article[aria-labelledby="preview-title"]') as HTMLElement;
    expect(within(preview).getByRole('heading', { level: 2, name: 'Join the advanced course' })).toHaveAttribute('id', 'preview-title');
    expect(within(preview).getByRole('heading', { level: 3, name: 'Ways in' })).toHaveAttribute('id', 'preview-ways-in');
    expect(within(preview).queryByRole('heading', { level: 1 })).toBeNull();
    expect(new Set([...container.querySelectorAll('[id]')].map((element) => element.id)).size).toBe(
      container.querySelectorAll('[id]').length,
    );
  });

  it('a link space without an emoji: the line of the space has no "opens outside" sign (design 6.1)', () => {
    render(
      <main>
        <LockScreen lockScreen={{ ...full, space: { ...space, name: 'Partner shop', type: 'link' } }} communitySlug="atlas" />
      </main>,
    );

    const line = screen.getByText('Partner shop').closest('p');
    expect(line).not.toBeNull();
    expect(line).not.toHaveTextContent('↗️');
    expect(line?.querySelector('[aria-hidden="true"]')).toBeNull();
  });

  it('says which group the reader had, and which one opens for them later (#1452)', async () => {
    const group = (cuid: string, name: string) => ({ cuid, name });
    const { container } = render(
      <LockScreen
        lockScreen={empty}
        communitySlug="atlas"
        access={[
          { group: group('g1', 'Club'), state: 'ended', at: '2020-01-28T12:00:00+00:00' },
          { group: group('g2', 'Spring'), state: 'starts', at: '2020-03-02T12:00:00+00:00' },
        ]}
      />,
    );

    expect(screen.getByText(/^Your access to .*Club.* ended on 28 January 2020/)).toBeInTheDocument();
    expect(screen.getByText(/Spring.* opens for you on 2 March 2020/)).toBeInTheDocument();
    expect((await axe.run(container, AXE_OPTIONS)).violations).toEqual([]);
  });

  it('a text and no way in: the text, then the team of "About"', async () => {
    const { container } = render(
      <main>
        <LockScreen lockScreen={{ ...empty, body_html: '<p>Open to the buyers of the course.</p>' }} communitySlug="atlas" />
      </main>,
    );

    expect(screen.getByText('Open to the buyers of the course.')).toBeInTheDocument();
    expect(screen.queryByText('This space is open to some members only.')).toBeNull();
    expect(screen.getByRole('link', { name: 'the team of the community' })).toBeInTheDocument();
    expect((await axe.run(container, AXE_OPTIONS)).violations).toEqual([]);
  });
});

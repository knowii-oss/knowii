import { describe, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { LockedSpace, NavigationSpaceGroup, Space, SpaceGroup } from '@knowii/common';
import { SpaceNavigation } from './SpaceNavigation';

// Built at run time: a literal script URL is a lint error
const SCRIPT_URL = ['javascript', 'alert(1)'].join(':');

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

const now = new Date();

function space(overrides: Partial<Space>): Space {
  return {
    cuid: 'space',
    name: 'Space',
    slug: 'space',
    description: '',
    emoji: '',
    type: 'discussion',
    visibility: 'members',
    posting_policy: 'members',
    position: 0,
    space_group_cuid: 'group',
    created_at: now,
    updated_at: now,
    ...overrides,
  };
}

const groups: SpaceGroup[] = [
  {
    cuid: 'start',
    name: 'Start Here',
    position: 0,
    created_at: now,
    updated_at: now,
    spaces: [
      space({ cuid: 'welcome', name: 'Welcome', slug: 'welcome', emoji: '👋', visibility: 'public' }),
      space({ cuid: 'intros', name: 'Introductions', slug: 'introductions', type: 'chat' }),
    ],
  },
  { cuid: 'empty', name: 'Empty group', position: 1, created_at: now, updated_at: now, spaces: [] },
];

describe('SpaceNavigation', () => {
  it('lists the spaces under their group headings, in order, and skips empty groups', () => {
    render(<SpaceNavigation spaceGroups={groups} getSpaceHref={(s) => `/space/${s.slug}`} />);

    const nav = screen.getByRole('navigation', { name: 'Spaces' });
    const list = within(nav).getByRole('list', { name: 'Start Here' });
    const links = within(list).getAllByRole('link');
    expect(links.map((link) => link.getAttribute('href'))).toEqual(['/space/welcome', '/space/introductions']);
    expect(within(nav).queryByText('Empty group')).not.toBeInTheDocument();
  });

  it('marks the active space, and no visibility on a space that the member reads (#1579)', () => {
    render(<SpaceNavigation spaceGroups={groups} activeSpaceCuid="intros" getSpaceHref={(s) => `/space/${s.slug}`} />);

    expect(screen.getByRole('link', { name: 'Introductions' })).toHaveAttribute('aria-current', 'page');
    expect(screen.getByRole('link', { name: 'Welcome' })).not.toHaveAttribute('aria-current');
    // No lock and no other mark of a visibility: the member reads every space of the list
    expect(screen.queryByText(/Members only|Access groups only|locked/)).toBeNull();
    expect(screen.getByRole('navigation').querySelectorAll('svg:not([aria-hidden="true"])')).toHaveLength(0);
  });

  it('moves between the spaces with Tab and reports a navigation', async () => {
    const onNavigate = vi.fn();
    render(<SpaceNavigation spaceGroups={groups} getSpaceHref={(s) => `/space/${s.slug}`} onNavigate={onNavigate} />);

    await userEvent.tab();
    expect(screen.getByRole('link', { name: /Welcome/ })).toHaveFocus();
    await userEvent.tab();
    expect(screen.getByRole('link', { name: /Introductions/ })).toHaveFocus();
    await userEvent.click(screen.getByRole('link', { name: /Introductions/ }));
    expect(onNavigate).toHaveBeenCalledTimes(1);
  });

  it('opens a link space outside Knowii in a new tab, without the referrer (#1294)', async () => {
    const onNavigate = vi.fn();
    const withLink: SpaceGroup[] = [
      {
        cuid: 'more',
        name: 'More',
        position: 0,
        created_at: now,
        updated_at: now,
        spaces: [
          space({ cuid: 'shop', name: 'Shop', slug: 'shop', type: 'link', url: 'https://shop.example.com/' }),
          space({ cuid: 'bad', name: 'Bad', slug: 'bad', type: 'link', url: SCRIPT_URL }),
        ],
      },
    ];
    render(
      <SpaceNavigation spaceGroups={withLink} activeSpaceCuid="shop" getSpaceHref={(s) => `/space/${s.slug}`} onNavigate={onNavigate} />,
    );

    const shop = screen.getByRole('link', { name: /Shop \(opens a page outside Knowii in a new tab\)/ });
    expect(shop).toHaveAttribute('href', 'https://shop.example.com/');
    expect(shop).toHaveAttribute('target', '_blank');
    expect(shop).toHaveAttribute('rel', 'noopener noreferrer');
    // A link is never the current page
    expect(shop).not.toHaveAttribute('aria-current');
    // A URL that is not http or https never becomes a link: the space page explains the problem
    expect(screen.getByRole('link', { name: /Bad/ })).toHaveAttribute('href', '/space/bad');

    await userEvent.click(shop);
    expect(onNavigate).toHaveBeenCalledTimes(1);
  });

  it('says when there is no space to show: a member can have none while the community has some', () => {
    render(<SpaceNavigation spaceGroups={[]} getSpaceHref={() => '#'} />);
    expect(screen.getByText('No spaces to show yet.')).toBeInTheDocument();
  });
});

describe('the dots of the navigation (#1476, design 5.2 and 9.5)', () => {
  const renderSpaces = (spaces: Space[]) =>
    render(
      <SpaceNavigation
        spaceGroups={[
          {
            cuid: 'g',
            name: 'Talk',
            position: 0,
            created_at: now,
            updated_at: now,
            spaces: spaces.map((item) => ({ ...item, visibility: 'public' as const })),
          },
        ]}
        getSpaceHref={(item) => `/spaces/${item.slug}`}
      />,
    );

  it('shows a dot for a space with new content, and "New content" is part of the name of the link', () => {
    renderSpaces([
      space({ cuid: 'a', name: 'News', slug: 'news', has_new: true, notification_level: 'mine' }),
      space({ cuid: 'b', name: 'Quiet', slug: 'quiet', has_new: false, notification_level: 'mine' }),
    ]);

    expect(screen.getByRole('link', { name: 'News, New content' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Quiet' })).toBeInTheDocument();
  });

  it('draws the dot as the NewDot block: solid accent, a ring in the color of the page, a border in forced colors, a tooltip (#1579)', () => {
    renderSpaces([space({ cuid: 'a', name: 'News', slug: 'news', has_new: true, notification_level: 'all' })]);

    const link = screen.getByRole('link', { name: 'News, New content' });
    const dot = link.querySelector('span[aria-hidden="true"].rounded-full');
    expect(dot).not.toBeNull();
    expect(dot).toHaveClass(
      'size-2',
      'bg-secondary-text',
      'ring-2',
      'ring-background',
      'forced-colors:border-4',
      'forced-colors:border-current',
    );
    expect(link.querySelector('[title]')).toHaveAttribute('title', 'New since your last visit');
  });

  it('gives the ring of the dot the color of a raised surface when the navigation sits on one (the drawer)', () => {
    render(
      <SpaceNavigation
        spaceGroups={[
          {
            cuid: 'g',
            name: 'Group',
            position: 0,
            created_at: now,
            updated_at: now,
            spaces: [space({ cuid: 'a', name: 'News', slug: 'news', has_new: true, notification_level: 'mine' })],
          },
        ]}
        getSpaceHref={(item) => `/spaces/${item.slug}`}
        surface="surface"
      />,
    );

    const dot = screen.getByRole('link', { name: 'News, New content' }).querySelector('span[aria-hidden="true"].rounded-full');
    expect(dot).toHaveClass('ring-surface');
    expect(dot).not.toHaveClass('ring-background');
  });

  it('shows no dot for a visitor or an outsider (the fields are absent)', () => {
    renderSpaces([space({ cuid: 'a', name: 'News', slug: 'news' })]);

    expect(screen.getByRole('link', { name: 'News' })).toBeInTheDocument();
    expect(screen.queryByText(/New content/)).toBeNull();
  });

  it('shows the number of a chat space only at the level Everything', () => {
    renderSpaces([
      space({ cuid: 'a', name: 'Lounge', slug: 'lounge', type: 'chat', unread_count: 4, notification_level: 'all' }),
      space({ cuid: 'b', name: 'Help', slug: 'help', type: 'chat', unread_count: 6, notification_level: 'mine' }),
    ]);

    expect(screen.getByRole('link', { name: /Lounge.*4.*unread/ })).toBeInTheDocument();
    // Only what is for me: no number, and no dot (a chat space has no dot)
    expect(screen.getByRole('link', { name: 'Help' })).toBeInTheDocument();
    expect(screen.queryByText('6')).toBeNull();
  });

  it('shows nothing for a muted space: no dot and no number', () => {
    renderSpaces([
      space({ cuid: 'a', name: 'Muted talk', slug: 'muted', has_new: true, notification_level: 'none' }),
      space({ cuid: 'b', name: 'Muted chat', slug: 'muted-chat', type: 'chat', unread_count: 3, notification_level: 'none' }),
    ]);

    expect(screen.getByRole('link', { name: 'Muted talk' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Muted chat' })).toBeInTheDocument();
    expect(screen.queryByText(/New content|unread/)).toBeNull();
  });

  it('shows no dot for a link space', () => {
    renderSpaces([space({ cuid: 'a', name: 'Shop', slug: 'shop', type: 'link', url: 'https://example.com', has_new: false })]);

    expect(screen.queryByText(/New content/)).toBeNull();
  });
});

describe('the globe of the public spaces (#1579)', () => {
  const publicGroups: SpaceGroup[] = [
    {
      cuid: 'g',
      name: 'Talk',
      position: 0,
      created_at: now,
      updated_at: now,
      spaces: [
        space({ cuid: 'open', name: 'Open talk', slug: 'open-talk', visibility: 'public' }),
        space({ cuid: 'chat', name: 'Open chat', slug: 'open-chat', type: 'chat', visibility: 'public' }),
        space({ cuid: 'shop', name: 'Shop', slug: 'shop', type: 'link', url: 'https://shop.example.com/', visibility: 'public' }),
        space({ cuid: 'team', name: 'Team', slug: 'team', visibility: 'members' }),
      ],
    },
  ];

  it('shows a globe to a member on a public space, with its words for screen readers and as a tooltip', () => {
    render(<SpaceNavigation spaceGroups={publicGroups} getSpaceHref={(s) => `/space/${s.slug}`} markPublicSpaces={true} />);

    const open = screen.getByRole('link', { name: 'Open talk, visitors can read this' });
    expect(open.querySelector('[title]')).toHaveAttribute('title', 'Visitors can read this');
    expect(open.querySelector('svg')).toHaveAttribute('aria-hidden', 'true');
    expect(
      screen.getByRole('link', { name: /^Shop \(opens a page outside Knowii in a new tab\), visitors can read this$/ }),
    ).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Team' })).toBeInTheDocument();
  });

  it('shows no globe on a public chat space: visitors cannot read a chat space', () => {
    render(<SpaceNavigation spaceGroups={publicGroups} getSpaceHref={(s) => `/space/${s.slug}`} markPublicSpaces={true} />);

    expect(screen.getByRole('link', { name: 'Open chat' })).toBeInTheDocument();
  });

  it('shows no globe on the public page: every space there is public', () => {
    render(<SpaceNavigation spaceGroups={publicGroups} getSpaceHref={(s) => `/space/${s.slug}`} />);

    expect(screen.getByRole('link', { name: 'Open talk' })).toBeInTheDocument();
    expect(screen.queryByText(/visitors can read this/)).toBeNull();
  });
});

describe('the spaces that the member sees locked (#1421, ADR 0082, design 6.1)', () => {
  const locked: LockedSpace = {
    cuid: 'course',
    name: 'Advanced course',
    slug: 'advanced-course',
    emoji: '🎓',
    type: 'course',
    space_group_cuid: 'learn',
    locked: true,
  };
  const lockedLink: LockedSpace = {
    cuid: 'partner',
    name: 'Partner shop',
    slug: 'partner-shop',
    emoji: '',
    type: 'link',
    space_group_cuid: 'learn',
    locked: true,
  };
  const learn: NavigationSpaceGroup[] = [
    {
      cuid: 'learn',
      name: 'Learn',
      position: 0,
      created_at: now,
      updated_at: now,
      spaces: [space({ cuid: 'basics', name: 'Basics', slug: 'basics', has_new: true, notification_level: 'all' }), locked, lockedLink],
    },
  ];

  it('is a working link to the address of the space, named "<name>, locked", with the lock and nothing else', () => {
    render(<SpaceNavigation spaceGroups={learn} getSpaceHref={(s) => `/space/${s.slug}`} markPublicSpaces={true} />);

    const link = screen.getByRole('link', { name: 'Advanced course, locked' });
    expect(link).toHaveAttribute('href', '/space/advanced-course');
    expect(link).not.toHaveAttribute('aria-disabled');
    expect(link).not.toHaveAttribute('aria-current');
    // 44 px of height on small screens, like every entry (Front-end rule 9)
    expect(link).toHaveClass('min-h-11', 'md:min-h-0');
    expect(screen.getByRole('link', { name: 'Basics, New content' })).toHaveClass('min-h-11');
    expect(link).toHaveTextContent('🎓');
    // The lock is decoration: its word is in the name of the link
    expect(link.querySelector('svg')).toHaveAttribute('aria-hidden', 'true');
    // No dot, no count
    expect(link.querySelector('.rounded-full')).toBeNull();
    // The readable space keeps its dot
    expect(screen.getByRole('link', { name: 'Basics, New content' })).toBeInTheDocument();
  });

  it('keeps the order of the managers', () => {
    render(<SpaceNavigation spaceGroups={learn} getSpaceHref={(s) => `/space/${s.slug}`} />);

    const names = within(screen.getByRole('list', { name: 'Learn' }))
      .getAllByRole('link')
      .map((link) => link.textContent);
    expect(names).toEqual(['💬Basics, New content', '🎓Advanced course, locked', 'Partner shop, locked']);
  });

  it('opens the lock page of a locked link space, never its address', () => {
    render(<SpaceNavigation spaceGroups={learn} getSpaceHref={(s) => `/space/${s.slug}`} />);

    const link = screen.getByRole('link', { name: 'Partner shop, locked' });
    expect(link).toHaveAttribute('href', '/space/partner-shop');
    expect(link).not.toHaveAttribute('target');
  });

  it('shows no "opens outside" sign on a locked link space: its own emoji, else an empty slot of the same width (design 6.1)', () => {
    const withEmoji: LockedSpace = { ...lockedLink, cuid: 'store', name: 'Store', slug: 'store', emoji: '🛒' };
    render(
      <SpaceNavigation
        spaceGroups={[{ ...(learn[0] as NavigationSpaceGroup), spaces: [lockedLink, withEmoji] }]}
        getSpaceHref={(s) => `/space/${s.slug}`}
      />,
    );

    const plain = screen.getByRole('link', { name: 'Partner shop, locked' });
    expect(plain).not.toHaveTextContent('↗️');
    // The slot stays, so the names of the list stay aligned
    expect(plain.querySelector('span[aria-hidden="true"].w-5')).toBeEmptyDOMElement();
    expect(screen.getByRole('link', { name: 'Store, locked' })).toHaveTextContent('🛒');
  });

  it('is the current entry on its lock page', async () => {
    const onNavigate = vi.fn();
    render(
      <SpaceNavigation spaceGroups={learn} activeSpaceCuid="course" getSpaceHref={(s) => `/space/${s.slug}`} onNavigate={onNavigate} />,
    );

    const link = screen.getByRole('link', { name: 'Advanced course, locked' });
    expect(link).toHaveAttribute('aria-current', 'page');
    expect(link.className).toContain('bg-overlay/15');

    await userEvent.click(link);
    expect(onNavigate).toHaveBeenCalledTimes(1);
  });

  it('has no automated accessibility violation, with every kind of entry', async () => {
    const all: NavigationSpaceGroup[] = [
      ...learn,
      {
        cuid: 'talk',
        name: 'Talk',
        position: 1,
        created_at: now,
        updated_at: now,
        spaces: [
          space({ cuid: 'open', name: 'Open talk', slug: 'open-talk', visibility: 'public' }),
          space({ cuid: 'lounge', name: 'Lounge', slug: 'lounge', type: 'chat', unread_count: 3, notification_level: 'all' }),
          space({ cuid: 'shop', name: 'Shop', slug: 'shop', type: 'link', url: 'https://shop.example.com/' }),
        ],
      },
    ];
    const { container } = render(
      <SpaceNavigation spaceGroups={all} activeSpaceCuid="course" getSpaceHref={(s) => `/space/${s.slug}`} markPublicSpaces={true} />,
    );

    const results = await axe.run(container, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } });
    expect(results.violations.map((violation) => `${violation.id}: ${violation.help}`)).toEqual([]);
  });
});

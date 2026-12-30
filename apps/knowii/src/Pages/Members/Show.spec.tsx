import { beforeAll, describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { Community, MemberProfile, MemberTag } from '@knowii/common';
import { AppDataProvider } from '@knowii/common';
import { ReportContext } from '@/Components/Reports/report-context';
import MemberPage from './Show';

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  Head: () => null,
  router: { visit: vi.fn(), reload: vi.fn() },
}));

// The path to the page, as the layout gets it: the label and the address of each step
const breadcrumb = vi.hoisted(() => ({ steps: [] as { label: string; href?: string }[] }));

vi.mock('@/Layouts/AppLayout', () => ({
  default: ({ children, breadcrumbItems }: { children: React.ReactNode; breadcrumbItems: { label: string; href?: string }[] }) => {
    breadcrumb.steps = breadcrumbItems.map(({ label, href }) => (href === undefined ? { label } : { label, href }));
    return <main>{children}</main>;
  },
}));

vi.mock('@/Components/Spaces/CommunityShell', () => ({
  CommunityShell: ({ children }: { children: React.ReactNode }) => <div>{children}</div>,
}));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (name: string, params?: Record<string, string>) => `/${name}/${Object.values(params ?? {}).join('/')}`,
    writable: true,
  });
});

const community = {
  cuid: 'c1',
  name: 'Tests',
  slug: 'tests',
  description: 'A place to learn',
  visibility: 'private',
} as Community;

const member: MemberProfile = {
  cuid: 'm1',
  name: 'Ada Lovelace',
  username: 'ada',
  avatar_url: null,
  headline: '',
  bio: '',
  location: '',
  phone: '',
  social_links: {},
  member_since: new Date('2026-11-01T10:00:00Z'),
};

function renderPage(changes: Partial<MemberProfile> = {}, communityChanges: Partial<Community> = {}, memberTags: MemberTag[] = []) {
  return render(
    <AppDataProvider>
      <MemberPage
        community={{ ...community, ...communityChanges }}
        spaceGroups={[]}
        member={{ ...member, ...changes }}
        memberTags={memberTags}
        messaging={{ isSelf: false, blockedByMe: false, canMessage: true }}
      />
    </AppDataProvider>,
  );
}

/** The texts of the header of the member page, from the top to the bottom */
function headerLines(): string[] {
  const header = screen.getByRole('heading', { level: 1, name: 'Ada Lovelace' }).parentElement;
  return Array.from(header?.children ?? []).map((element) => `${element.tagName.toLowerCase()}: ${element.textContent}`);
}

describe('the headline on the member page (#1688)', () => {
  it('shows the headline between the name and the username', () => {
    renderPage({ headline: 'Product designer, writes about note-taking' });

    expect(headerLines()).toEqual(['h1: Ada Lovelace', 'p: Product designer, writes about note-taking', 'p: @ada']);
    // A long word without a space breaks, and nothing cuts the line
    expect(screen.getByRole('heading', { level: 1, name: 'Ada Lovelace' })).toHaveClass('wrap-anywhere');
    const headline = screen.getByText('Product designer, writes about note-taking');
    expect(headline).toHaveClass('wrap-anywhere');
    expect(headline).not.toHaveClass('truncate');
    expect(headline.className).not.toMatch(/line-clamp|text-muted|overflow-hidden/);
  });

  it('keeps "Send a message" inside the card with large text on a phone', () => {
    renderPage({});
    expect(screen.getByRole('link', { name: 'Send a message' })).toHaveClass('max-w-full', 'whitespace-normal');
  });

  it('shows no paragraph without a headline: the header is the name and the username', () => {
    renderPage({ headline: '' });

    expect(headerLines()).toEqual(['h1: Ada Lovelace', 'p: @ada']);
  });

  it('shows a headline that looks like HTML or Markdown as the text that the member typed', () => {
    const { container } = renderPage({ headline: '<b>Hi</b> & **you** <img src=x onerror=alert(1)>' });

    expect(screen.getByText('<b>Hi</b> & **you** <img src=x onerror=alert(1)>')).toBeInTheDocument();
    expect(container.querySelector('b')).toBeNull();
    expect(container.querySelector('strong')).toBeNull();
    expect(container.querySelector('img')).toBeNull();
    expect(headerLines()[1]).toBe('p: <b>Hi</b> & **you** <img src=x onerror=alert(1)>');
  });

  it('does not turn a web address of the headline into a link', () => {
    renderPage({ headline: 'See https://example.com and [my site](https://example.com/me)' });

    const headline = screen.getByText('See https://example.com and [my site](https://example.com/me)');
    expect(headline.querySelector('a')).toBeNull();
    // No link of the page goes to the host of the headline: each address is read as an address, and its host is compared
    const hosts = screen.getAllByRole('link').map((link) => new URL(link.getAttribute('href') ?? '', 'http://localhost').host);
    expect(hosts.filter((host) => host === 'example.com')).toEqual([]);
  });

  it('has no automated violation (axe), with a headline and without one', async () => {
    const withHeadline = renderPage({ headline: 'Product designer, writes about note-taking', bio: 'I like notes', location: 'Brussels' });
    expect((await axe.run(withHeadline.container)).violations.map((violation) => violation.id)).toEqual([]);
    withHeadline.unmount();

    const without = renderPage();
    expect((await axe.run(without.container)).violations.map((violation) => violation.id)).toEqual([]);
  });
});

describe('"Report" on the member page (#1394)', () => {
  it('reports the profile', async () => {
    const report = vi.fn();
    render(
      <AppDataProvider>
        <ReportContext.Provider value={{ canReport: () => true, report }}>
          <MemberPage
            community={community}
            spaceGroups={[]}
            member={member}
            memberTags={[]}
            messaging={{ isSelf: false, blockedByMe: false, canMessage: true }}
          />
        </ReportContext.Provider>
      </AppDataProvider>,
    );

    await userEvent.click(screen.getByRole('button', { name: 'Report' }));

    expect(report).toHaveBeenCalledExactlyOnceWith(
      { kind: 'profile', cuid: 'm1', author: { name: 'Ada Lovelace', username: 'ada' } },
      expect.any(HTMLElement),
    );
  });
});

describe('the path to the member page (#148)', () => {
  it('goes through the member directory: the community, "Members" with the address of the directory, then the name', () => {
    renderPage();

    expect(breadcrumb.steps).toEqual([
      { label: 'Tests', href: '/communities.show/tests' },
      { label: 'Members', href: '/members.index/tests' },
      { label: 'Ada Lovelace' },
    ]);
  });

  it('has no step "Members" in a personal community, which has one member and no link to the directory', () => {
    renderPage({}, { visibility: 'personal' });

    expect(breadcrumb.steps).toEqual([{ label: 'Tests', href: '/communities.show/tests' }, { label: 'Ada Lovelace' }]);
  });

  it.each(['private', 'public'] as const)('keeps the step "Members" in a %s community', (visibility) => {
    renderPage({}, { visibility });

    expect(breadcrumb.steps.map((step) => step.label)).toEqual(['Tests', 'Members', 'Ada Lovelace']);
  });
});

describe('the member tags on the member page (#1389)', () => {
  const tag = (cuid: string, name: string, visibility: MemberTag['visibility']): MemberTag => ({
    cuid,
    name,
    color: 'purple',
    visibility,
    members_count: null,
    created_at: '2026-11-22T10:00:00.000000Z',
  });

  it('shows the tags that the reader may see under the name', () => {
    renderPage({ headline: 'Writes about engines' }, {}, [tag('t1', 'Founder', 'members'), tag('t2', 'Onboarded', 'managers')]);

    expect(headerLines()).toEqual(['h1: Ada Lovelace', 'ul: FounderOnboarded (managers only)', 'p: Writes about engines', 'p: @ada']);
    expect(screen.getByRole('list', { name: 'Tags' })).toBeInTheDocument();
  });

  it('shows no list without a tag', () => {
    renderPage();

    expect(screen.queryByRole('list', { name: 'Tags' })).not.toBeInTheDocument();
  });

  it('has no automated violation (axe), with tags', async () => {
    const { container } = renderPage({}, {}, [tag('t1', 'Founder', 'members'), tag('t2', 'Onboarded', 'managers')]);
    expect((await axe.run(container)).violations.map((violation) => violation.id)).toEqual([]);
  });
});

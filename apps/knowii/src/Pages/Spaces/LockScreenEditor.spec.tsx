import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import axe from 'axe-core';
import type { Community, Space, SpaceLockScreen } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import LockScreenEditorPage from './LockScreenEditor';

const layout = vi.hoisted(() => ({ title: '', breadcrumb: [] as Array<{ label: string; href?: string }> }));

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  Head: () => null,
  router: { reload: vi.fn(), visit: vi.fn(), on: () => () => undefined },
  usePage: () => ({ props: { auth: { user: { cuid: 'u1' } } }, url: '/community/atlas/space/advanced-course/lock-screen' }),
}));

vi.mock('@knowii/common', async () => ({
  ...(await vi.importActual<Record<string, unknown>>('@knowii/common')),
  useTypedPage: () => ({ props: { auth: { user: { cuid: 'u1', show_online_status: true } } } }),
  useSocket: vi.fn(),
  usePresence: () => ({ members: [] }),
}));

vi.mock('@/Layouts/AppLayout', () => ({
  default: ({
    children,
    browserPageTitle,
    breadcrumbItems,
  }: {
    children: React.ReactNode;
    browserPageTitle: string;
    breadcrumbItems?: Array<{ label: string; href?: string }>;
  }) => {
    layout.title = browserPageTitle;
    layout.breadcrumb = breadcrumbItems ?? [];
    return <main>{children}</main>;
  },
}));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (name: string, params?: Record<string, string>) => `/${name}${params ? `/${Object.values(params).join('/')}` : ''}`,
    writable: true,
  });
});

beforeEach(() => {
  vi.spyOn(knowiiApiClient.markdown, 'preview').mockResolvedValue('<p>x</p>');
});

const community = {
  cuid: 'c1',
  name: 'Atlas Garden',
  slug: 'atlas',
  visibility: 'private',
  is_member: true,
  unread_direct_messages: 0,
} as Community;

const now = new Date();
const space: Space = {
  cuid: 's1',
  name: 'Advanced course',
  slug: 'advanced-course',
  description: '',
  emoji: '🧭',
  type: 'course',
  visibility: 'groups',
  posting_policy: 'members',
  position: 0,
  space_group_cuid: 'g1',
  show_locked: false,
  locked: false,
  created_at: now,
  updated_at: now,
};

const lockScreen: SpaceLockScreen = {
  space: {
    cuid: 's1',
    name: 'Advanced course',
    slug: 'advanced-course',
    emoji: '🧭',
    type: 'course',
    space_group_cuid: 'g1',
    locked: true,
  },
  title: 'Advanced course',
  body_html: '',
  image: null,
  ways_in: [],
  body: '',
  image_upload_cuid: null,
  show_locked: false,
  updated_at: null,
};

describe('the page of the lock screen editor (#1421, design 6.4)', () => {
  it('names the page, the space and the community; one h1; the editor in the community shell with the space current', async () => {
    const { container } = render(
      <AppDataProvider>
        <LockScreenEditorPage community={community} space={space} spaceGroups={[]} lockScreen={lockScreen} canShowLocked={true} />
      </AppDataProvider>,
    );

    expect(layout.title).toBe('Lock screen - Advanced course - Atlas Garden');
    expect(layout.breadcrumb).toEqual([
      expect.objectContaining({ label: 'Atlas Garden', href: '/communities.show/atlas' }),
      expect.objectContaining({ label: 'Advanced course', href: '/spaces.show/atlas/advanced-course' }),
      expect.objectContaining({ label: 'Lock screen' }),
    ]);
    expect(screen.getAllByRole('heading', { level: 1 }).map((heading) => heading.textContent)).toEqual(['Lock screen of Advanced course']);
    expect(screen.getByRole('switch', { name: 'Show this space to members without access, with a lock' })).toBeInTheDocument();
    expect(screen.getByRole('complementary', { name: 'Atlas Garden spaces' })).toBeInTheDocument();
    expect((await axe.run(container, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } })).violations).toEqual(
      [],
    );
  });
});

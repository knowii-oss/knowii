import type { ReactElement } from 'react';
import { use } from 'react';
import { createPortal } from 'react-dom';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import { AppDataProvider, keepFilmPlace, knowiiApiClient, readFilmPlace, readKeptText, writeKeptText } from '@knowii/common';
import { Toaster, useAskBeforeReload } from '@/Components/ui';
import { ApplicationToolkitProvider } from '@/Components/ApplicationToolkit';
import { resetTimeZoneAsk } from '@/Components/TimeZone/TimeZoneAsk';
import AppLayout from './AppLayout';
import { TitleBarEndContext } from './title-bar-end';

const page = vi.hoisted(() => ({
  user: null as {
    cuid: string;
    name: string;
    email: string;
    avatar_url: string | null;
    time_zone?: string | null;
    email_verified_at?: string | null;
  } | null,
  hasEmailVerification: true,
  catchUp: null as { since: string } | null,
  url: '/community/tests',
  hasPrograms: undefined as boolean | undefined,
  hasApiFeatures: true,
  tab: '',
  community: undefined as { slug: string; is_member?: boolean } | undefined,
  flash: {} as {
    banner?: string;
    bannerStyle?: 'success' | 'danger' | 'info';
    bannerSticky?: boolean;
    bannerAction?: { label: string; href: string };
  },
}));

// The listeners of the events of the router
const routerListeners = vi.hoisted(() => [] as Array<{ type: string; callback: unknown }>);

/**
 * The router starts a visit: its "start" listeners run
 */
function startVisit(method: string, path: string) {
  for (const entry of routerListeners.filter((listener) => listener.type === 'start')) {
    (entry.callback as (event: { detail: { visit: { method: string; url: URL } } }) => void)({
      detail: { visit: { method, url: new URL(path, window.location.origin) } },
    });
  }
}

vi.mock('@inertiajs/react', () => ({
  // The mark tells a visit of the application from a full load of the page
  Link: ({ children, href, preserveState, ...props }: { children: React.ReactNode; href: string; preserveState?: boolean }) => (
    <a href={href} data-visit={preserveState ? 'keeps the page' : ''} {...props}>
      {children}
    </a>
  ),
  Head: ({ title }: { title: string }) => {
    page.tab = title;
    return null;
  },
  router: {
    reload: vi.fn(),
    visit: vi.fn(),
    on: (type: string, callback: unknown) => {
      const entry = { type, callback };
      routerListeners.push(entry);
      return () => {
        routerListeners.splice(routerListeners.indexOf(entry), 1);
      };
    },
  },
  usePage: () => ({
    props: {
      auth: { user: page.user },
      catchUp: page.catchUp,
      community: page.community,
      hasPrograms: page.hasPrograms,
      jetstream: { flash: page.flash, hasApiFeatures: page.hasApiFeatures, hasEmailVerification: page.hasEmailVerification },
      newsletter: { enabled: false, turnstileSiteKey: null },
    },
    url: page.url,
  }),
}));
vi.mock('ziggy-js', () => ({ useRoute: () => (name: string) => `/${name}` }));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', { value: (name: string) => `/${name}`, writable: true });
});

function renderLayout() {
  render(
    <AppDataProvider>
      <AppLayout browserPageTitle="A space">
        <p>Content</p>
      </AppLayout>
    </AppDataProvider>,
  );
}

describe('AppLayout for a visitor (#1387)', () => {
  afterEach(() => {
    vi.restoreAllMocks();
    page.catchUp = null;
  });

  it('gets none of "where I am" (#1476): no question about the time zone, no pop-up, no "Catch up" entry', () => {
    page.user = null;
    page.catchUp = { since: '2026-11-01' };
    const zone = vi.spyOn(knowiiApiClient.users, 'setTimeZone');
    renderLayout();

    expect(screen.queryByText(/Show times in/)).toBeNull();
    expect(screen.queryByTestId('notification-popup')).toBeNull();
    expect(screen.queryByRole('button', { name: /^Open the user menu/ })).toBeNull();
    expect(screen.queryByText('Catch up')).toBeNull();
    expect(zone).not.toHaveBeenCalled();
  });

  it('shows "Sign in" and "Sign up" in place of the user menu, and no link to the dashboard', () => {
    page.user = null;
    renderLayout();

    expect(screen.getAllByRole('link', { name: 'Sign in' })[0]).toHaveAttribute('href', '/login');
    expect(screen.getAllByRole('link', { name: 'Sign up' })[0]).toHaveAttribute('href', '/register');
    expect(screen.queryByRole('button', { name: /^Open the user menu/ })).toBeNull();
    expect(screen.queryByRole('link', { name: 'Knowii home' })).toBeNull();
    expect(screen.getByText('Content')).toBeInTheDocument();
  });

  it('keeps the theme switch', () => {
    page.user = null;
    renderLayout();

    expect(screen.getByRole('button', { name: /theme|dark|light/i })).toBeInTheDocument();
  });

  it('keeps the user menu of a signed-in member, and no sign-in link', () => {
    page.user = { cuid: 'u1', name: 'Ada', email: 'ada@example.com', avatar_url: null };
    renderLayout();

    expect(screen.getByRole('button', { name: /^Open the user menu/ })).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Sign in' })).toBeNull();
  });

  it('shows no bell, requests no count, opens no channel and has no live region for a visitor (#1484)', () => {
    page.user = null;
    const count = vi.spyOn(knowiiApiClient.notifications, 'count');
    const subscribe = vi.spyOn(window.Echo, 'private');
    renderLayout();

    expect(screen.queryByRole('button', { name: /^Notifications/ })).toBeNull();
    expect(screen.queryByRole('status')).toBeNull();
    expect(count).not.toHaveBeenCalled();
    expect(subscribe).not.toHaveBeenCalled();
  });

  it('shows the bell, loads the count and listens to the channel of the member (#1484)', async () => {
    page.user = { cuid: 'u1', name: 'Ada', email: 'ada@example.com', avatar_url: null };
    const count = vi
      .spyOn(knowiiApiClient.notifications, 'count')
      .mockResolvedValue({ ok: true, message: '', data: { count: 2, messages: 0 } });
    const subscribe = vi.spyOn(window.Echo, 'private');
    renderLayout();

    expect(await screen.findByRole('button', { name: 'Notifications, 2 new' })).toBeInTheDocument();
    expect(count).toHaveBeenCalledTimes(1);
    expect(subscribe).toHaveBeenCalledWith('user.u1');
    // One polite region, there from the load
    expect(screen.getAllByRole('status')).toHaveLength(1);
  });

  it('sends the "Home" of the breadcrumb of a visitor to the home page, and the community to its public page (#1485)', () => {
    page.user = null;
    renderBreadcrumb();

    expect(screen.getByRole('link', { name: 'Home' })).toHaveAttribute('href', '/');
    expect(screen.getByRole('link', { name: 'Tests' })).toHaveAttribute('href', '/community/tests');
  });

  it('keeps the "Home" of a signed-in person on the dashboard (#1485)', () => {
    page.user = { cuid: 'u1', name: 'Ada', email: 'ada@example.com', avatar_url: null };
    renderBreadcrumb();

    expect(screen.getByRole('link', { name: 'Home' })).toHaveAttribute('href', '/dashboard');
    expect(screen.getByRole('link', { name: 'Tests' })).toHaveAttribute('href', '/community/tests');
  });
});

const ada = { cuid: 'u1', name: 'Ada', email: 'ada@example.com', avatar_url: null };

describe('the way home (#1580)', () => {
  afterEach(() => {
    page.url = '/community/tests';
  });

  it('is the first control after "Skip to content" for a member, in the navigation "Main", inside the application', async () => {
    page.user = ada;
    renderLayout();

    await userEvent.tab();
    expect(screen.getByRole('link', { name: 'Skip to content' })).toHaveFocus();
    await userEvent.tab();

    const home = within(screen.getByRole('navigation', { name: 'Main' })).getByRole('link', { name: 'Knowii home' });
    expect(home).toHaveFocus();
    expect(home).toHaveAttribute('href', '/dashboard');
    expect(home).toHaveAttribute('data-visit', '');
    expect(home).not.toHaveAttribute('aria-current');
    // The word on a phone, with a target of 44 px
    expect(within(home).getByText('Home')).toHaveClass('md:hidden');
    expect(home).toHaveClass('max-md:min-h-11', 'max-md:min-w-11');
    // With large text, the word shows whole or not at all, and it makes room for the controls first
    expect(within(home).getByText('Home').parentElement).toHaveClass('max-md:h-7', 'max-md:flex-wrap', 'max-md:overflow-hidden');
    expect(screen.queryByRole('link', { name: 'Knowii home page' })).toBeNull();
  });

  it('says on the start page that it is open', () => {
    page.user = ada;
    page.url = '/dashboard';
    renderLayout();

    const home = screen.getByRole('link', { name: 'Knowii home' });
    expect(home).toHaveAttribute('aria-current', 'page');
    // The page stays, so the link keeps the focus
    expect(home).toHaveAttribute('data-visit', 'keeps the page');
    // The title of the page says "Home": the mark has the name of the site beside it
    expect(within(home).queryByText('Home')).toBeNull();
  });

  it('shows the mark with one name: "Home" on a phone, the logo from 960 px, and the logo on the start page', () => {
    page.user = ada;
    const nameOf = () => screen.getByRole('link', { name: 'Knowii home' }).querySelector('svg[viewBox="0 140 1132 268"]')?.parentElement;
    renderLayout();
    expect(nameOf()).toHaveClass('hidden', 'md:block');
    cleanup();
    page.url = '/dashboard';
    renderLayout();

    expect(nameOf()).toHaveClass('w-24', 'md:block');
    expect(nameOf()).not.toHaveClass('hidden');
  });

  it('is the home page of the site for a visitor', () => {
    page.user = null;
    renderLayout();

    expect(screen.queryByRole('link', { name: 'Knowii home' })).toBeNull();
    expect(screen.getByRole('link', { name: 'Knowii home page' })).toHaveAttribute('href', '/');
  });

  const bar = () => screen.getByRole('navigation', { name: 'Breadcrumb' }).closest('[data-slot="title-bar"]');
  const layoutOf = (labels: string[], pageActions: ReactElement | null = null) => (
    <AppDataProvider>
      <AppLayout
        browserPageTitle="A page"
        breadcrumbHome={{ label: 'Home', href: '/dashboard' }}
        breadcrumbItems={labels.map((label) => ({ label, href: `/${label}` }))}
        pageActions={pageActions}
        titleInContent
      >
        <p>Content</p>
      </AppLayout>
    </AppDataProvider>
  );
  // The bar stays when a control of the content is at its end ("Spaces")
  const GOES = 'max-md:not-has-[[data-slot=title-bar-end]>*]:hidden';

  it.each([
    ['only the title of the page, for a member', ada, ['Your programs'], null, true],
    ['another step', ada, ['Tests', 'A space'], null, false],
    ['page actions', ada, ['Tests'], <a href="/about">About</a>, false],
    ['only the title of the page, for a visitor, whose header has no "Home"', null, ['Tests'], null, false],
  ])('leaves the bar of the path on a phone with %s: %#', (_what, user, labels, actions, goes) => {
    page.user = user;
    render(layoutOf(labels, actions));

    expect(bar()?.classList.contains(GOES)).toBe(goes);
    // The mark that the class reads: a control of the content goes into this element
    expect(bar()?.querySelectorAll('[data-slot=title-bar-end]')).toHaveLength(1);
    expect(
      screen.getByText('Home', { selector: 'nav[aria-label="Breadcrumb"] span' }).closest('li')?.classList.contains('max-md:hidden'),
    ).toBe(user !== null);
  });

  it('has no bar on a page without a path', () => {
    page.user = ada;
    renderLayout();

    expect(screen.queryByRole('navigation', { name: 'Breadcrumb' })).toBeNull();
    expect(document.querySelector('[data-slot="title-bar"]')).toBeNull();
  });

  it('puts every page action at the end of the bar', () => {
    page.user = ada;
    render(layoutOf(['Tests'], <a href="/about">About</a>));

    expect(screen.getByRole('navigation', { name: 'Breadcrumb' })).toHaveClass('md:mr-auto');
  });
});

const openUserMenu = async () => {
  await userEvent.click(screen.getByRole('button', { name: /^Open the user menu/ }));
  return screen.findByRole('menu');
};

describe('the controls of the header of a member (#1580)', () => {
  // At most three beside "Home": with a fourth, the header takes two rows at 320 px. A new entry goes in the user menu, or in the drawer
  // of the spaces of a community
  const CONTROLS = ['Knowii home', 'Search', 'Notifications', 'Open the user menu, A'];

  it.each([
    ['in a community: the search too', { slug: 'garden', is_member: true }, CONTROLS],
    ['on another page', undefined, CONTROLS.filter((name) => name !== 'Search')],
  ])('are "Home", the bell and the user menu, %s', (_where, community, controlsOfThePage) => {
    page.user = ada;
    page.community = community;
    // With everything that an account can have
    page.hasPrograms = true;
    renderLayout();
    page.hasPrograms = undefined;
    page.community = undefined;

    const main = screen.getByRole('navigation', { name: 'Main' });
    const controls = [...main.querySelectorAll('a, button, input, select, textarea, [role="button"], [tabindex]')];
    expect(controls.map((control) => control.getAttribute('aria-label'))).toEqual(controlsOfThePage);
    expect(CONTROLS.length).toBeLessThanOrEqual(4);
  });

  // Measured in a browser at 320 and 360 px, with text at 100 to 200 % and with a third control
  it('stay in one row while "Home" can make room, and then take a second row: the page never gets wider than the phone', () => {
    page.user = ada;
    renderLayout();

    const main = screen.getByRole('navigation', { name: 'Main' });
    // The room at the edge and between the controls is a part of the measure
    expect(main).toHaveClass('flex-wrap', 'max-md:justify-end', 'max-md:gap-2', 'max-sm:pr-3');
    expect(main).not.toHaveClass('max-md:flex-nowrap');
    // Only the mark counts for the row, not the word beside it, and the room beside the word is no part of the link
    expect(main.firstElementChild).toHaveClass('max-md:grow', 'max-md:basis-7', 'max-md:min-w-0');
    expect(within(main).getByRole('link', { name: 'Knowii home' })).toHaveClass('max-md:w-fit', 'max-md:max-w-[calc(100%+1rem)]');
    // Each control goes to the second row alone
    expect(main.lastElementChild).toHaveClass('max-md:contents');
  });

  it('have the icon with three bars for the spaces of a community only', () => {
    const sources = import.meta.glob<string>(['../**/*.tsx', '!../**/*.spec.tsx', '!../**/*.stories.tsx'], {
      query: '?raw',
      import: 'default',
      eager: true,
    });
    const files = Object.entries(sources).filter(([, source]) =>
      /\b(FaBars\w*|FaAlign\w+|FaGripLines|\w+Menu|\w*Hamburger\w*)\b[^;]*from 'react-icons\//.test(source),
    );

    expect(files.map(([file]) => file)).toEqual(['../Components/Spaces/CommunityShell.tsx']);
  });
});

describe('the search of a community in the header (#123)', () => {
  const link = () => screen.queryByRole('link', { name: 'Search' });
  afterEach(() => {
    page.community = undefined;
    page.url = '/community/tests';
    page.user = ada;
  });

  it('opens the search of the community that shows, for its members only', () => {
    page.user = ada;
    page.community = { slug: 'garden', is_member: true };
    renderLayout();
    // On a phone, the magnifier alone, in a target of 44 px: the name stays
    expect(link()).toHaveAttribute('href', '/search.index');
    expect(link()).toHaveClass('max-md:size-11');
    expect(within(link() as HTMLElement).getByText('Search')).toHaveClass('max-md:hidden');
    expect(link()).not.toHaveAttribute('aria-current');
  });

  it('says on the search page that it is open', () => {
    page.user = ada;
    page.community = { slug: 'garden', is_member: true };
    page.url = '/search.index?query=note';
    renderLayout();
    expect(link()).toHaveAttribute('aria-current', 'page');
  });

  it.each([
    ['a visitor of a public community', null, { slug: 'garden', is_member: false }],
    ['a person who is not a member', ada, { slug: 'garden', is_member: false }],
    ['a member who did not verify their address', { ...ada, email_verified_at: null }, { slug: 'garden', is_member: true }],
    ['a page of no community', ada, undefined],
    ['a page that does not say who is a member', ada, { slug: 'garden' }],
  ])('is not there for %s', (_who, user, community) => {
    page.user = user;
    page.community = community;
    renderLayout();
    expect(link()).toBeNull();
  });
});

describe('the tab of the browser (#1580)', () => {
  it.each([
    ['a visitor', null],
    ['a member', ada],
  ])('has the title that the page gives, not its last step in the path, for %s', (_who, user) => {
    page.user = user;
    render(
      <AppDataProvider>
        <AppLayout browserPageTitle="Weekly review - Office hours - Garden" breadcrumbItems={[{ label: 'Weekly review' }]}>
          <p>Content</p>
        </AppLayout>
      </AppDataProvider>,
    );

    expect(page.tab).toBe('Weekly review - Office hours - Garden');
  });
});

describe('the header of a person who did not verify their address (#1580)', () => {
  const eve = { cuid: 'u9', name: 'Eve', email: 'eve@example.com', avatar_url: null, time_zone: null, email_verified_at: null };
  const renderSettings = () =>
    render(
      <AppDataProvider>
        <AppLayout
          browserPageTitle="Account settings"
          breadcrumbHome={{ label: 'Home', href: '/dashboard' }}
          breadcrumbItems={[{ label: 'Account settings' }]}
        >
          <p>Content</p>
        </AppLayout>
      </AppDataProvider>,
    );

  beforeEach(() => {
    page.user = eve;
    page.hasPrograms = true;
  });
  afterEach(() => {
    page.hasPrograms = undefined;
    page.hasEmailVerification = true;
    vi.restoreAllMocks();
  });

  it('asks nothing about the time zone and saves none: the API of the account does not open for them', () => {
    const setTimeZone = vi.spyOn(knowiiApiClient.users, 'setTimeZone').mockResolvedValue({ ok: true, message: '', data: null } as never);
    resetTimeZoneAsk();
    renderSettings();
    expect(setTimeZone).not.toHaveBeenCalled();

    cleanup();
    // An account with a zone, in a browser with another one
    page.user = { ...eve, time_zone: 'Pacific/Auckland' };
    renderSettings();
    expect(screen.queryByText(/Show times in/)).toBeNull();
  });

  it('leads only to pages that open for them: the start page and the pages of a member send them to the check of the address', async () => {
    const count = vi.spyOn(knowiiApiClient.notifications, 'count');
    renderSettings();

    expect(screen.queryByRole('link', { name: 'Knowii home' })).toBeNull();
    expect(screen.getByRole('link', { name: 'Knowii home page' })).toHaveAttribute('href', '/');
    // The path leads to the same page as the logo, also on a phone: "Home" is not in the header
    const home = within(screen.getByRole('navigation', { name: 'Breadcrumb' })).getByRole('link', { name: 'Home' });
    expect(home).toHaveAttribute('href', '/');
    expect(home.closest('[data-slot="title-bar"]')).not.toHaveClass('max-md:not-has-[[data-slot=title-bar-end]>*]:hidden');
    // No bell, and no request for its number
    expect(screen.queryByRole('button', { name: /^Notifications/ })).toBeNull();
    expect(count).not.toHaveBeenCalled();

    const menu = await openUserMenu();
    expect([...menu.querySelectorAll('[role="menuitem"]')].map((entry) => [entry.textContent, entry.getAttribute('href')])).toEqual([
      ['Account settings', '/profile.show'],
      ['Help', '/help.show'],
      // It sends a request, it opens no page
      ['Log out', null],
    ]);
    // Whole with large text too: "Notifications" and "Notification settings" start alike
    expect(within(menu).getByText('Account settings')).not.toHaveClass('truncate');
  });

  it('keeps the theme in the bar, as for a visitor, and no way to sign in', () => {
    renderSettings();

    expect(within(screen.getByRole('navigation', { name: 'Main' })).getByRole('button', { name: /theme/ })).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Sign in' })).toBeNull();
  });

  it('is the header of a member on an instance that does not check the addresses', () => {
    page.hasEmailVerification = false;
    vi.spyOn(knowiiApiClient.notifications, 'count').mockResolvedValue({ ok: true, message: '', data: { count: 0, messages: 0 } });
    renderSettings();

    expect(screen.getByRole('link', { name: 'Knowii home' })).toHaveAttribute('href', '/dashboard');
    expect(screen.getByRole('button', { name: /^Notifications/ })).toBeInTheDocument();
  });
});

describe('the theme in the user menu (#1580)', () => {
  afterEach(() => {
    document.documentElement.removeAttribute('data-theme');
    window.localStorage.clear();
  });

  it('changes with one entry that says what a press does, and the focus goes back to the button of the menu', async () => {
    document.documentElement.setAttribute('data-theme', 'light');
    page.user = ada;
    renderLayout();
    await openUserMenu();

    // The look of the other entries: 44 px on a phone, and a fill under the cursor of the keyboard
    expect(screen.getByRole('menuitem', { name: 'Use the dark theme' })).toHaveClass('max-md:min-h-11', 'data-focus:bg-overlay/10');
    await userEvent.click(screen.getByRole('menuitem', { name: 'Use the dark theme' }));

    expect(document.documentElement).toHaveAttribute('data-theme', 'dark');
    await waitFor(() => expect(screen.queryByRole('menu')).toBeNull());
    await waitFor(() => expect(screen.getByRole('button', { name: /^Open the user menu/ })).toHaveFocus());
    await openUserMenu();
    expect(screen.getByRole('menuitem', { name: 'Use the light theme' })).toBeInTheDocument();
    expect(screen.queryByRole('menuitem', { name: 'Use the dark theme' })).toBeNull();
  });
});

describe('the entries of the user menu (#1580)', () => {
  afterEach(() => {
    page.hasPrograms = undefined;
    page.hasApiFeatures = true;
    page.url = '/community/tests';
  });

  it.each([
    ['Notifications', '/notifications.index'],
    ['Your events', '/events.index'],
    ['Your programs', '/my-programs.index'],
    ['Your reports', '/user-reports.index'],
    ['Account settings', '/profile.show'],
    ['Notification settings', '/profile.notifications'],
    ['Help', '/help.show'],
  ])('"%s" opens %s, and is the only marked entry there', async (name, href) => {
    page.user = ada;
    page.hasPrograms = true;
    page.url = href;
    renderLayout();
    const entries = within(await openUserMenu()).getAllByRole('menuitem');

    expect(entries.filter((entry) => entry.getAttribute('href') === href).map((entry) => entry.textContent)).toEqual([name]);
    expect(entries.filter((entry) => entry.hasAttribute('aria-current')).map((entry) => entry.textContent)).toEqual([name]);
  });

  it('"Log out" sends a request, it opens no page', async () => {
    page.user = ada;
    // As in main.tsx: the entries are the links of the application
    render(
      <ApplicationToolkitProvider>
        <AppDataProvider>
          <AppLayout browserPageTitle="A space">
            <p>Content</p>
          </AppLayout>
        </AppDataProvider>
      </ApplicationToolkitProvider>,
    );
    await openUserMenu();

    const entry = screen.getByRole('menuitem', { name: 'Log out' });
    expect(entry).toHaveAttribute('href', '/logout');
    expect(entry).toHaveAttribute('method', 'post');
  });

  it('has no "API tokens", also on an instance with the API features: the account settings lead there', async () => {
    page.user = ada;
    page.hasApiFeatures = true;
    renderLayout();

    expect(within(await openUserMenu()).queryByRole('menuitem', { name: 'API tokens' })).toBeNull();
  });
});

describe('"Your programs" in the user menu (#1868, #1580)', () => {
  afterEach(() => {
    page.hasPrograms = undefined;
  });

  it.each([
    ['a person who started one', true],
    ['a person who started none', false],
    ['an instance without programs', undefined],
  ])('is there for %s: %s', async (_who, hasPrograms) => {
    page.user = { cuid: 'u1', name: 'Ada', email: 'ada@example.com', avatar_url: null };
    page.hasPrograms = hasPrograms;
    renderLayout();

    const menu = within(await openUserMenu());
    expect(menu.queryAllByRole('menuitem', { name: 'Your programs' }).map((link) => link.getAttribute('href'))).toEqual(
      hasPrograms ? ['/my-programs.index'] : [],
    );
  });
});

describe('"Skip to content" (#1598)', () => {
  it.each([
    ['a visitor', null],
    ['a member', { cuid: 'u1', name: 'Ada', email: 'ada@example.com', avatar_url: null }],
  ])('is the first stop of the keyboard for %s, before the bars', async (_who, user) => {
    page.user = user;
    renderLayout();

    await userEvent.tab();

    expect(screen.getByRole('link', { name: 'Skip to content' })).toHaveFocus();
  });
});

describe('the bars of the page on a phone (#1873)', () => {
  // jsdom has no layout: the classes are what a test can see
  it.each([
    ['Knowii home page', ['max-md:min-h-11', 'max-md:min-w-11']],
    ['Sign in', ['max-md:h-11']],
    ['Sign up', ['max-md:h-11']],
  ])('gives the link "%s" of a visitor 44 px', (name, classes) => {
    page.user = null;
    renderLayout();

    expect(screen.getAllByRole('link', { name })[0]).toHaveClass(...classes);
    expect(screen.getByRole('button', { name: /theme/ })).toHaveClass('max-md:size-11');
    // With large text, "Sign up" goes to a second line, not over the edge
    expect(screen.getByRole('navigation', { name: 'Main' }).lastElementChild).toHaveClass('flex-wrap');
  });

  function Probe() {
    const bar = use(TitleBarEndContext);
    return bar?.end ? createPortal(<button type="button">At the end</button>, bar.end) : null;
  }

  it('has a title bar of one row: the path, the page actions, then the place of the content', () => {
    page.user = { cuid: 'u1', name: 'Ada', email: 'ada@example.com', avatar_url: null };
    render(
      <AppDataProvider>
        <AppLayout
          browserPageTitle="A space"
          breadcrumbHome={{ label: 'Home', href: '/dashboard' }}
          breadcrumbItems={[{ label: 'Tests', href: '/community/tests' }, { label: 'A space' }]}
          pageActions={<a href="/settings">Settings</a>}
          titleInContent
        >
          <Probe />
        </AppLayout>
      </AppDataProvider>,
    );

    const path = screen.getByRole('navigation', { name: 'Breadcrumb' });
    const action = screen.getByRole('link', { name: 'Settings' });
    const end = screen.getByRole('button', { name: 'At the end' });
    // On a phone, the bar of a page with one step stays for it: `AppLayout` looks for this mark
    expect(end.parentElement).toHaveAttribute('data-slot', 'title-bar-end');
    expect(path.compareDocumentPosition(action)).toBe(Node.DOCUMENT_POSITION_FOLLOWING);
    expect(action.compareDocumentPosition(end)).toBe(Node.DOCUMENT_POSITION_FOLLOWING);
    expect(end.compareDocumentPosition(screen.getByRole('main'))).toBe(Node.DOCUMENT_POSITION_FOLLOWING);
    // Under `sm` the row has no room for the actions: the drawer of the spaces has them
    expect(action.parentElement).toHaveClass('max-sm:hidden', 'max-md:[&>*]:h-11');
    // The page says that it shows its own title
    expect(within(path).getByText('A space').closest('li')).toHaveClass('max-md:sr-only');
  });

  it.each([
    ['the initials', null],
    ['a picture, or the initials when it cannot load', '/avatars/ada.webp'],
  ])('names the user menu with the initials of the person, for %s', (_shows, avatar) => {
    page.user = { cuid: 'u1', name: 'Ada Lovelace', email: 'ada@example.com', avatar_url: avatar };
    renderLayout();

    // The rule "label-content-name-mismatch" of axe sees no text without a layout, so it cannot fail here. The initials stand
    // outside parentheses, which axe and WCAG 2.5.3 do not count
    expect(screen.getByRole('button', { name: 'Open the user menu, AL' })).toBeInTheDocument();
  });

  it('has the page actions in a landmark, and none without actions', async () => {
    page.user = { cuid: 'u1', name: 'Ada', email: 'ada@example.com', avatar_url: null };
    const layout = (pageActions: ReactElement | null) => (
      <AppDataProvider>
        <AppLayout browserPageTitle="A space" breadcrumbItems={[{ label: 'A space' }]} pageActions={pageActions}>
          <p>Content</p>
        </AppLayout>
      </AppDataProvider>
    );
    const { rerender } = render(layout(<a href="/about">About</a>));

    const actions = screen.getByRole('region', { name: 'Page actions' });
    expect(within(actions).getByRole('link', { name: 'About' })).toBeInTheDocument();
    const { violations } = await axe.run(document.body, { runOnly: ['region', 'landmark-unique'] });
    expect(violations).toEqual([]);

    rerender(layout(null));
    expect(screen.queryByRole('region', { name: 'Page actions' })).toBeNull();
  });

  it('has one landmark with the name "Notifications": the open panel of the bell, beside the messages of the page', async () => {
    page.user = { cuid: 'u1', name: 'Ada', email: 'ada@example.com', avatar_url: null };
    render(
      <AppDataProvider>
        <AppLayout browserPageTitle="A space">
          <p>Content</p>
        </AppLayout>
        <Toaster />
      </AppDataProvider>,
    );
    await userEvent.click(screen.getByRole('button', { name: /^Notifications/ }));

    expect(await screen.findAllByRole('region', { name: 'Notifications' })).toHaveLength(1);
    expect(screen.getByRole('region', { name: 'Status messages' })).toBeInTheDocument();
    const { violations } = await axe.run(document.body, { runOnly: ['region', 'landmark-unique'] });
    expect(violations).toEqual([]);
  });

  it.each([/^Open the user menu/, /^Notifications/])('gives the button %s 44 px', (name) => {
    page.user = { cuid: 'u1', name: 'Ada', email: 'ada@example.com', avatar_url: null };
    renderLayout();

    expect(screen.getByRole('button', { name })).toHaveClass('max-md:size-11');
  });
});

function renderBreadcrumb() {
  render(
    <AppDataProvider>
      <AppLayout
        browserPageTitle="A space"
        breadcrumbHome={{ label: 'Home', href: '/dashboard' }}
        breadcrumbItems={[{ label: 'Tests', href: '/community/tests' }, { label: 'A space' }]}
      >
        <p>Content</p>
      </AppLayout>
    </AppDataProvider>,
  );
}

describe('AppLayout for a member (#1476)', () => {
  afterEach(() => {
    vi.restoreAllMocks();
    page.catchUp = null;
  });

  const member = { cuid: 'u1', name: 'Ada', email: 'ada@example.com', avatar_url: null, time_zone: 'UTC' };

  it.each([[null], [{ since: '2026-11-01' }]])(
    'has the page "Notifications" first in the user menu, by its name, with the date %o',
    async (catchUp) => {
      page.user = member;
      page.catchUp = catchUp;
      vi.spyOn(knowiiApiClient.notifications, 'count').mockResolvedValue({ ok: true, message: '', data: { count: 0, messages: 0 } });
      renderLayout();

      await openUserMenu();

      expect(screen.getAllByRole('menuitem')[0]).toHaveAccessibleName('Notifications');
      expect(screen.getByRole('menuitem', { name: 'Notifications' })).toHaveAttribute('href', '/notifications.index');
      // The card after an absence stays on the pages (#1476); the menu has one name for the page
      expect(screen.queryByRole('menuitem', { name: 'Catch up' })).toBeNull();
    },
  );

  it('removes every text that the member did not send, and only theirs, when "Log out" starts (#1622, #1421)', async () => {
    page.user = member;
    vi.spyOn(knowiiApiClient.notifications, 'count').mockResolvedValue({ ok: true, message: '', data: { count: 0, messages: 0 } });
    const text = { fields: { title: 'Draft', body: 'Not sent' }, changedAt: Date.now(), base: null };
    writeKeptText({ account: 'u1', kind: 'post', place: 's1' }, text);
    writeKeptText({ account: 'u1', kind: 'page', place: 'p1' }, text);
    writeKeptText({ account: 'u2', kind: 'post', place: 's1' }, text);
    keepFilmPlace('u1', 'f1', 500, 3600);
    keepFilmPlace('u2', 'f1', 500, 3600);
    renderLayout();

    await userEvent.click(screen.getByRole('button', { name: /^Open the user menu/ }));
    await userEvent.click(await screen.findByRole('menuitem', { name: 'Log out' }));
    // The click alone removes nothing: a page with unsaved changes can stop the log out before it starts (LeaveGuard)
    expect(readKeptText({ account: 'u1', kind: 'post', place: 's1' })).not.toBeNull();
    // Another visit that starts removes nothing
    startVisit('get', '/logout');
    startVisit('post', '/community/tests');
    expect(readKeptText({ account: 'u1', kind: 'post', place: 's1' })).not.toBeNull();

    startVisit('post', '/logout');

    expect(readKeptText({ account: 'u1', kind: 'post', place: 's1' })).toBeNull();
    expect(readKeptText({ account: 'u1', kind: 'page', place: 'p1' })).toBeNull();
    expect(readKeptText({ account: 'u2', kind: 'post', place: 's1' })).not.toBeNull();
    // Its places in films go too (#1937)
    expect(readFilmPlace('u1', 'f1')).toBeNull();
    expect(readFilmPlace('u2', 'f1')).toBe(500);
    window.localStorage.clear();
  });

  it('leaves the page after "Log out" without a question of the browser: the session is over (#1595)', () => {
    function Draft() {
      useAskBeforeReload(true);
      return null;
    }
    const reload = () => {
      const event = new Event('beforeunload', { cancelable: true });
      window.dispatchEvent(event);
      return event.defaultPrevented;
    };
    // The router leaves by a full load of the address that the server gives
    const leaves = () => {
      for (const { callback } of routerListeners.filter((listener) => listener.type === 'location')) {
        (callback as () => void)();
      }
    };
    page.user = member;
    vi.spyOn(knowiiApiClient.notifications, 'count').mockResolvedValue({ ok: true, message: '', data: { count: 0, messages: 0 } });
    render(
      <AppDataProvider>
        <AppLayout browserPageTitle="A space">
          <Draft />
        </AppLayout>
      </AppDataProvider>,
    );

    // Another visit that ends with a full load can lose the words: the browser asks
    startVisit('get', '/community/tests');
    leaves();
    expect(reload()).toBe(true);

    // "Log out" can fail: the words stay safe until its answer
    startVisit('post', '/logout');
    expect(reload()).toBe(true);
    leaves();
    expect(reload()).toBe(false);
  });

  it('has three groups of entries: the pages of the person, their settings, "Log out" (#1580)', async () => {
    page.user = member;
    page.hasPrograms = true;
    vi.spyOn(knowiiApiClient.notifications, 'count').mockResolvedValue({ ok: true, message: '', data: { count: 0, messages: 0 } });
    renderLayout();

    await userEvent.click(screen.getByRole('button', { name: /^Open the user menu/ }));

    const entry = await screen.findByRole('menuitem', { name: 'Your events' });
    expect(entry).toHaveAttribute('href', '/events.index');
    expect(entry).not.toHaveAttribute('aria-current');
    const menu = screen.getByRole('menu');
    expect([...menu.querySelectorAll('[role="menuitem"], [role="separator"]')].map((item) => item.textContent)).toEqual([
      // Under the name of the person
      '',
      'Notifications',
      'Your events',
      'Your programs',
      'Your reports',
      '',
      'Account settings',
      'Notification settings',
      expect.stringMatching(/^Use the (dark|light) theme$/),
      'Help',
      '',
      'Log out',
    ]);
    page.hasPrograms = undefined;
  });

  it('gives the room to the entries in a low window: the name of the person at the top of the menu goes away', async () => {
    page.user = member;
    renderLayout();

    const menu = await openUserMenu();

    expect(within(menu).getByText('ada@example.com').closest('[data-slot="menu-header"]')).toHaveClass('[@media(height<30rem)]:hidden');
    expect(menu.querySelector('[role="separator"]')).toHaveClass('[@media(height<30rem)]:hidden');
    // A border, not a fill: it shows with forced colors too
    expect(menu.querySelector('[role="separator"]')).toHaveClass('border-t');
    // With large text, the menu is never wider than the window
    expect(menu).toHaveClass('min-w-[min(16rem,calc(100vw-1rem))]');
    // Nor is it as wide as a long name
    expect(menu.querySelector('[data-slot="menu-header"]')).toHaveClass('max-w-72');
  });

  it('gives "Your events" to every account, and marks it on its page and on its past list (#1515)', async () => {
    page.user = member;
    vi.spyOn(knowiiApiClient.notifications, 'count').mockResolvedValue({ ok: true, message: '', data: { count: 0, messages: 0 } });
    for (const url of ['/events.index', '/events.index?scope=past']) {
      page.url = url;
      const { unmount } = render(
        <AppDataProvider>
          <AppLayout browserPageTitle="Your events">
            <p>Content</p>
          </AppLayout>
        </AppDataProvider>,
      );

      await userEvent.click(screen.getByRole('button', { name: /^Open the user menu/ }));

      const entry = await screen.findByRole('menuitem', { name: 'Your events' });
      expect(entry).toHaveAttribute('aria-current', 'page');
      // The look of the open page in every navigation (NavItem, #1579)
      expect(entry).toHaveClass('bg-overlay/15', 'font-bold');
      expect(screen.getByRole('menuitem', { name: 'Account settings' })).not.toHaveClass('font-bold');
      unmount();
    }
    page.url = '/community/tests';
  });
});

describe('AppLayout with a message of the server (#1396)', () => {
  afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
    page.flash = {};
  });

  function renderWithToaster() {
    render(
      <AppDataProvider>
        <AppLayout browserPageTitle="A space">
          <p>Content</p>
        </AppLayout>
        <Toaster />
      </AppDataProvider>,
    );
  }

  it('keeps a message that stays until it is closed, in a status region, without moving the focus', async () => {
    vi.useFakeTimers();
    page.user = null;
    page.flash = { banner: 'Welcome to Atlas Garden. You are hidden.', bannerStyle: 'success', bannerSticky: true };
    renderWithToaster();
    const focused = document.activeElement;

    act(() => vi.advanceTimersByTime(60_000));

    const toast = screen.getByRole('status');
    expect(toast).toHaveTextContent('Welcome to Atlas Garden. You are hidden.');
    expect(document.activeElement).toBe(focused);

    vi.useRealTimers();
    await userEvent.click(screen.getByRole('button', { name: 'Dismiss notification' }));
    expect(screen.queryByText('Welcome to Atlas Garden. You are hidden.')).toBeNull();
  });

  it('shows the link of a message under it (#1795)', () => {
    page.user = null;
    page.flash = {
      banner: 'Welcome to Atlas Garden. You are hidden.',
      bannerStyle: 'success',
      bannerSticky: true,
      bannerAction: { label: 'Open the member list setting', href: '/user/profile#member-list' },
    };
    renderWithToaster();

    expect(screen.getByRole('link', { name: 'Open the member list setting' })).toHaveAttribute('href', '/user/profile#member-list');
  });

  it('lets a short message go after its time', () => {
    vi.useFakeTimers();
    page.user = null;
    page.flash = { banner: 'Welcome to Atlas Garden', bannerStyle: 'success' };
    renderWithToaster();

    act(() => vi.advanceTimersByTime(1000));
    expect(screen.getByRole('status')).toHaveTextContent('Welcome to Atlas Garden');

    act(() => vi.advanceTimersByTime(8000));
    expect(screen.queryByText('Welcome to Atlas Garden')).toBeNull();
  });

  it.each([
    ['info', 'text-primary'],
    ['success', 'text-success'],
    ['danger', 'text-danger-text'],
  ] as const)('gives a message of the server its style: %s', (bannerStyle, color) => {
    page.user = null;
    page.flash = { banner: 'This program is not here now.', bannerStyle };
    renderWithToaster();

    const message = screen.getByText('This program is not here now.').closest('li, [role]');
    expect(message?.querySelector('svg')).toHaveClass(color);
  });

  it('keeps a message in the window, above the message field, on a page that fills a small screen (#1582)', async () => {
    page.user = null;
    page.flash = { banner: 'Could not join', bannerStyle: 'danger', bannerSticky: true };
    render(
      <AppDataProvider>
        <AppLayout browserPageTitle="A chat" fillsScreen>
          <p role="alert">The chat did not load</p>
        </AppLayout>
        <Toaster />
      </AppDataProvider>,
    );

    const messages = screen.getByRole('region', { name: 'Status messages' });
    await waitFor(() => expect(within(messages).getByRole('alert')).toHaveTextContent('Could not join'));
    expect(screen.getByText('The chat did not load')).toBeInTheDocument();
    // The style sheet gives the variable for this selector (styles.spec.ts); the messages read it
    expect(document.documentElement.matches(':root:has([data-fills-screen])')).toBe(true);
    expect(messages).toHaveClass('fixed', 'bottom-[var(--toaster-bottom,1rem)]');
  });
});

describe('AppLayout for a chat (#1582)', () => {
  afterEach(() => {
    page.user = null;
  });

  it('gives the content the height that is left on a small screen, and hides the footer there', () => {
    page.user = null;
    page.flash = {};
    render(
      <AppDataProvider>
        <AppLayout browserPageTitle="A chat" fillsScreen>
          <p>Content</p>
        </AppLayout>
      </AppDataProvider>,
    );

    const main = screen.getByRole('main');
    expect(main).toHaveClass('fill-screen-part');
    expect(main.parentElement).toHaveClass('max-md:h-dvh');
    expect(screen.getByRole('contentinfo').closest('.max-md\\:hidden')).not.toBeNull();
  });

  it('keeps the height and the footer of the other pages', () => {
    page.user = null;
    renderLayout();

    const main = screen.getByRole('main');
    expect(main).not.toHaveClass('fill-screen-part');
    expect(main.parentElement).not.toHaveClass('max-md:h-dvh');
    expect(screen.getByRole('contentinfo').closest('.max-md\\:hidden')).toBeNull();
    expect(document.documentElement.matches(':root:has([data-fills-screen])')).toBe(false);
  });
});

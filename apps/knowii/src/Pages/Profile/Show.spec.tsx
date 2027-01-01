import { beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import type * as Common from '@knowii/common';
import type { BreadcrumbItem } from '@/Components/ui';
import { eventsPagination, ownRecordingFixture } from '@/test-utils/events';
import { AccountTabs } from './Partials/AccountTabs';
import UserProfile from './Show';

const page = vi.hoisted(() => ({ url: '/profile.show', props: {} as Record<string, unknown> }));
vi.mock('@knowii/common', async (importOriginal) => ({ ...(await importOriginal<typeof Common>()), useTypedPage: () => page }));
vi.mock('ziggy-js', () => ({ useRoute: () => (name: string) => `/${name}` }));
vi.mock('@/Components/BreadcrumbHome', () => ({ breadcrumbHome: () => ({ label: 'Home', href: '/dashboard' }) }));
vi.mock('@/Layouts/AppLayout', () => ({
  default: ({ browserPageTitle, breadcrumbItems, children }: LayoutProps) => (
    <div data-testid="layout" data-tab={browserPageTitle} data-path={breadcrumbItems.map((step) => step.label).join(' > ')}>
      {children}
    </div>
  ),
}));
// Each part has a spec of its own
const part = vi.hoisted(() => (name: string) => ({ default: () => <section aria-label={name} /> }));
vi.mock('./Partials/UpdateProfileInformationForm', () => part('Profile information'));
vi.mock('./Partials/UpdateAvatarForm', () => part('Avatar'));
vi.mock('./Partials/OnlineStatusForm', () => part('Online status'));
vi.mock('./Partials/MemberListForm', () => part('Member list'));
vi.mock('./Partials/RecordingsList', () => part('Recordings'));
vi.mock('./Partials/UpdatePasswordForm', () => part('Password'));
vi.mock('./Partials/TwoFactorAuthenticationForm', () => part('Two factors'));
vi.mock('./Partials/LogoutOtherBrowserSessionsForm', () => part('Sessions'));
vi.mock('./Partials/DeleteUserForm', () => ({
  default: ({ openRequests }: { openRequests?: number }) => <section aria-label="Delete the account">{openRequests}</section>,
}));

interface LayoutProps {
  browserPageTitle: string;
  breadcrumbItems: BreadcrumbItem[];
  children: React.ReactNode;
}

const VERIFIED = '2026-11-09T10:00:00Z';

beforeEach(() => {
  page.url = '/profile.show';
  page.props = {
    auth: { user: { cuid: 'u1', name: 'Ada', avatar_url: null, email_verified_at: VERIFIED } },
    jetstream: { hasEmailVerification: true, hasApiFeatures: true, hasAccountDeletionFeatures: true, canUpdatePassword: true },
  };
});

const notVerified = () => {
  page.props['auth'] = { user: { cuid: 'u1', name: 'Ada', avatar_url: null, email_verified_at: null } };
};
const renderPage = () => render(<UserProfile confirmsTwoFactorAuthentication={false} sessions={[]} />);

describe('the page "Account settings" (#1580)', () => {
  it('has one name: the tab, the path and the title', () => {
    renderPage();

    expect(screen.getByRole('heading', { level: 1, name: 'Account settings' })).toBeInTheDocument();
    expect(screen.getByTestId('layout')).toHaveAttribute('data-tab', 'Account settings');
    expect(screen.getByTestId('layout')).toHaveAttribute('data-path', 'Account settings');
  });

  it('has a place for "See your recordings" that takes the focus, only for a person who said yes once (#1941)', () => {
    const { container, unmount } = renderPage();
    expect(container.querySelector('#recordings')).toBeNull();
    unmount();
    const first = { items: [], pagination: eventsPagination(null, 0) };
    const { container: withYes } = render(<UserProfile confirmsTwoFactorAuthentication={false} sessions={[]} recordings={first} />);
    expect(withYes.querySelector('#recordings')).toHaveAttribute('tabindex', '-1');
  });

  it('gives the last part the number of requests without an answer: they go with the account (#1941)', () => {
    render(<UserProfile confirmsTwoFactorAuthentication={false} sessions={[]} openReplayRequests={2} />);
    expect(screen.getByRole('region', { name: 'Delete the account' })).toHaveTextContent('2');
  });

  it('leads to the API tokens from its last part', () => {
    renderPage();

    const last = screen.getByRole('heading', { level: 2, name: 'API tokens' });
    const link = screen.getByRole('link', { name: 'See your API tokens' });
    expect(link).toHaveAttribute('href', '/api-tokens.index');
    // After "Delete the account", the last part before
    expect(
      screen.getByRole('region', { name: 'Delete the account' }).compareDocumentPosition(last) & Node.DOCUMENT_POSITION_FOLLOWING,
    ).toBeTruthy();
  });

  it.each([
    ['an instance without the API features', () => (page.props['jetstream'] = { hasEmailVerification: true, hasApiFeatures: false })],
    ['a person who did not verify their address: the page does not open for them', notVerified],
  ])('does not name the API tokens on or for %s', (_who, change) => {
    change();
    renderPage();

    expect(screen.queryByText('API tokens')).toBeNull();
    expect(screen.queryByRole('link', { name: 'See your API tokens' })).toBeNull();
  });
});

describe('the parts of the page for a person who did not verify their address (#1580)', () => {
  const parts = () => screen.getAllByRole('region').map((region) => region.getAttribute('aria-label'));

  it('are the ones that the server answers for them', () => {
    page.props['jetstream'] = { ...(page.props['jetstream'] as object), canUpdateProfileInformation: true };
    const { unmount } = renderPage();
    expect(parts()).toEqual(expect.arrayContaining(['Avatar', 'Profile information', 'Online status', 'Member list', 'Password']));
    // Only a person who said yes to a recording has this part (#1941)
    expect(parts()).not.toContain('Recordings');
    unmount();
    const recordings = { items: [ownRecordingFixture()], pagination: eventsPagination(null, 1) };
    const { unmount: close } = render(<UserProfile confirmsTwoFactorAuthentication={false} sessions={[]} recordings={recordings} />);
    expect(parts()).toContain('Recordings');
    close();

    notVerified();
    // Also with the rows of the server: the button of each row does not work for them
    render(<UserProfile confirmsTwoFactorAuthentication={false} sessions={[]} recordings={recordings} />);
    expect(parts()).toEqual(['Profile information', 'Password', 'Sessions', 'Delete the account']);
  });
});

describe('the two pages of the settings of an account (#1580)', () => {
  const tabs = () =>
    within(screen.getByRole('navigation', { name: 'Settings of your account' }))
      .getAllByRole('link')
      .map((link) => [link.textContent, link.getAttribute('href'), link.getAttribute('aria-current')]);

  it.each([
    ['/profile.show', 'page', null],
    ['/profile.notifications?space=s1', null, 'page'],
  ])('are one press from each other: at %s the open one is marked', (url, account, notifications) => {
    page.url = url;
    render(<AccountTabs />);

    expect(tabs()).toEqual([
      ['Account settings', '/profile.show', account],
      ['Notification settings', '/profile.notifications', notifications],
    ]);
  });

  it('stand on both pages', () => {
    renderPage();
    expect(tabs()).toHaveLength(2);
  });

  it('are not there for a person who did not verify their address: the second page does not open for them', () => {
    notVerified();
    renderPage();

    expect(screen.queryByRole('navigation', { name: 'Settings of your account' })).toBeNull();
    // Without the check of the addresses on the instance, both pages open
    page.props['jetstream'] = { hasEmailVerification: false };
    renderPage();
    expect(tabs()).toHaveLength(2);
  });
});

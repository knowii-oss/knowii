import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { App, http, router } from '@inertiajs/react';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { ApplicationToolkitProvider } from '@/Components/ApplicationToolkit';
import { PageOfAddress } from '@/Components/PageOfAddress';
import UserProfile from './Show';

/*
 * The words of the profile form on the whole page "Account settings" (#1580), with the real router and the real header: only the network
 * is replaced. The specs of the parts replace the router, so they do not see what a form of the page does while the question is open.
 */
vi.mock('ziggy-js', () => ({ useRoute: () => (name: string) => `/${name}` }));
const axiosMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));
vi.mock('axios', () => ({ default: axiosMock }));

const DAY = '2026-11-01T10:00:00Z';
const ada = {
  cuid: 'u1',
  name: 'Ada',
  email: 'ada@example.com',
  username: 'ada',
  avatar_url: null,
  two_factor_enabled: false,
  two_factor_confirmed_at: null,
  email_verified_at: DAY,
  created_at: DAY,
  pending_email: null,
  pending_email_requested_at: null,
};
const waiting = { ...ada, pending_email: 'ada.new@example.com', pending_email_requested_at: DAY };
// An account without a password, connected to the provider of the instance
const PROVIDER = {
  accountHasPassword: false,
  actionProof: { kind: 'sign_in', label: 'Example account', proved_until: null, error: null, status: null },
  accountDeletion: { proof: 'sign_in', two_factor: false, label: 'Example account', confirmed_until: null, error: null, status: null },
};

// What the server gives for the page, now
let given: Record<string, unknown> = {};
const pageOf = (component: string, url: string) => ({
  component,
  url,
  version: 'v',
  flash: {},
  rescuedProps: [],
  rememberedState: {},
  props: {
    errors: {},
    features: [],
    legalPages: [],
    auth: { user: ada },
    oidc: { label: 'Example account', error: null, status: null },
    userProfile: { name: 'Ada', username: 'ada', headline: null, bio: null, location: null, phone: null, field_visibility: null },
    jetstream: { hasEmailVerification: true, hasAccountDeletionFeatures: true, canUpdateProfileInformation: true, flash: {} },
    confirmsTwoFactorAuthentication: false,
    sessions: [],
    ...given,
  },
});
const PROFILE = () => pageOf('Profile/Show', '/profile.show');
interface Sent {
  method: string;
  url: string;
  headers?: Record<string, string>;
}
const request = vi.fn<(sent: Sent) => Promise<unknown>>();
// The dialog of the deletion reads the communities of the person again (#1910): this opens no page
const readsCommunities = ({ headers }: Sent) => headers?.['X-Inertia-Partial-Data'] === 'ownedCommunities,ownReplays,openReplayRequests';
const sent = () =>
  request.mock.calls
    .filter(([one]) => !readsCommunities(one))
    .map(([{ method, url }]) => `${method} ${new URL(url, window.location.origin).pathname}`);
const settle = () => act(() => new Promise((resolve) => setTimeout(resolve, 40)));

beforeAll(() => http.setClient({ request } as never));
beforeEach(() => {
  given = {};
  axiosMock.get.mockReset().mockResolvedValue({ data: { confirmed: true, proved_until: null } });
  axiosMock.post.mockReset().mockResolvedValue({ data: {} });
  request.mockReset().mockImplementation(({ method, url }) => {
    const path = new URL(url, window.location.origin).pathname;
    const page = method === 'get' && path !== '/profile.show' ? pageOf('Other', path) : PROFILE();
    return Promise.resolve({ status: 200, headers: { 'x-inertia': 'true' }, data: JSON.stringify(page) });
  });
  Object.defineProperty(globalThis, 'route', { value: (name: string) => `/${name}`, writable: true, configurable: true });
  vi.spyOn(knowiiApiClient.notifications, 'count').mockResolvedValue({ ok: true, message: '', data: { count: 0, messages: 0 } });
  vi.spyOn(knowiiApiClient.users, 'setTimeZone').mockResolvedValue({ ok: false, message: '', errors: {} } as never);
});
afterEach(() => vi.restoreAllMocks());

const Other = () => <h1>Another page</h1>;
async function open() {
  window.history.replaceState({}, '', '/profile.show');
  const resolve = (name: string) => (name === 'Profile/Show' ? UserProfile : Other);
  render(
    <ApplicationToolkitProvider>
      <AppDataProvider>
        <App initialPage={PROFILE() as never} initialComponent={UserProfile as never} resolveComponent={resolve as never}>
          {({ renderPage }) => <PageOfAddress>{renderPage()}</PageOfAddress>}
        </App>
      </AppDataProvider>
    </ApplicationToolkitProvider>,
  );
  await settle();
}
const press = async (role: string, name: string | RegExp) => {
  await userEvent.click((await screen.findAllByRole(role, { name })).at(-1) as HTMLElement);
  await settle();
};
const write = async (label: string, words: string) => {
  await userEvent.clear(screen.getByLabelText(label));
  await userEvent.type(screen.getByLabelText(label), words);
};
const question = () => screen.queryByRole('dialog', { name: 'Discard your changes?' });
const browserAsks = () => {
  const event = new Event('beforeunload', { cancelable: true });
  window.dispatchEvent(event);
  return event.defaultPrevented;
};

vi.setConfig({ testTimeout: 30_000 });

describe('the words of the profile form on the page "Account settings" (#1580)', () => {
  it.each([
    ['the deletion', 'Delete my account', () => write('Bio', 'I grow tomatoes')],
    ['a new address', 'Confirm it is you', () => write('Email', 'ada.new@example.com')],
  ])('ask before the page of the sign-in provider opens for %s, and "Keep editing" gives the button back', async (_what, first, change) => {
    given = PROVIDER;
    await open();
    await change();
    await press('button', first);

    // This read asks nothing about the words
    expect(request.mock.calls.filter(([one]) => readsCommunities(one))).toHaveLength(first === 'Delete my account' ? 1 : 0);
    expect(question()).toBeNull();

    await press('button', 'Confirm with Example account');
    expect(question()).toBeInTheDocument();
    expect(sent()).toEqual([]);
    await press('button', 'Keep editing');
    await waitFor(() => expect(question()).toBeNull());

    // The next press works: the first one started nothing
    expect(screen.getByRole('button', { name: 'Confirm with Example account' })).not.toHaveAttribute('aria-busy', 'true');
    await press('button', 'Confirm with Example account');
    await press('button', 'Discard');
    expect(sent()).toHaveLength(1);
  });

  it('ask before "Connect" opens the page of the provider', async () => {
    given = { connectedAccounts: [], hasPassword: true };
    await open();
    await write('Bio', 'I grow tomatoes');

    await press('button', 'Connect Example account');

    expect(question()).toBeInTheDocument();
    expect(sent()).toEqual([]);
  });

  it('do not hold a person whose session ended at the fifth wrong password: the sign-in page says why', async () => {
    given = {
      jetstream: { hasEmailVerification: true, canManageTwoFactorAuthentication: true, canUpdateProfileInformation: true, flash: {} },
    };
    await open();
    await write('Bio', 'Words');
    axiosMock.get.mockResolvedValue({ data: { confirmed: false } });
    axiosMock.post.mockRejectedValue({ response: { status: 401, data: {} } });

    await press('button', 'Turn on');
    await userEvent.type(await screen.findByLabelText('Password'), 'wrong');
    await press('button', 'Confirm');

    expect(question()).toBeNull();
    expect(sent()).toEqual(['get /login']);
  });

  it('do not ask again after the question of the deletion', async () => {
    await open();
    await write('Bio', 'I grow tomatoes');
    await press('button', 'Delete my account');
    await userEvent.type(screen.getByLabelText('Enter your password to confirm.'), 'secret');

    await press('button', 'Delete my account');

    expect(question()).toBeNull();
    expect(sent()).toEqual(['delete /current-user.destroy']);
    expect(screen.getByLabelText('Bio')).toHaveValue('I grow tomatoes');
  });

  it('stay without a question when a picture is saved', async () => {
    vi.spyOn(knowiiApiClient.users, 'updateAvatar').mockResolvedValue({ ok: true, message: '', data: {} } as never);
    await open();
    await write('Bio', 'I grow tomatoes');

    await userEvent.upload(document.getElementById('avatar-file') as HTMLInputElement, new File(['x'], 'a.png', { type: 'image/png' }));
    await settle();

    expect(sent()).toEqual(['get /profile.show']);
    expect(question()).toBeNull();
    expect(screen.getByLabelText('Bio')).toHaveValue('I grow tomatoes');
    expect(browserAsks()).toBe(true);
  });

  it('are not in question when only the address of the account is new: its link was opened in another tab', async () => {
    given = { auth: { user: waiting } };
    await open();
    given = { auth: { user: { ...ada, email: 'ada.new@example.com' } } };
    act(() => router.reload({ only: ['auth'] }));
    await settle();
    expect(screen.getByLabelText('Email')).toHaveValue('ada.new@example.com');

    expect(browserAsks()).toBe(false);
    await press('button', 'Reset');
    expect(screen.getByLabelText('Email')).toHaveValue('ada.new@example.com');
    await press('link', 'Knowii home');
    expect(question()).toBeNull();
    expect(screen.getByRole('heading', { name: 'Another page' })).toBeInTheDocument();
  });

  it.each([
    ['the tab', () => press('link', 'Account settings')],
    [
      'the entry of the user menu',
      async () => {
        await press('button', /^Open the user menu/);
        await press('menuitem', 'Account settings');
      },
    ],
  ])('stay, without a question, with %s of the open page', async (_what, go) => {
    await open();
    await write('Bio', 'I grow tomatoes');

    await go();

    expect(question()).toBeNull();
    expect(screen.getByLabelText('Bio')).toHaveValue('I grow tomatoes');
    expect(browserAsks()).toBe(true);
  });

  it('ask for a link that is pressed while the save is on its way: it can be refused', async () => {
    await open();
    await write('Bio', 'I grow tomatoes');
    request.mockImplementationOnce(() => new Promise(() => undefined));
    await press('button', 'Save');

    await press('link', 'Knowii home');

    expect(question()).toBeInTheDocument();
    expect(sent()).toEqual(['put /user-profile-information.update']);
  });

  it.each(['Send the link again', 'Cancel the change'])('keep a new address that is typed when the person presses "%s"', async (name) => {
    given = { auth: { user: waiting } };
    await open();
    await write('Email', 'ada.third@example.com');
    given = { auth: { user: name === 'Cancel the change' ? ada : { ...waiting, pending_email_requested_at: '2026-11-02T10:00:00Z' } } };

    await press('button', name);

    expect(question()).toBeNull();
    expect(screen.getByLabelText('Email')).toHaveValue('ada.third@example.com');
  });
});

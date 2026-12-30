import { beforeAll, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ApiToken, Permission } from '@knowii/common';
import { AppDataProvider } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import type { BreadcrumbItem } from '@/Components/ui';
import { EXPIRED_FORM_ERROR } from '@/Components/LostConnection';
import ApiTokensPage from './Index';

const FAILED = 'We could not delete the token. Try again.';

const routerDelete = vi.fn();
const post = vi.fn();
// The options of the request (onSuccess): a test calls them to answer the request
const postOptions = vi.fn();
const put = vi.fn();

vi.mock('@inertiajs/react', async () => {
  const React = await import('react');
  return {
    router: { delete: (...args: unknown[]) => routerDelete(...args) },
    useForm: (initial: Record<string, unknown>) => {
      const [data, setState] = React.useState(initial);
      return {
        data,
        setData: (key: string, value: unknown) => setState((current) => ({ ...current, [key]: value })),
        post: (url: string, options?: unknown) => {
          post(url, data);
          postOptions(options);
        },
        put: (url: string) => put(url, data),
        reset: () => setState(initial),
        processing: false,
        errors: {},
      };
    },
  };
});
// The status of the confirmation of the password (ADR 0078): confirmed a moment ago, unless a test says otherwise
const axiosGet = vi.fn((_url: string) => Promise.resolve({ data: { confirmed: true } }));
vi.mock('axios', () => ({ default: { get: (url: string) => axiosGet(url), post: vi.fn() } }));
vi.mock('ziggy-js', () => ({ useRoute: () => (name: string, params?: Record<string, unknown>) => `/${name}/${params?.['token'] ?? ''}` }));
vi.mock('@/Layouts/AppLayout', () => ({
  default: ({ breadcrumbItems, children }: { breadcrumbItems: BreadcrumbItem[]; children: React.ReactNode }) => (
    <div>
      <ol aria-label="Path">
        {breadcrumbItems.map((step) => (
          <li key={step.label}>{step.href ? <a href={step.href}>{step.label}</a> : step.label}</li>
        ))}
      </ol>
      {children}
    </div>
  ),
}));

beforeAll(() => {
  // breadcrumbHome() uses the global route() of Ziggy
  Object.defineProperty(globalThis, 'route', { value: (name: string) => `/${name}`, writable: true });
});

const available: Permission[] = ['communities:read', 'resources:create', 'resources:read'];
const extension: ApiToken = {
  id: 7,
  name: 'Extension',
  abilities: ['resources:create'],
  last_used_ago: null,
  created_at: '2026-11-09T10:00:00Z',
  updated_at: '2026-11-09T10:00:00Z',
  expires_at: null,
};
const tokens: ApiToken[] = [extension];

function renderPage(props: Partial<React.ComponentProps<typeof ApiTokensPage>> = {}) {
  render(
    <AppDataProvider>
      <ApiTokensPage tokens={tokens} availablePermissions={available} defaultPermissions={['communities:read']} {...props} />
    </AppDataProvider>,
  );
}

describe('ApiTokensPage', () => {
  it('stands under the account settings, the only page that leads to it (#1580)', () => {
    renderPage();

    const path = within(screen.getByRole('list', { name: 'Path' }));
    expect(path.getAllByRole('listitem').map((step) => step.textContent)).toEqual(['Account settings', 'API tokens']);
    expect(path.getByRole('link', { name: 'Account settings' })).toHaveAttribute('href', '/profile.show/');
  });

  it('names scripts and other tools, not a tool that does not exist yet (#1594)', () => {
    renderPage();

    expect(screen.getByText(/^Scripts and other tools use a token instead of your password\./)).toBeInTheDocument();
    expect(screen.getByLabelText('Name')).toHaveAttribute('placeholder', 'For example: my backup script');
  });

  it('asks for the password before a new token when it was not confirmed a moment ago (ADR 0078)', async () => {
    axiosGet.mockResolvedValueOnce({ data: { confirmed: false } });
    post.mockClear();
    renderPage();

    await userEvent.type(screen.getByLabelText('Name'), 'Script');
    await userEvent.click(screen.getByRole('button', { name: 'Create' }));

    expect(await screen.findByRole('dialog', { name: 'Confirm your password' })).toBeInTheDocument();
    expect(post).not.toHaveBeenCalled();
  });

  it('asks an account without a password for a new sign-in, and says until when it holds after it (ADR 0078)', async () => {
    post.mockClear();
    const { unmount } = render(
      <AppDataProvider>
        <ApiTokensPage
          tokens={tokens}
          availablePermissions={available}
          defaultPermissions={['communities:read']}
          actionProof={{ kind: 'sign_in', label: 'Example account', proved_until: null, error: null, status: null }}
        />
      </AppDataProvider>,
    );

    await userEvent.type(screen.getByLabelText('Name'), 'Script');
    await userEvent.click(screen.getByRole('button', { name: 'Create' }));

    const dialog = await screen.findByRole('dialog', { name: 'Confirm it is you' });
    expect(within(dialog).getByRole('button', { name: 'Confirm with Example account' })).toBeInTheDocument();
    expect(post).not.toHaveBeenCalled();
    unmount();

    const until = new Date(Date.now() + 4 * 60 * 1000).toISOString();
    render(
      <AppDataProvider>
        <ApiTokensPage
          tokens={tokens}
          availablePermissions={available}
          defaultPermissions={['communities:read']}
          actionProof={{ kind: 'sign_in', label: 'Example account', proved_until: until, error: null, status: null }}
        />
      </AppDataProvider>,
    );
    expect(screen.getByRole('status')).toHaveTextContent('You confirmed it is you.');
    await userEvent.type(screen.getByLabelText('Name'), 'Script');
    await userEvent.click(screen.getByRole('button', { name: 'Create' }));
    await waitFor(() =>
      expect(post).toHaveBeenCalledWith('/api-tokens.store/', { name: 'Script', permissions: ['communities:read'], expires_in: '90' }),
    );
  });

  it('creates a token with the chosen permissions (#689)', async () => {
    renderPage();

    expect(screen.getByRole('checkbox', { name: /Read communities/ })).toBeChecked();
    await userEvent.type(screen.getByLabelText('Name'), 'Extension 2');
    await userEvent.click(screen.getByRole('checkbox', { name: /Read communities/ }));
    await userEvent.click(screen.getByRole('checkbox', { name: /Add resources only/ }));
    await userEvent.click(screen.getByRole('button', { name: 'Create' }));

    await waitFor(() =>
      expect(post).toHaveBeenCalledWith('/api-tokens.store/', { name: 'Extension 2', permissions: ['resources:create'], expires_in: '90' }),
    );
  });

  it('puts the focus back in the name field after a token is created, also after its dialog closes (#1618)', async () => {
    postOptions.mockImplementationOnce((options: { onSuccess: (response: unknown) => void }) =>
      options.onSuccess({ props: { jetstream: { flash: { token: 'secret-token' } } } }),
    );
    renderPage();

    const name = screen.getByLabelText('Name');
    await userEvent.type(name, 'Script');
    const create = screen.getByRole('button', { name: 'Create' });
    act(() => create.focus());
    await userEvent.keyboard('{Enter}');

    const dialog = await screen.findByRole('dialog', { name: 'Your new API token' });
    expect(within(dialog).getByText('secret-token')).toBeInTheDocument();
    expect(name).toHaveValue('');
    // The focus left the Create button before it became disabled: the dialog cannot give the focus back to it
    expect(create).toBeDisabled();

    await userEvent.keyboard('{Escape}');
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    await waitFor(() => expect(name).toHaveFocus());
  });

  it('offers an expiry, 90 days by default, and sends the choice (#1267)', async () => {
    renderPage();

    const group = screen.getByRole('radiogroup', { name: 'Expires after' });
    expect(within(group).getByRole('radio', { name: '90 days' })).toBeChecked();
    await userEvent.type(screen.getByLabelText('Name'), 'Script');
    await userEvent.click(within(group).getByRole('radio', { name: 'Never' }));
    await userEvent.click(screen.getByRole('button', { name: 'Create' }));

    await waitFor(() =>
      expect(post).toHaveBeenLastCalledWith('/api-tokens.store/', {
        name: 'Script',
        permissions: ['communities:read'],
        expires_in: 'never',
      }),
    );
  });

  it('shows the deletion of the account as its own choice, off, with one sentence (#1492)', async () => {
    render(
      <AppDataProvider>
        <ApiTokensPage
          tokens={tokens}
          availablePermissions={['communities:read', 'account:delete']}
          defaultPermissions={['communities:read']}
        />
      </AppDataProvider>,
    );

    const choice = screen.getByRole('checkbox', { name: /Delete your account/ });
    expect(choice).not.toBeChecked();
    expect(screen.getByText('Lets this token delete your account for good, with your password. It cannot be undone.')).toBeInTheDocument();
    expect(screen.getByText('account:delete')).toBeInTheDocument();
    await userEvent.type(screen.getByLabelText('Name'), 'Cleaner');
    await userEvent.click(choice);
    await userEvent.click(screen.getByRole('button', { name: 'Create' }));

    await waitFor(() => expect(post).toHaveBeenCalled());
    expect(post).toHaveBeenLastCalledWith('/api-tokens.store/', {
      name: 'Cleaner',
      permissions: ['communities:read', 'account:delete'],
      expires_in: '90',
    });
  });

  it('offers the deletion of a community as its own choice, off by default, with its warning', async () => {
    render(
      <AppDataProvider>
        <ApiTokensPage
          tokens={tokens}
          availablePermissions={['communities:read', 'communities:write', 'communities:delete']}
          defaultPermissions={['communities:read']}
        />
      </AppDataProvider>,
    );

    const choice = screen.getByRole('checkbox', { name: /Delete a community that you own/ });
    expect(choice).not.toBeChecked();
    expect(screen.getByRole('checkbox', { name: /Manage communities, spaces and members/ })).not.toBeChecked();
    expect(
      screen.getByText(
        'Lets this token delete a community that you own for good, with the content of every member, when it gives the name of the community. It cannot be undone.',
      ),
    ).toBeInTheDocument();
    expect(screen.getByText('communities:delete')).toBeInTheDocument();
    await userEvent.type(screen.getByLabelText('Name'), 'Closer');
    await userEvent.click(choice);
    await userEvent.click(screen.getByRole('button', { name: 'Create' }));

    await waitFor(() => expect(post).toHaveBeenCalled());
    expect(post).toHaveBeenLastCalledWith('/api-tokens.store/', {
      name: 'Closer',
      permissions: ['communities:read', 'communities:delete'],
      expires_in: '90',
    });
  });

  it('shows when each token expires (#1267)', () => {
    render(
      <AppDataProvider>
        <ApiTokensPage
          tokens={[
            ...tokens,
            { ...extension, id: 8, name: 'Old', expires_at: '2020-01-01T10:00:00Z' },
            { ...extension, id: 9, name: 'Script', expires_at: '2999-01-01T10:00:00Z' },
          ]}
          availablePermissions={available}
          defaultPermissions={[]}
        />
      </AppDataProvider>,
    );

    const list = screen.getByRole('list', { name: 'Your API tokens' });
    expect(within(list).getByText(/never expires/)).toBeInTheDocument();
    expect(within(list).getByText(/expired on/)).toBeInTheDocument();
    expect(within(list).getByText(/expires on/)).toBeInTheDocument();
  });

  it('shows a permission of a feature that is off to the owner of a token that has it, who can take it away (#1908)', async () => {
    const before: ApiToken = { ...extension, id: 8, name: 'Before', abilities: ['resources:read', 'programs:read'] };
    renderPage({ tokens: [extension, before], offPermissions: ['programs:read', 'programs:write'] });
    const words = 'Off on this instance';

    // Not in the form of a new token, and not for a token that does not have it
    expect(screen.queryByText(words)).toBeNull();
    await userEvent.click(screen.getByRole('button', { name: 'Permissions of Extension' }));
    expect(within(await screen.findByRole('dialog')).queryByText(words)).toBeNull();
    await userEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());

    await userEvent.click(screen.getByRole('button', { name: 'Permissions of Before' }));
    const dialog = await screen.findByRole('dialog');
    const off = within(dialog).getByRole('checkbox', { name: new RegExp(words) });
    expect(within(dialog).getAllByText(words)).toHaveLength(1);
    expect(off).toHaveAccessibleName(/programs:read/);
    expect(off).toBeChecked();
    await userEvent.click(off);
    expect(off).not.toBeChecked();
    await userEvent.click(within(dialog).getByRole('button', { name: 'Save' }));
    await waitFor(() => expect(put).toHaveBeenCalledWith(expect.stringMatching(/\/8$/), { permissions: ['resources:read'] }));
  });

  it('says of a permission of the administrators that the account cannot use it, and not that it is off (#1910)', async () => {
    renderPage({ tokens: [{ ...extension, abilities: ['instance:write'] }], offPermissions: ['instance:write'] });

    await userEvent.click(screen.getByRole('button', { name: 'Permissions of Extension' }));
    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).getByRole('checkbox', { name: /instance:write/ })).toHaveAccessibleName(/Your account cannot use this now/);
    expect(within(dialog).queryByText('Off on this instance')).toBeNull();
  });

  it('lists the tokens and deletes one after a confirmation (#689)', async () => {
    renderPage();

    const list = screen.getByRole('list', { name: 'Your API tokens' });
    expect(within(list).getByText('Never used, never expires')).toBeInTheDocument();
    await userEvent.click(within(list).getByRole('button', { name: 'Delete Extension' }));
    const dialog = await screen.findByRole('dialog', { name: 'Delete Extension?' });
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));

    expect(routerDelete).toHaveBeenCalledWith('/api-tokens.destroy/7', expect.anything());
  });

  describe('the end of the delete of a token (#1577)', () => {
    interface DeleteOptions {
      onSuccess: (page: { props: { tokens: ApiToken[] } }) => void;
      onError: (errors: Record<string, string>) => void;
      onNetworkError: () => unknown;
      onHttpException: () => unknown;
      onFinish: () => void;
    }

    async function deleteToken() {
      Element.prototype.scrollIntoView = vi.fn();
      routerDelete.mockClear();
      render(
        <AppDataProvider>
          <ApiTokensPage tokens={tokens} availablePermissions={available} defaultPermissions={['communities:read']} />
          <Toaster />
        </AppDataProvider>,
      );
      await userEvent.click(screen.getByRole('button', { name: 'Delete Extension' }));
      const dialog = await screen.findByRole('dialog', { name: 'Delete Extension?' });
      expect(dialog).toHaveAccessibleDescription(/ This cannot be undone\.$/);
      const button = within(dialog).getByRole('button', { name: 'Delete' });
      await userEvent.click(button);
      expect(button).toHaveAttribute('aria-busy', 'true');
      return { dialog, button, options: routerDelete.mock.calls[0]?.[1] as DeleteOptions };
    }

    it('says "Token deleted" once the token left the list, and gives the focus to the form', async () => {
      const { options } = await deleteToken();
      act(() => {
        options.onSuccess({ props: { tokens: [] } });
        options.onFinish();
      });

      expect(await screen.findByText('Token deleted')).toBeInTheDocument();
      await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
      await waitFor(() => expect(screen.getByLabelText('Name')).toHaveFocus());
    });

    it.each<[string, (options: DeleteOptions) => unknown, string]>([
      ['an expired page, with the token still in the list', (options) => options.onSuccess({ props: { tokens } }), FAILED],
      ['no network', (options) => options.onNetworkError(), FAILED],
      ['an answer that is an error', (options) => options.onHttpException(), FAILED],
      ['a refusal with words', (options) => options.onError({ token: 'Not allowed' }), 'Not allowed'],
      ['a refusal without words', (options) => options.onError({}), FAILED],
    ])('shows an error and no success: %s', async (_name, end, words) => {
      const { dialog, button, options } = await deleteToken();
      await act(async () => {
        // Never true or nothing for the two failures: the router would show its own error
        expect(end(options) ?? false).toBe(false);
        options.onFinish();
      });

      expect(await within(dialog).findByRole('alert')).toHaveTextContent(words);
      expect(button).not.toHaveAttribute('aria-busy', 'true');
      expect(screen.queryByText('Token deleted')).not.toBeInTheDocument();
    });

    it('leaves the words of a page that was open for too long to the message of the application', async () => {
      const { dialog, button, options } = await deleteToken();
      await act(async () => {
        options.onError({ [EXPIRED_FORM_ERROR]: 'This page was open for too long.' });
        options.onFinish();
      });
      await waitFor(() => expect(button).not.toHaveAttribute('aria-busy', 'true'));
      expect(within(dialog).queryByText(/open for too long|could not delete/)).toBeNull();
      expect(dialog).toBeInTheDocument();
    });

    it('is not busy any more when the request ends without an answer', async () => {
      const { button, options } = await deleteToken();
      await act(async () => options.onFinish());
      await waitFor(() => expect(button).not.toHaveAttribute('aria-busy', 'true'));
    });
  });

  it('opens the dialog of the proof again when the server refuses for want of it (ADR 0078)', async () => {
    post.mockClear();
    postOptions.mockImplementationOnce((options: { onError: (errors: Record<string, string>) => void }) =>
      options.onError({ proof: 'Confirm your password first.' }),
    );
    // Confirmed a moment ago for the page, not any more for the server
    axiosGet.mockResolvedValueOnce({ data: { confirmed: true } }).mockResolvedValueOnce({ data: { confirmed: false } });
    renderPage();

    await userEvent.type(screen.getByLabelText('Name'), 'Script');
    await userEvent.click(screen.getByRole('button', { name: 'Create' }));

    expect(await screen.findByRole('dialog', { name: 'Confirm your password' })).toBeInTheDocument();
    expect(post).toHaveBeenCalledTimes(1);
  });
});

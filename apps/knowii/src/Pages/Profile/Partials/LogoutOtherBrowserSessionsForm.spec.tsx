import { describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ActionProofState, Session } from '@knowii/common';
import { actionKey, actionWorked, AppDataProvider } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import LogoutOtherBrowserSessionsForm from './LogoutOtherBrowserSessionsForm';

const routerDelete = vi.hoisted(() => vi.fn<(url: string, options: { onError: (errors: Record<string, string>) => void }) => void>());
const routerPost = vi.hoisted(() => vi.fn());
vi.mock('@inertiajs/react', async () => {
  const React = await import('react');
  return {
    router: { delete: routerDelete, post: routerPost },
    useForm: (initial: Record<string, unknown>) => {
      const [data, setState] = React.useState(initial);
      return {
        data,
        setData: (key: string, value: unknown) => setState((current) => ({ ...current, [key]: value })),
        delete: vi.fn(),
        reset: vi.fn(),
        processing: false,
        errors: {},
      };
    },
  };
});
vi.mock('axios', () => ({ default: { get: vi.fn(() => Promise.resolve({ data: {} })), post: vi.fn() } }));
vi.mock('ziggy-js', () => ({ useRoute: () => (name: string) => `/route/${name}` }));

function renderForm(proof?: ActionProofState, sessions: Session[] = []) {
  render(
    <AppDataProvider>
      <LogoutOtherBrowserSessionsForm sessions={sessions} proof={proof} />
      <Toaster />
    </AppDataProvider>,
  );
}

describe('LogoutOtherBrowserSessionsForm (ADR 0078)', () => {
  const linux: Session = {
    id: 1,
    agent: { is_desktop: true, platform: 'Linux', browser: 'Firefox' },
    ip_address: '192.0.2.1',
    is_current_device: true,
    // The server sends a text
    last_active: '1 second ago' as unknown as Session['last_active'],
  };
  const withPassword: ActionProofState = { kind: 'password', label: null, proved_until: null, error: null, status: null };
  const withoutPassword: ActionProofState = { ...withPassword, kind: 'sign_in_link' };

  it.each([
    [
      'a password, a list',
      withPassword,
      [linux],
      'If you do not know one of them, choose "Sign out of other browsers", then change your password.',
    ],
    ['no password, a list', withoutPassword, [linux], 'If you do not know one of them, choose "Sign out of other browsers".'],
    [
      'a password, no list',
      withPassword,
      [],
      'If you think that someone else uses your account, choose "Sign out of other browsers", then change your password.',
    ],
    ['no password, no list', withoutPassword, [], 'If you think that someone else uses your account, choose "Sign out of other browsers".'],
  ])('says what to do about a browser of someone else: %s (#1572)', (_case, proof, sessions, advice) => {
    renderForm(proof, sessions);

    const intro = sessions.length > 0 ? 'These browsers used your account recently. ' : '';
    expect(screen.getByText(intro + advice)).toBeInTheDocument();
  });

  it('marks the browser of now with a badge (#1602)', () => {
    renderForm(withPassword, [linux, { ...linux, ip_address: '192.0.2.2', is_current_device: false }]);

    const now = screen.getByText('This device');
    // Only one of the browsers has it, so it is a badge, beside the name of the browser
    expect(now.parentElement).toHaveClass('rounded-md', 'border');
    expect(screen.getByText('192.0.2.1').closest('[data-slot="meta-line"]')).toHaveTextContent(/^192\.0\.2\.1$/);
    expect(screen.getByText('Last active 1 second ago')).toBeInTheDocument();
  });

  it('asks an account with a password for its password', async () => {
    renderForm({ kind: 'password', label: null, proved_until: null, error: null, status: null });

    await userEvent.click(screen.getByRole('button', { name: 'Sign out of other browsers' }));

    const dialog = await screen.findByRole('dialog', { name: 'Sign out of other browsers?' });
    expect(dialog).toHaveAccessibleDescription('Every other browser is signed out of your account. This browser stays signed in.');
    expect(within(dialog).getByRole('button', { name: 'Sign out of other browsers' })).toBeEnabled();
    expect(screen.getByLabelText('Enter your password to confirm.')).toBeInTheDocument();
    expect(routerDelete).not.toHaveBeenCalled();
  });

  it('gives an account without a password the button: a new sign-in first, then the sessions end without a password', async () => {
    renderForm({ kind: 'sign_in', label: 'Example account', proved_until: null, error: null, status: null });

    await userEvent.click(screen.getByRole('button', { name: 'Sign out of other browsers' }));
    expect(await screen.findByRole('dialog', { name: 'Confirm it is you' })).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Confirm with Example account' }));
    expect(routerPost).toHaveBeenCalledWith('/route/oidc.confirm', { return: 'profile' }, expect.anything());
    expect(routerDelete).not.toHaveBeenCalled();
  });

  it('logs the other sessions out at once while the new sign-in holds', async () => {
    renderForm({ kind: 'sign_in_link', label: null, proved_until: new Date(Date.now() + 60_000).toISOString(), error: null, status: null });

    await userEvent.click(screen.getByRole('button', { name: 'Sign out of other browsers' }));

    await waitFor(() =>
      expect(routerDelete).toHaveBeenCalledWith('/route/other-browser-sessions.destroy', expect.objectContaining({ preserveScroll: true })),
    );
    expect(screen.queryByLabelText('Password')).not.toBeInTheDocument();
  });

  it.each([
    ['its own words', {}, 1],
    // LostConnection says it, for every form
    ['nothing after a page that was open for too long', { expired_form: 'This page was open for too long. Try again.' }, 0],
  ])('says %s when the sessions did not end', async (_words, errors, count) => {
    routerDelete.mockImplementationOnce((_url, { onError }) => onError(errors));
    renderForm({ kind: 'sign_in_link', label: null, proved_until: new Date(Date.now() + 60_000).toISOString(), error: null, status: null });

    await userEvent.click(screen.getByRole('button', { name: 'Sign out of other browsers' }));

    await waitFor(() => expect(routerDelete).toHaveBeenCalled());
    expect(screen.queryAllByText('Your other browsers are not signed out. Try again.')).toHaveLength(count);
    // The message goes when the same action works
    act(() => actionWorked(actionKey('delete', '/route/other-browser-sessions.destroy')));
    expect(screen.queryByText('Your other browsers are not signed out. Try again.')).toBeNull();
  });
});

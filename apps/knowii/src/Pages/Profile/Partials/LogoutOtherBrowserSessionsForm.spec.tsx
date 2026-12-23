import { describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ActionProofState, Session } from '@knowii/common';
import { AppDataProvider } from '@knowii/common';
import LogoutOtherBrowserSessionsForm from './LogoutOtherBrowserSessionsForm';

const routerDelete = vi.hoisted(() => vi.fn());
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

  it('asks an account with a password for its password', async () => {
    renderForm({ kind: 'password', label: null, proved_until: null, error: null, status: null });

    await userEvent.click(screen.getByRole('button', { name: 'Sign out of other browsers' }));

    const dialog = await screen.findByRole('dialog', { name: 'Sign out of other browsers?' });
    expect(dialog).toHaveAccessibleDescription(
      'Every other browser and device is signed out of your account. This browser stays signed in.',
    );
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
});

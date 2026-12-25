import { beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { router } from '@inertiajs/react';
import type * as Common from '@knowii/common';
import { AppDataProvider } from '@knowii/common';
import axios from 'axios';
import TwoFactorAuthenticationForm from './TwoFactorAuthenticationForm';

/*
 * A second set-up on the same page, with the real form of Inertia: only the visits are replaced. The other spec of the form
 * replaces the form of Inertia, so it cannot prove what the field holds after a success.
 */

const CODE_ERROR = 'This code is not correct. Enter the code that your app shows now.';

type VisitOptions = {
  onSuccess?: (page: { props: object }) => void;
  onError?: (errors: Record<string, string>) => void;
  onFinish?: () => void;
};

// The server of this spec: the account, and whether the next code is right
const server = { user: {} as Record<string, unknown>, codeIsRight: false };

vi.mock('ziggy-js', () => ({ useRoute: () => (name: string) => `/${name}` }));
vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn() } }));
vi.mock('@knowii/common', async (importOriginal) => ({
  ...(await importOriginal<typeof Common>()),
  useTypedPage: () => ({ props: { auth: { user: server.user } } }),
}));

beforeEach(() => {
  server.user = { two_factor_enabled: false, two_factor_confirmed_at: null };
  vi.mocked(axios.get).mockImplementation((url: string) => {
    const answers: Record<string, unknown> = {
      '/two-factor.qr-code': { svg: '<svg></svg>' },
      '/two-factor.secret-key': { secretKey: 'KEY' },
      '/two-factor.recovery-codes': ['recovery-one'],
    };
    return Promise.resolve({ data: answers[url] ?? { confirmed: true } });
  });
  vi.spyOn(router, 'post').mockImplementation((url, _data, options) => {
    const { onSuccess, onError, onFinish } = options as VisitOptions;
    if (url === '/two-factor.confirm' && !server.codeIsRight) {
      onError?.({ code: CODE_ERROR });
    } else {
      server.user = { two_factor_enabled: true, two_factor_confirmed_at: url === '/two-factor.confirm' ? '2026-12-25T10:00:00Z' : null };
      onSuccess?.({ props: {} });
    }
    onFinish?.();
  });
  vi.spyOn(router, 'delete').mockImplementation((_url, options) => {
    server.user = { two_factor_enabled: false, two_factor_confirmed_at: null };
    const { onSuccess, onFinish } = options as VisitOptions;
    onSuccess?.({ props: {} });
    onFinish?.();
  });
});

describe('TwoFactorAuthenticationForm, a second set-up', () => {
  it.each([
    { end: 'Cancel', after: 'a wrong code', codeIsRight: false },
    { end: 'Turn off', after: 'a right code', codeIsRight: true },
  ])('starts with an empty field and no error after $after and "$end"', async ({ end, codeIsRight }) => {
    server.codeIsRight = codeIsRight;
    render(
      <AppDataProvider>
        <TwoFactorAuthenticationForm requiresConfirmation={true} />
      </AppDataProvider>,
    );
    await userEvent.click(screen.getByRole('button', { name: 'Turn on' }));
    await userEvent.type(await screen.findByRole('textbox', { name: 'Code' }), '111111');
    await userEvent.click(screen.getByRole('button', { name: 'Confirm' }));
    if (!codeIsRight) {
      expect(await screen.findByText(CODE_ERROR)).toBeInTheDocument();
    }

    await userEvent.click(await screen.findByRole('button', { name: end }));
    await waitFor(() => expect(screen.queryByRole('textbox', { name: 'Code' })).not.toBeInTheDocument());
    await userEvent.click(await screen.findByRole('button', { name: 'Turn on' }));

    expect(await screen.findByRole('textbox', { name: 'Code' })).toHaveValue('');
    expect(screen.queryByText(CODE_ERROR)).not.toBeInTheDocument();
  });

  // The server ends a set-up that waits for its code when the profile page loads again, also after the save of another form
  it('shows nothing of the set-up that the server ended, and a new one starts clean', async () => {
    const form = (
      <AppDataProvider>
        <TwoFactorAuthenticationForm requiresConfirmation={true} />
      </AppDataProvider>
    );
    const { rerender } = render(form);
    await userEvent.click(screen.getByRole('button', { name: 'Turn on' }));
    await userEvent.type(await screen.findByRole('textbox', { name: 'Code' }), '111111');
    expect(screen.getByText('KEY')).toBeInTheDocument();

    server.user = { two_factor_enabled: false, two_factor_confirmed_at: null };
    rerender(
      <AppDataProvider>
        <TwoFactorAuthenticationForm requiresConfirmation={true} />
      </AppDataProvider>,
    );

    expect(screen.getByText('Two-factor authentication is off.')).toBeInTheDocument();
    expect(screen.queryByRole('img', { name: 'QR code to scan with your authenticator app' })).not.toBeInTheDocument();
    expect(screen.queryByText('KEY')).not.toBeInTheDocument();
    expect(screen.queryByRole('textbox', { name: 'Code' })).not.toBeInTheDocument();
    expect(screen.queryByRole('list', { name: 'Recovery codes' })).not.toBeInTheDocument();

    await userEvent.click(screen.getByRole('button', { name: 'Turn on' }));
    expect(await screen.findByRole('textbox', { name: 'Code' })).toHaveValue('');
  });
});

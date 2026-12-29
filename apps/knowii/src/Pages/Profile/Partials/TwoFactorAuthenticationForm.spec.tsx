import { beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type * as Common from '@knowii/common';
import { AppDataProvider } from '@knowii/common';
import axios from 'axios';
import { Toaster } from '@/Components/ui';
import TwoFactorAuthenticationForm from './TwoFactorAuthenticationForm';

const routerPost = vi.fn();
const routerDelete = vi.fn();
const formPost = vi.fn();
let user: Record<string, unknown> = {};

vi.mock('@inertiajs/react', async () => {
  const { useState } = await import('react');
  return {
    router: { post: (...args: unknown[]) => routerPost(...args), delete: (...args: unknown[]) => routerDelete(...args) },
    useForm: (initial: Record<string, string>) => {
      const [data, setData] = useState(initial);
      return {
        data,
        setData: (field: string, value: string) => setData((current) => ({ ...current, [field]: value })),
        clearErrors: vi.fn(),
        post: (...args: unknown[]) => formPost(...args),
        processing: false,
        errors: {},
      };
    },
  };
});
vi.mock('ziggy-js', () => ({ useRoute: () => (name: string) => `/${name}` }));
vi.mock('axios', () => ({
  default: { get: vi.fn().mockResolvedValue({ data: { confirmed: true } }), post: vi.fn().mockResolvedValue({ data: {} }) },
}));
vi.mock('@knowii/common', async (importOriginal) => ({
  ...(await importOriginal<typeof Common>()),
  useTypedPage: () => ({ props: { auth: { user } } }),
}));

function renderForm() {
  render(
    <AppDataProvider>
      <TwoFactorAuthenticationForm requiresConfirmation={true} />
      <Toaster />
    </AppDataProvider>,
  );
}

beforeEach(() => {
  routerPost.mockReset();
  routerDelete.mockReset();
  formPost.mockReset();
});

describe('TwoFactorAuthenticationForm', () => {
  it('turns two-factor authentication on after the password check (#690)', async () => {
    user = { two_factor_enabled: false, two_factor_confirmed_at: null };
    renderForm();

    expect(screen.getByText('Two-factor authentication is off.')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Turn on' }));

    await waitFor(() => expect(routerPost).toHaveBeenCalledWith('/two-factor.enable', {}, expect.anything()));
  });

  it('offers to finish a setup that was left before the confirmation (#690)', () => {
    user = { two_factor_enabled: true, two_factor_confirmed_at: null };
    renderForm();

    expect(screen.getByText('Finish turning on two-factor authentication.')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Show the QR code' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Cancel' })).toBeInTheDocument();
  });

  // jsdom has no forced colors: the class is what a test can see
  it('keeps the white edge of the QR code in forced colors', async () => {
    user = { two_factor_enabled: true, two_factor_confirmed_at: null };
    vi.mocked(axios.get).mockImplementation((url: string) =>
      Promise.resolve({ data: url === '/two-factor.qr-code' ? { svg: '<svg></svg>' } : { confirmed: true, secretKey: 'KEY' } }),
    );
    renderForm();

    await userEvent.click(screen.getByRole('button', { name: 'Show the QR code' }));

    expect(await screen.findByRole('img', { name: 'QR code to scan with your authenticator app' })).toHaveClass(
      'bg-white',
      'p-2',
      'forced-color-adjust-none',
    );
  });

  it('gives the focus to the field after a wrong code, and the next code takes its place', async () => {
    user = { two_factor_enabled: true, two_factor_confirmed_at: null };
    vi.mocked(axios.get).mockImplementation((url: string) =>
      Promise.resolve({ data: url === '/two-factor.qr-code' ? { svg: '<svg></svg>' } : { confirmed: true, secretKey: 'KEY' } }),
    );
    // The answer of the server to a wrong code
    formPost.mockImplementation((_url: string, options: { onError?: (errors: Record<string, string>) => void }) =>
      options.onError?.({ code: 'This code is not correct. Enter the code that your app shows now.' }),
    );
    renderForm();
    await userEvent.click(screen.getByRole('button', { name: 'Show the QR code' }));
    const field = await screen.findByRole('textbox', { name: 'Code' });

    await userEvent.type(field, '111111');
    await userEvent.click(screen.getByRole('button', { name: 'Confirm' }));

    await waitFor(() => expect(formPost).toHaveBeenCalledWith('/two-factor.confirm', expect.anything()));
    expect(field).toHaveFocus();
    await userEvent.keyboard('222222');
    expect(field).toHaveValue('222222');
    expect(screen.getByRole('button', { name: 'Confirm' })).toBeInTheDocument();
  });

  it('shows the recovery codes and turns two-factor authentication off when it is on (#690)', async () => {
    user = { two_factor_enabled: true, two_factor_confirmed_at: '2026-11-09T10:00:00Z' };
    renderForm();

    expect(screen.getByText('Two-factor authentication is on.')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Show the recovery codes' })).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Turn off' }));

    await waitFor(() => expect(routerDelete).toHaveBeenCalledWith('/two-factor.disable', expect.anything()));
  });

  it('asks for a code after the password before a setting of a second factor that is on (ADR 0078)', async () => {
    user = { two_factor_enabled: true, two_factor_confirmed_at: '2026-11-09T10:00:00Z' };
    vi.mocked(axios.get).mockImplementation((url: string) => Promise.resolve({ data: { confirmed: url === '/password.confirmation' } }));
    renderForm();

    await userEvent.click(screen.getByRole('button', { name: 'Turn off' }));

    expect(await screen.findByRole('dialog', { name: 'Enter a code' })).toBeInTheDocument();
    expect(screen.getByLabelText('Code')).toBeInTheDocument();
    expect(routerDelete).not.toHaveBeenCalled();
    expect(axios.get).toHaveBeenCalledWith('/two-factor.code.status');
  });

  it.each([
    [null, 'Show the QR code', '/two-factor.qr-code', 'We could not load the code to scan. Try again.'],
    // One part of the set-up is missing: the button stays, so that the next try loads all of it
    [null, 'Show the QR code', '/two-factor.secret-key', 'We could not load the code to scan. Try again.'],
    ['2026-11-09T10:00:00Z', 'Show the recovery codes', '/two-factor.recovery-codes', 'We could not load the recovery codes. Try again.'],
  ])('says it when a part does not load, and the button stays (confirmed: %s)', async (confirmedAt, button, broken, words) => {
    user = { two_factor_enabled: true, two_factor_confirmed_at: confirmedAt };
    let isBroken = true;
    vi.mocked(axios.get).mockImplementation((url: string) =>
      url === broken && isBroken
        ? Promise.reject(Object.assign(new Error('Server Error'), { response: { status: 500 } }))
        : Promise.resolve({ data: { confirmed: true, svg: '', secretKey: 'KEY' } }),
    );
    renderForm();

    await userEvent.click(screen.getByRole('button', { name: button }));

    expect(await screen.findByText(words)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: button })).toBeInTheDocument();
    // The next try works: the message goes
    isBroken = false;
    await userEvent.click(screen.getByRole('button', { name: button }));
    await waitFor(() => expect(screen.queryByText(words)).not.toBeInTheDocument());
  });

  describe('new recovery codes', () => {
    const show = async () => {
      user = { two_factor_enabled: true, two_factor_confirmed_at: '2026-11-09T10:00:00Z' };
      let codes: () => Promise<unknown> = () => Promise.resolve({ data: ['old-code'] });
      vi.mocked(axios.get).mockImplementation((url: string) =>
        url === '/two-factor.recovery-codes' ? codes() : Promise.resolve({ data: { confirmed: true } }),
      );
      renderForm();
      await userEvent.click(screen.getByRole('button', { name: 'Show the recovery codes' }));
      expect(await screen.findByText('old-code')).toBeInTheDocument();
      return (next: () => Promise<unknown>) => (codes = next);
    };

    it('keeps the old codes on the screen when the server makes no new ones', async () => {
      await show();
      vi.mocked(axios.post).mockRejectedValueOnce({ response: { status: 500 } });

      await userEvent.click(screen.getByRole('button', { name: 'New recovery codes' }));

      expect(await screen.findByText('We could not make new recovery codes. Try again.')).toBeInTheDocument();
      expect(screen.getByText('old-code')).toBeInTheDocument();
      vi.mocked(axios.post).mockResolvedValueOnce({});
      await userEvent.click(screen.getByRole('button', { name: 'New recovery codes' }));
      await waitFor(() => expect(screen.queryByText('We could not make new recovery codes. Try again.')).not.toBeInTheDocument());
    });

    it('takes the old codes away when the new ones are made and do not load: the old ones open nothing any more', async () => {
      const answerWith = await show();
      answerWith(() => Promise.reject(new Error('Network Error')));

      await userEvent.click(screen.getByRole('button', { name: 'New recovery codes' }));

      expect(
        await screen.findByText('Your new recovery codes are ready, but we could not show them. Choose "Show the recovery codes".'),
      ).toBeInTheDocument();
      expect(screen.queryByText('old-code')).not.toBeInTheDocument();
      const button = screen.getByRole('button', { name: 'Show the recovery codes' });
      await waitFor(() => expect(button).toHaveFocus());
      answerWith(() => Promise.resolve({ data: ['new-code'] }));
      await userEvent.click(button);
      expect(await screen.findByText('new-code')).toBeInTheDocument();
      expect(screen.queryByText(/we could not show them/)).not.toBeInTheDocument();
    });
  });
});

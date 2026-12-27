import { describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type * as Common from '@knowii/common';
import { EXPIRED_FORM_ERROR } from '@/Components/LostConnection';
import LoginPage from './Login';

// The last send of the form: a test answers it. The fields are disabled until `finish`, as with the real form
const sent = vi.hoisted(() => ({ refuse: (_errors: Record<string, string>) => undefined as void, finish: () => undefined as void }));

vi.mock('@inertiajs/react', async () => {
  const React = await import('react');
  return {
    Head: () => null,
    Link: ({ children, href }: { children: React.ReactNode; href: string }) => <a href={href}>{children}</a>,
    useForm: (initial: Record<string, unknown>) => {
      const [data, setState] = React.useState(initial);
      const [processing, setProcessing] = React.useState(false);
      const [errors, setErrors] = React.useState<Record<string, string>>({});
      return {
        data,
        setData: (key: string, value: unknown) => setState((current) => ({ ...current, [key]: value })),
        post: (_url: string, options: { onError: (errors: Record<string, string>) => void }) => {
          setProcessing(true);
          sent.refuse = (refused) => {
            setErrors(refused);
            options.onError(refused);
          };
          sent.finish = () => setProcessing(false);
        },
        reset: (key: string) => setState((current) => ({ ...current, [key]: initial[key] })),
        processing,
        errors,
      };
    },
  };
});
vi.mock('ziggy-js', () => ({ useRoute: () => (name: string) => `/route/${name}` }));
vi.mock('@/Components/Footer', () => ({ default: () => null }));

const page = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));
vi.mock('@knowii/common', async (importOriginal) => ({
  ...(await importOriginal<typeof Common>()),
  useTypedPage: () => page,
}));

describe('LoginPage after a refusal (#1573)', () => {
  it('waits for the end of the send: a disabled field cannot take the focus', async () => {
    page.props = { oidc: null };
    render(<LoginPage canResetPassword status="" />);
    await userEvent.type(screen.getByLabelText('Email'), 'ada@example.com');
    await userEvent.type(screen.getByLabelText('Password', { exact: true }), 'secret');
    await userEvent.click(screen.getByRole('button', { name: 'Log in' }));

    await act(async () => {
      sent.refuse({ email: 'Not correct.' });
      await new Promise((resolve) => setTimeout(resolve, 20));
    });
    expect(screen.getByLabelText('Email')).toBeDisabled();
    act(() => sent.finish());

    await waitFor(() => expect(screen.getByLabelText('Email')).toHaveFocus());
  });

  it.each([
    ['empties the password that the server refused', { email: 'Not correct.' }, ''],
    ['keeps the password of a form that came too late: the server did not check it', { [EXPIRED_FORM_ERROR]: 'Try again.' }, 'secret'],
  ])('%s', async (_what, errors, password) => {
    page.props = { oidc: null };
    render(<LoginPage canResetPassword status="" />);
    await userEvent.type(screen.getByLabelText('Email'), 'ada@example.com');
    await userEvent.type(screen.getByLabelText('Password', { exact: true }), 'secret');
    await userEvent.click(screen.getByRole('button', { name: 'Log in' }));
    act(() => {
      sent.refuse(errors);
      sent.finish();
    });

    expect(screen.getByLabelText('Password', { exact: true })).toHaveValue(password);
    expect(screen.getByLabelText('Email')).toHaveValue('ada@example.com');
  });

  it.each([
    [false, 'Not correct.'],
    [true, 'Sign in, or create an account, to open this program. Not correct.'],
  ])('ties the error to its field (from a link to a program: %s)', async (opensProgram, description) => {
    page.props = { oidc: null };
    render(<LoginPage canResetPassword status="" opensProgram={opensProgram} />);
    await userEvent.type(screen.getByLabelText('Email'), 'ada@example.com');
    await userEvent.type(screen.getByLabelText('Password', { exact: true }), 'secret');
    await userEvent.click(screen.getByRole('button', { name: 'Log in' }));

    act(() => {
      sent.refuse({ email: 'Not correct.' });
      sent.finish();
    });

    expect(screen.getByLabelText('Email')).toHaveAttribute('aria-invalid', 'true');
    expect(screen.getByLabelText('Email')).toHaveAccessibleDescription(description);
  });
});

describe('LoginPage with an OpenID Connect provider (#1385)', () => {
  it('shows the provider above the password, and keeps the other ways', () => {
    page.props = { oidc: { label: 'Example account', error: null, status: null } };
    render(<LoginPage canResetPassword status="" />);

    const provider = screen.getByRole('link', { name: 'Continue with Example account' });
    const email = screen.getByLabelText('Email');
    // The provider comes first in the page
    expect(provider.compareDocumentPosition(email) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Log in' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Email me a sign-in link instead' })).toBeInTheDocument();
  });

  it('shows the error of a failed provider sign-in, once, as an alert', () => {
    page.props = { oidc: { label: 'Example account', error: 'We could not sign you in with this account.', status: null } };
    render(<LoginPage canResetPassword status="" />);

    expect(screen.getAllByRole('alert')).toHaveLength(1);
    expect(screen.getByRole('alert')).toHaveTextContent('We could not sign you in with this account.');
  });

  it('has no provider button without a provider', () => {
    page.props = { oidc: null };
    render(<LoginPage canResetPassword status="" />);

    expect(screen.queryByRole('link', { name: /Continue with/ })).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Log in' })).toBeInTheDocument();
  });
});

describe('LoginPage after the end of a session', () => {
  it.each(['Too many wrong passwords. Sign in again.', 'Your account changed on another device. Sign in again.'])(
    'shows "%s" as a warning, once, and not as a success',
    (words) => {
      page.props = { oidc: null };
      render(<LoginPage canResetPassword status="" warning={words} />);

      const warning = screen.getByRole('alert');
      expect(warning).toHaveTextContent(words);
      expect(warning).toHaveClass('border-warning');
      expect(warning).not.toHaveClass('text-success');
      expect(screen.getAllByText(words)).toHaveLength(1);
      expect(screen.queryByRole('status')).not.toBeInTheDocument();
      expect(screen.getByRole('button', { name: 'Log in' })).toBeInTheDocument();
    },
  );

  it('keeps a status in the style of a success, and shows no warning without one', () => {
    page.props = { oidc: null };
    render(<LoginPage canResetPassword status="Your new password is saved. Sign in with it." warning={null} />);

    const status = screen.getByRole('status');
    expect(status).toHaveTextContent('Your new password is saved. Sign in with it.');
    expect(status).toHaveClass('text-success');
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
  });

  it('shows a warning and a status together, each in its style', () => {
    page.props = { oidc: null };
    render(
      <LoginPage
        canResetPassword
        status="Your new password is saved. Sign in with it."
        warning="Too many wrong passwords. Sign in again."
      />,
    );

    expect(screen.getByRole('alert')).toHaveTextContent('Too many wrong passwords. Sign in again.');
    expect(screen.getByRole('status')).toHaveTextContent('Your new password is saved. Sign in with it.');
  });
});

describe('LoginPage from a link to a program (#1883)', () => {
  const LINE = 'Sign in, or create an account, to open this program.';

  it('says why the person is there, before the provider and the form', () => {
    page.props = { oidc: { label: 'Example account', error: null, status: null } };
    const opens = true;
    render(<LoginPage canResetPassword status="" opensProgram={opens} />);

    const line = screen.getByText(LINE);
    expect(screen.getByLabelText('Email')).toHaveAccessibleDescription(LINE);
    expect(line.compareDocumentPosition(screen.getByLabelText('Email')) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(
      line.compareDocumentPosition(screen.getByRole('link', { name: 'Continue with Example account' })) & Node.DOCUMENT_POSITION_FOLLOWING,
    ).toBeTruthy();
  });

  it('says nothing of a program without one', () => {
    page.props = { oidc: { label: 'Example account', error: null, status: null } };
    const opens = false;
    render(<LoginPage canResetPassword status="" opensProgram={opens} />);

    expect(screen.queryByText(LINE)).toBeNull();
  });
});

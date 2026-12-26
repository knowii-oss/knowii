import { describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type * as Common from '@knowii/common';
import type * as Ui from '@/Components/ui';
import RegisterPage from './Register';

const posts: Array<[string, Record<string, unknown>]> = [];
// A test sets the errors of the form
const formErrors = vi.hoisted((): { current: Record<string, string> } => ({ current: {} }));

vi.mock('@inertiajs/react', async () => {
  const React = await import('react');
  return {
    Head: () => null,
    Link: ({ children, href }: { children: React.ReactNode; href: string }) => <a href={href}>{children}</a>,
    useForm: (initial: Record<string, unknown>) => {
      const [data, setState] = React.useState(initial);
      return {
        data,
        setData: (key: string, value: unknown) => setState((current) => ({ ...current, [key]: value })),
        post: (url: string) => posts.push([url, data]),
        reset: vi.fn(),
        processing: false,
        errors: formErrors.current,
      };
    },
  };
});
vi.mock('ziggy-js', () => ({ useRoute: () => (name: string) => `/${name}` }));
vi.mock('@/Components/Footer', () => ({ default: () => null }));
// The button of the sign-in provider reads the shared props
vi.mock('@knowii/common', async (importOriginal) => ({
  ...(await importOriginal<typeof Common>()),
  useTypedPage: () => ({ props: { jetstream: { hasTermsAndPrivacyPolicyFeature: false } } }),
}));
// The widget of Cloudflare cannot load in tests: a button stands for a solved check
vi.mock('@/Components/ui', async (importOriginal) => ({
  ...(await importOriginal<typeof Ui>()),
  Turnstile: ({ onTokenChange }: { onTokenChange: (token: string | null) => void }) => (
    <button type="button" onClick={() => onTokenChange('turnstile-ok')}>
      Solve the bot check
    </button>
  ),
}));

describe('RegisterPage', () => {
  it('ties each error to its field, after the hint (#1572)', () => {
    formErrors.current = { name: 'Enter your name.', email: 'Enter an email address.' };
    try {
      render(<RegisterPage turnstileSiteKey={null} />);

      expect(screen.getByLabelText('Name')).toHaveAttribute('aria-invalid', 'true');
      expect(screen.getByLabelText('Name')).toHaveAccessibleDescription(
        'Shown next to what you write. In a public space, visitors see it too. Enter your name.',
      );
      expect(screen.getByLabelText('Email')).toHaveAttribute('aria-invalid', 'true');
      expect(screen.getByLabelText('Email')).toHaveAccessibleDescription('Enter an email address.');
    } finally {
      formErrors.current = {};
    }
  });

  it('says under the name who sees it, and ties the hint to the field (#1572)', () => {
    render(<RegisterPage turnstileSiteKey={null} />);

    expect(screen.getByLabelText('Name')).toHaveAccessibleDescription(
      'Shown next to what you write. In a public space, visitors see it too.',
    );
  });

  it('asks only for the name and the address, with the bot check (ADR 0065)', async () => {
    render(<RegisterPage turnstileSiteKey={null} />);

    expect(screen.getByLabelText('Name')).toBeInTheDocument();
    expect(screen.getByLabelText('Email')).toBeInTheDocument();
    expect(screen.queryByLabelText('Password', { exact: true })).toBeNull();
    expect(screen.queryByLabelText('Confirm password')).toBeNull();
    expect(screen.queryByRole('checkbox')).toBeNull();
    expect(document.querySelector('input[name="time_zone"]')).toBeNull();
    expect(screen.getByRole('link', { name: 'Already registered?' })).toHaveAttribute('href', '/login');

    await userEvent.type(screen.getByLabelText('Name'), 'Grace Hopper');
    await userEvent.type(screen.getByLabelText('Email'), 'grace@example.com');
    await userEvent.click(screen.getByRole('button', { name: 'Register' }));

    expect(posts.at(-1)).toEqual(['/register', { name: 'Grace Hopper', email: 'grace@example.com', turnstile_token: '', website: '' }]);
  });

  it('shows the answer of the form in the place of the form, with a link back to the sign-in', () => {
    const answer =
      'Check your inbox: we sent you an email with the next step. If nothing comes in a few minutes, check your spam folder and the address, then try again.';
    render(<RegisterPage turnstileSiteKey={null} status={answer} />);

    expect(screen.getByRole('status')).toHaveTextContent(answer);
    expect(screen.getByRole('link', { name: 'Back to sign in' })).toHaveAttribute('href', '/login');
    expect(screen.queryByLabelText('Email')).toBeNull();
    expect(screen.queryByRole('button', { name: 'Register' })).toBeNull();
  });

  it('waits for the bot check, then sends its token (#737)', async () => {
    render(<RegisterPage turnstileSiteKey="site-key" />);

    await userEvent.type(screen.getByLabelText('Name'), 'Grace Hopper');
    await userEvent.type(screen.getByLabelText('Email'), 'grace@example.com');
    expect(screen.getByRole('button', { name: 'Register' })).toBeDisabled();
    await userEvent.click(screen.getByRole('button', { name: 'Solve the bot check' }));
    expect(screen.getByRole('button', { name: 'Register' })).toBeEnabled();
    await userEvent.click(screen.getByRole('button', { name: 'Register' }));

    expect(posts.at(-1)?.[1]).toMatchObject({ turnstile_token: 'turnstile-ok', website: '' });
  });

  it('has no bot check without Turnstile keys, and hides the honeypot (#737)', () => {
    render(<RegisterPage turnstileSiteKey={null} />);

    expect(screen.queryByRole('button', { name: 'Solve the bot check' })).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Register' })).toBeEnabled();
    expect(document.querySelector('[aria-hidden="true"] input[name="website"]')).not.toBeNull();
  });
});

describe('RegisterPage from a link to a program (#1883)', () => {
  const LINE = 'Sign in, or create an account, to open this program.';

  it('says why the person is there, before the form', () => {
    const opens = true;
    render(<RegisterPage opensProgram={opens} />);

    const line = screen.getByText(LINE);
    expect(screen.getByLabelText('Name')).toHaveAccessibleDescription(
      `${LINE} Shown next to what you write. In a public space, visitors see it too.`,
    );
    expect(line.compareDocumentPosition(screen.getByLabelText('Email')) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
  });

  it('says nothing of a program without one', () => {
    const opens = false;
    render(<RegisterPage opensProgram={opens} />);

    expect(screen.queryByText(LINE)).toBeNull();
  });
});

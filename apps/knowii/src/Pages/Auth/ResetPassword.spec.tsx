import { describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import ResetPasswordPage from './ResetPassword';

// A test sets the errors of the form
const formErrors = vi.hoisted((): { current: Record<string, string> } => ({ current: {} }));

vi.mock('@inertiajs/react', async () => {
  const React = await import('react');
  return {
    Head: () => null,
    usePage: () => ({ props: { auth: { user: null } }, url: '/' }),
    Link: ({ children, href }: { children: React.ReactNode; href: string }) => <a href={href}>{children}</a>,
    useForm: (initial: Record<string, unknown>) => {
      const [data, setState] = React.useState(initial);
      return {
        data,
        setData: (key: string, value: unknown) => setState((current) => ({ ...current, [key]: value })),
        post: vi.fn(),
        reset: vi.fn(),
        processing: false,
        errors: formErrors.current,
      };
    },
  };
});
vi.mock('ziggy-js', () => ({ useRoute: () => (name: string) => `/${name}` }));
vi.mock('@/Components/Footer', () => ({ default: () => null }));

describe('ResetPasswordPage (ADR 0078)', () => {
  it('says that a new password has at least 12 characters and removes the API tokens, tied to the field', () => {
    render(<ResetPasswordPage token="a-token" email="ada@example.com" />);

    expect(
      screen.getByText('At least 12 characters. Use a password that you use nowhere else. A new password also removes your API tokens.'),
    ).toBeInTheDocument();
    expect(screen.getByLabelText('Password').getAttribute('aria-describedby')).toContain('password-hint');
  });

  it('ties each error to its field, after the hint (#1572)', () => {
    formErrors.current = { email: 'Ask for a new one.', password: 'Choose a password.' };
    try {
      render(<ResetPasswordPage token="a-token" email="ada@example.com" />);

      expect(screen.getByLabelText('Email')).toHaveAttribute('aria-invalid', 'true');
      expect(screen.getByLabelText('Email')).toHaveAccessibleDescription('Ask for a new one.');
      expect(screen.getByLabelText('Password')).toHaveAttribute('aria-invalid', 'true');
      expect(screen.getByLabelText('Password')).toHaveAccessibleDescription(
        'At least 12 characters. Use a password that you use nowhere else. A new password also removes your API tokens. Choose a password.',
      );
    } finally {
      formErrors.current = {};
    }
  });
});

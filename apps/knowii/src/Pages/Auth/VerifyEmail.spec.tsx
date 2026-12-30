import { afterEach, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { keepFilmPlace, readFilmPlace, readKeptText, writeKeptText } from '@knowii/common';
import VerifyEmailPage from './VerifyEmail';

vi.mock('@inertiajs/react', () => ({
  Head: () => null,
  Link: ({
    children,
    href,
    method: _method,
    as: _as,
    ...props
  }: {
    children: React.ReactNode;
    href: string;
    method?: string;
    as?: string;
  }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  useForm: () => ({ processing: false, post: vi.fn() }),
}));
vi.mock('ziggy-js', () => ({ useRoute: () => (name: string) => `/${name}` }));
vi.mock('@/Components/AuthenticationCard', () => ({ default: ({ children }: { children: React.ReactNode }) => <main>{children}</main> }));
vi.mock('@/Components/Footer', () => ({ default: () => null }));
vi.mock('@knowii/common', async (original) => ({
  ...(await original<object>()),
  useTypedPage: () => ({ props: { auth: { user: { cuid: 'u1' } } } }),
}));

afterEach(() => window.localStorage.clear());

it('removes what the browser keeps of the account, and only of this one, on "Log out" (#1622, #1937)', async () => {
  const text = { fields: { title: 'Draft', body: 'Not sent' }, changedAt: Date.now(), base: null };
  writeKeptText({ account: 'u1', kind: 'post', place: 's1' }, text);
  keepFilmPlace('u1', 'f1', 1450, 3720);
  keepFilmPlace('u2', 'f1', 1450, 3720);
  render(<VerifyEmailPage status="" />);

  await userEvent.click(screen.getByRole('link', { name: 'Log out' }));

  expect(readKeptText({ account: 'u1', kind: 'post', place: 's1' })).toBeNull();
  expect(readFilmPlace('u1', 'f1')).toBeNull();
  expect(readFilmPlace('u2', 'f1')).toBe(1450);
});

it('leads to the account settings, by the name of the page (#1580)', () => {
  render(<VerifyEmailPage status="" />);

  expect(screen.getByRole('link', { name: 'Account settings' })).toHaveAttribute('href', '/profile.show');
});

import { describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import LegalPage from './Show';

const auth = vi.hoisted(() => ({ user: null as { cuid: string } | null }));

vi.mock('@inertiajs/react', () => ({
  Head: ({ title }: { title: string }) => <title>{title}</title>,
  usePage: () => ({ props: { auth } }),
}));
vi.mock('@/Layouts/AppLayout', () => ({
  default: ({ children, browserPageTitle }: { children: React.ReactNode; browserPageTitle: string }) => (
    <main data-testid="app-layout" data-title={browserPageTitle}>
      {children}
    </main>
  ),
}));
vi.mock('@/Components/PageHeader', () => ({ default: () => <header /> }));
vi.mock('@/Components/Footer', () => ({ default: () => <footer /> }));

describe('LegalPage', () => {
  it('shows the HTML rendered by the server and the date of the last change', () => {
    render(<LegalPage title="Imprint" updated="2026-11-10" draft={false} html="<h1>Imprint</h1><p>Example Operator</p>" />);

    expect(screen.getByRole('heading', { level: 1, name: 'Imprint' })).toBeInTheDocument();
    expect(screen.getByText('Example Operator')).toBeInTheDocument();
    expect(screen.getByText('2026-11-10')).toHaveAttribute('dateTime', '2026-11-10');
    expect(screen.queryByRole('note')).not.toBeInTheDocument();
  });

  it('keeps the header of a member (#1580)', () => {
    Object.defineProperty(globalThis, 'route', { value: (name: string) => `/${name}`, writable: true });
    auth.user = { cuid: 'u1' };
    render(<LegalPage title="Imprint" updated={null} draft={false} html="<h1>Imprint</h1>" />);
    auth.user = null;

    expect(screen.getByTestId('app-layout')).toHaveAttribute('data-title', 'Imprint');
    expect(screen.getByRole('heading', { level: 1, name: 'Imprint' })).toBeInTheDocument();
  });

  it('says that a draft is not final', () => {
    render(<LegalPage title="Privacy policy" updated={null} draft={true} html="<h1>Privacy policy</h1>" />);

    expect(screen.getByRole('note')).toHaveTextContent('Draft: this text is not final yet.');
    expect(screen.queryByText(/Last updated/)).not.toBeInTheDocument();
  });
});

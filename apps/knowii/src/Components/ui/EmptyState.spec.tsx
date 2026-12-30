import { describe, expect, it } from 'vitest';
import { render, screen } from '@testing-library/react';
import { EmptyState } from './EmptyState';
import { Button } from './Button';

describe('EmptyState', () => {
  it('shows the title, the description and the action, and hides the icon from screen readers', () => {
    const { container } = render(
      <EmptyState icon="💬" title="No posts yet" description="Posts will show here." action={<Button>Write a post</Button>} />,
    );
    expect(screen.getByText('No posts yet')).toBeInTheDocument();
    expect(screen.getByText('Posts will show here.')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Write a post' })).toBeInTheDocument();
    expect(container.querySelector('[aria-hidden="true"]')).toHaveTextContent('💬');
  });

  it('renders without an icon, a description or an action', () => {
    const { container } = render(<EmptyState title="Nothing here" />);
    expect(screen.getByText('Nothing here')).toBeInTheDocument();
    expect(container.querySelector('[aria-hidden="true"]')).toBeNull();
  });

  it('shows the inline form without a box and without an icon', () => {
    const { container } = render(<EmptyState size="inline" icon="💬" title="No members yet" description="Invite the first one." />);
    expect(screen.getByText('No members yet')).toBeInTheDocument();
    expect(screen.getByText('Invite the first one.')).toBeInTheDocument();
    expect(container.querySelector('[aria-hidden="true"]')).toBeNull();
    expect(container.firstElementChild).not.toHaveClass('border');
    expect(container.firstElementChild).not.toHaveClass('text-center');
  });

  it.each(['box', 'inline'] as const)('keeps the action in the %s form', (size) => {
    render(<EmptyState size={size} title="No tags yet" action={<Button>New tag</Button>} />);
    const button = screen.getByRole('button', { name: 'New tag' });
    // 44 px on a touch screen, for each button and each link in it
    expect(button.parentElement).toHaveClass('[&_:is(a,button)]:touch-target');
  });

  it.each(['box', 'inline'] as const)('breaks a long word or an address in the %s form', (size) => {
    render(<EmptyState size={size} title="No result for “https://example.org/a-long-address”" description="ada.lovelace@example.org" />);
    expect(screen.getByText(/^No result for/)).toHaveClass('wrap-anywhere');
    expect(screen.getByText('ada.lovelace@example.org')).toHaveClass('wrap-anywhere');
  });

  it('has a heading only when the page asks for one', () => {
    const { rerender } = render(<EmptyState title="Start with a first space" />);
    expect(screen.queryByRole('heading')).toBeNull();

    rerender(<EmptyState title="Start with a first space" titleAs="h2" />);
    expect(screen.getByRole('heading', { level: 2, name: 'Start with a first space' })).toBeInTheDocument();
  });
});

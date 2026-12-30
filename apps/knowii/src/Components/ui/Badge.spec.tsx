import { describe, expect, it } from 'vitest';
import { render, screen } from '@testing-library/react';
import axe from 'axe-core';
import { FaBan, FaCheck, FaLock } from 'react-icons/fa6';
import type { BadgeProps } from './Badge';
import { BADGE_COLORS, Badge } from './Badge';

describe('Badge', () => {
  it('colors the border with the variant, without a mark', () => {
    render(
      <Badge variant="danger" icon={<FaBan />}>
        Cancelled
      </Badge>,
    );

    const badge = screen.getByText('Cancelled').parentElement;
    expect(badge).toHaveClass('border-danger-text', 'text-primary');
    expect(badge?.querySelector('[data-badge-mark]')).toBeNull();
  });

  it.each([
    ['success', 'border-success', 'text-success'],
    ['warning', 'border-warning', 'text-warning'],
    ['danger', 'border-danger-text', 'text-danger-text'],
  ] as const)('gives a state "%s" its own color, on the border and on the icon (#1602)', (variant, border, color) => {
    render(
      <Badge variant={variant} icon={<FaCheck />}>
        A state
      </Badge>,
    );

    const badge = screen.getByText('A state').parentElement;
    expect(badge).toHaveClass(border, 'text-primary');
    expect(badge?.querySelector('svg')?.parentElement).toHaveClass(color);
  });

  it('fills the label of something new as the count of what is new, and keeps a border for forced colors (#1602)', () => {
    render(<Badge variant="accent">New</Badge>);

    const badge = screen.getByText('New').parentElement;
    expect(badge).toHaveClass('border', 'border-transparent', 'bg-secondary', 'text-white');
    expect(badge?.className).not.toMatch(/bg-overlay|text-primary/);
  });

  // The page is older than the server: the map of the states has no row for a new one
  it('shows nothing for a state that it does not know, and not an empty box (#1602)', () => {
    const rows: Readonly<Record<string, BadgeProps>> = { draft: { children: 'Draft' } };
    const { container } = render(<Badge {...(rows['postponed'] as BadgeProps)} />);

    expect(container).toBeEmptyDOMElement();
  });

  // On a phone with text at 200 %, room that grows with the text left place for two letters (measured, #1602)
  it('keeps its icon in the line of the text, and room at the sides that does not grow with the text (#1602)', () => {
    render(
      <Badge variant="success" icon={<FaCheck />}>
        Correct answer
      </Badge>,
    );

    const badge = screen.getByText('Correct answer').parentElement;
    expect(badge).toHaveClass('inline-block', 'max-w-full', 'px-[8px]');
    expect(badge?.querySelector('svg')?.parentElement).toHaveClass('inline-block');
  });

  // `npm run tsc:spec` reads these lines: a line without its error fails there
  it('refuses a state without an icon, a variant that says nothing and an icon on something new, by its type (#1602)', () => {
    // @ts-expect-error A color never stands alone
    render(<Badge variant="success">Published</Badge>);
    // @ts-expect-error A color never stands alone
    render(<Badge variant="warning">Draft</Badge>);
    // @ts-expect-error A color never stands alone
    render(<Badge variant="danger">Cancelled</Badge>);
    // @ts-expect-error The fill says it, and an icon has no color on it
    render(<Badge variant="accent" icon={<FaCheck />} children="New" />);
    // @ts-expect-error "Information" says nothing: a fact is neutral
    render(<Badge variant="info">Free preview</Badge>);
    // @ts-expect-error A tag that people name carries no state
    render(<Badge variant="success" color="green" icon={<FaCheck />} children="Founder" />);

    expect(screen.getByText('Published')).toBeInTheDocument();
  });

  it.each(BADGE_COLORS)('takes the color %s for its border and its mark, and keeps the text in the color of all text (#1389)', (color) => {
    render(<Badge color={color}>Founder</Badge>);

    const badge = screen.getByText('Founder').parentElement;
    expect(badge).toHaveClass(`border-tag-${color}`, 'text-primary');
    expect(badge?.className).not.toMatch(/border-border-strong/);
    const mark = badge?.querySelector('[data-badge-mark]');
    expect(mark).toHaveClass(`bg-tag-${color}`);
    expect(mark).toHaveAttribute('aria-hidden', 'true');
    expect(badge).toHaveTextContent(/^Founder$/);
  });

  it('puts the mark of the color before an icon, and gives the icon the color of secondary text (#1389)', () => {
    render(
      <Badge color="teal" icon={<FaLock />}>
        Onboarded
      </Badge>,
    );

    const badge = screen.getByText('Onboarded').parentElement;
    const [mark, icon] = Array.from(badge?.querySelectorAll('[aria-hidden="true"]') ?? []);
    expect(mark).toHaveAttribute('data-badge-mark');
    expect(icon).toHaveClass('text-muted');
    expect(icon?.querySelector('svg')).not.toBeNull();
  });

  it('has no automated violation (axe), with every color', async () => {
    const { container } = render(
      <p>
        {BADGE_COLORS.map((color) => (
          <Badge key={color} color={color}>
            {color}
          </Badge>
        ))}
      </p>,
    );
    expect((await axe.run(container)).violations.map((violation) => violation.id)).toEqual([]);
  });
});

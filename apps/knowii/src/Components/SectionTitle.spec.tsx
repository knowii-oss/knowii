import { describe, expect, it } from 'vitest';
import { render, screen } from '@testing-library/react';
import SectionTitle from './SectionTitle';

describe('SectionTitle', () => {
  it('is a title and its description, without a bar in the magenta (#1602)', () => {
    const { container } = render(<SectionTitle title="Your name" description="Other members see it." />);

    expect(screen.getByRole('heading', { level: 2, name: 'Your name' })).toBeInTheDocument();
    expect(screen.getByText('Other members see it.')).toBeInTheDocument();
    expect(container.querySelector('[aria-hidden]')).toBeNull();
    expect(container.innerHTML).not.toMatch(/secondary/);
  });
});

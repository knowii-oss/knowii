import { afterAll, beforeAll, describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import axe from 'axe-core';
import type { RunningProgram } from '@knowii/common';
import { PROGRAM_COMMUNITY, programStepOf } from '@/test-utils/programs';
import { RunningProgramCard } from './RunningProgramCard';

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
}));

let previousRoute: unknown;
beforeAll(() => {
  previousRoute = (globalThis as { route?: unknown }).route;
  Object.defineProperty(globalThis, 'route', {
    value: (name: string, params?: Record<string, string>) => `/${[name, ...Object.values(params ?? {})].join('/')}`,
    writable: true,
  });
});
afterAll(() => {
  Object.defineProperty(globalThis, 'route', { value: previousRoute, writable: true });
});

const running: RunningProgram = {
  cuid: 'p1',
  title: 'Notes that work',
  slug: 'notes-that-work',
  emoji: '🌱',
  steps: 7,
  done: 3,
  next: programStepOf('a', { title: 'Link two notes', minutes: 9 }),
};

describe('the program of a member on the community home (#1864)', () => {
  it('names the program and its next step, with one press to go on', async () => {
    render(<RunningProgramCard community={PROGRAM_COMMUNITY} program={running} />);

    expect(screen.getByRole('region', { name: 'Notes that work' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Notes that work' })).toHaveAttribute('href', '/programs.show/tests/notes-that-work');
    expect(screen.getByText('Next:').parentElement).toHaveTextContent('Next: Link two notes, 9 min');
    expect(screen.getByText('3 of 7 steps done')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Continue' })).toHaveAttribute('href', '/programs.continue/tests/notes-that-work');
    expect((await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
  });

  it('opens a web address from here, in a new tab', () => {
    const next = programStepOf('a', { type: 'link', target: { type: 'link', url: 'https://www.example.com/video' } });
    render(<RunningProgramCard community={PROGRAM_COMMUNITY} program={{ ...running, next }} />);

    const link = screen.getByRole('link', { name: 'Continue (opens in a new tab)' });
    expect(link).toHaveAttribute('href', 'https://www.example.com/video');
    expect(link).toHaveAttribute('rel', 'noopener noreferrer');
    expect(screen.getByText('Next:').parentElement).toHaveTextContent('example.com, 10 min');
  });

  it('is not there without a program', () => {
    const { container } = render(<RunningProgramCard community={PROGRAM_COMMUNITY} program={null} />);

    expect(container).toBeEmptyDOMElement();
  });
});

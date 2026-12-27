import { afterAll, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import { router } from '@inertiajs/react';
import type { RunningProgram } from '@knowii/common';
import { AppDataProvider, knowiiApiClient } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import { followedOf, programOf, PROGRAM_COMMUNITY, programStepOf } from '@/test-utils/programs';
import { RunningProgramCard } from './RunningProgramCard';

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  router: { reload: vi.fn(), on: vi.fn() },
}));
Element.prototype.scrollIntoView = () => undefined;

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

const { programs } = knowiiApiClient.communities;
const cardOf = (program: RunningProgram | null) => (
  <AppDataProvider>
    <main>
      <h1>Tests</h1>
      <RunningProgramCard community={PROGRAM_COMMUNITY} program={program} />
    </main>
    <Toaster />
  </AppDataProvider>
);

describe('the program of a member on the community home (#1864)', () => {
  it('names the program and its next step, with one press to go on', async () => {
    render(cardOf(running));

    expect(screen.getByRole('region', { name: 'Notes that work' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Notes that work' })).toHaveAttribute('href', '/programs.show/tests/notes-that-work');
    expect(screen.getByText('Next:').parentElement).toHaveTextContent('Next: Link two notes, Lesson, 9 min');
    expect(screen.getByText('3 of 7 steps done')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Continue' })).toHaveAttribute('href', '/programs.continue/tests/notes-that-work');
    expect((await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
  });

  it('opens a web address from here, in a new tab', () => {
    const next = programStepOf('a', { type: 'link', target: { type: 'link', url: 'https://www.example.com/video' } });
    render(cardOf({ ...running, next }));

    const link = screen.getByRole('link', { name: 'Continue (opens in a new tab)' });
    expect(link).toHaveAttribute('href', 'https://www.example.com/video');
    expect(link).toHaveAttribute('target', '_blank');
    expect(link).toHaveAttribute('rel', 'noopener noreferrer');
    expect(screen.getByText('Next:').parentElement).toHaveTextContent('example.com, 10 min');
  });

  it('says the day of an event to come, when nothing else is left to do now (#1865)', async () => {
    const eventAt = (from: number) =>
      programStepOf('live', {
        title: 'The weekly review',
        type: 'event',
        target: { type: 'event', cuid: 'e', slug: 'review', space: { cuid: 'l', slug: 'live' } },
        event: {
          starts_at: new Date(Date.now() + from * 3_600_000),
          ends_at: new Date(Date.now() + (from + 1) * 3_600_000),
          state: 'published',
          has_replay: false,
        },
      });
    const { rerender } = render(cardOf({ ...running, done: 6, next: eventAt(48) }));
    const day = new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'long' }).format(new Date(Date.now() + 48 * 3_600_000));
    const event = screen.getByRole('link', { name: 'The weekly review' });
    expect(event.closest('p')).toHaveTextContent(new RegExp(`^On ${day}, \\d\\d:\\d\\d: The weekly review$`));
    // With the program beside it
    expect(event).toHaveAttribute('href', '/events.show/tests/live/review/notes-that-work');
    expect(screen.getByText('6 of 7 steps done')).toBeInTheDocument();
    // Nothing to do now
    expect(screen.queryByRole('link', { name: /Continue/ })).toBeNull();
    expect(screen.queryByText('Next:')).toBeNull();
    expect((await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);

    // It started: it is a step to do
    rerender(cardOf({ ...running, done: 6, next: eventAt(-0.5) }));
    expect(screen.getByRole('link', { name: 'Continue' })).toBeInTheDocument();
    expect(screen.getByText('Next:')).toBeInTheDocument();
  });

  it('is not there without a program', () => {
    const { container } = render(<RunningProgramCard community={PROGRAM_COMMUNITY} program={null} />);

    expect(container).toBeEmptyDOMElement();
  });

  describe('after a web address opened from here', () => {
    const LINK = programStepOf('v', { title: 'The video', type: 'link', target: { type: 'link', url: 'https://www.example.com/video' } });
    const open = async () => {
      const view = render(cardOf({ ...running, next: LINK }));
      expect(screen.queryByText('Did it?')).toBeNull();
      const link = screen.getByRole('link', { name: 'Continue (opens in a new tab)' });
      link.addEventListener('click', (event) => event.preventDefault());
      await userEvent.click(link);
      return view;
    };
    const press = () => userEvent.click(screen.getByRole('button', { name: 'Mark as done' }));
    const answersWith = (progress: object) =>
      vi.spyOn(programs, 'markStep').mockResolvedValue({
        ok: true,
        message: '',
        data: followedOf(programOf([LINK]), progress),
      });

    beforeEach(() => vi.mocked(router.reload).mockReset());

    it('asks "Did it?", marks the step in one press, and the next "Continue" gets the focus', async () => {
      const mark = answersWith({});
      const { rerender } = await open();
      expect(screen.getByText('Did it?')).toBeInTheDocument();
      expect((await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);

      await press();
      expect(mark).toHaveBeenCalledWith('c1', 'p1', 'v');
      const options = vi.mocked(router.reload).mock.calls[0]?.[0];
      expect(options?.only).toEqual(['runningProgram']);
      rerender(cardOf(running));
      act(() => options?.onFinish?.({} as never));
      expect(screen.queryByText('Did it?')).toBeNull();
      await waitFor(() => expect(screen.getByRole('link', { name: 'Continue' })).toHaveFocus());
    });

    it('says that the program is complete, and the title of the page gets the focus when the card goes', async () => {
      answersWith({ completed_at: new Date() });
      const { rerender } = await open();
      await press();
      expect(await screen.findByText('You completed this program.')).toBeInTheDocument();

      const options = vi.mocked(router.reload).mock.calls[0]?.[0];
      rerender(cardOf(null));
      expect(screen.queryByRole('region', { name: 'Notes that work' })).toBeNull();
      act(() => options?.onFinish?.({} as never));
      await waitFor(() => expect(screen.getByRole('heading', { level: 1 })).toHaveFocus());
    });

    it('keeps the button when the server does not answer, and reads the card again when the step is gone', async () => {
      const mark = vi.spyOn(programs, 'markStep').mockResolvedValue({ ok: false, status: 0, message: 'x', errors: {} });
      await open();
      await press();
      expect(await screen.findByText('This step is not marked as done.')).toBeInTheDocument();
      expect(screen.getByText(/^Could not reach the server\. /)).toBeInTheDocument();
      expect(router.reload).not.toHaveBeenCalled();

      mark.mockResolvedValue({ ok: false, status: 404, message: 'Not found', errors: {} });
      await press();
      expect(await screen.findByText('This step is not in the program any more.')).toBeInTheDocument();
      expect(router.reload).toHaveBeenCalledTimes(1);
    });

    it('says that the person is signed out, with the way to the sign-in', async () => {
      vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('')));
      vi.spyOn(programs, 'markStep').mockResolvedValue({ ok: false, status: 401, message: 'Unauthenticated.', errors: {} });
      await open();
      await press();
      expect(await screen.findByText('This step is not marked as done: you are signed out.')).toBeInTheDocument();
      expect(screen.getByRole('link', { name: 'Sign in' })).toHaveAttribute('href', '/login');
      expect(screen.queryByText('Unauthenticated.')).toBeNull();
      vi.unstubAllGlobals();
    });

    it('reads the card again when the person left the program in another tab', async () => {
      vi.spyOn(programs, 'markStep').mockResolvedValue({ ok: false, status: 422, message: 'Start it first', errors: {} });
      vi.spyOn(programs, 'get').mockResolvedValue({ ok: true, message: '', data: programOf([LINK], { can_start: true }) });
      await open();
      await press();
      expect(await screen.findByText('You left this program.')).toBeInTheDocument();
      expect(screen.queryByText('Start it first')).toBeNull();
      expect(router.reload).toHaveBeenCalledTimes(1);
    });
  });
});

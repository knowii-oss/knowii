import type { MockInstance } from 'vitest';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { ApiResult, GettingStarted } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import { gettingStartedFixture } from '@/test-utils/getting-started';
import { GettingStartedSection } from './GettingStartedSection';

const inertia = vi.hoisted(() => ({ replaceProp: vi.fn() }));

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  router: { replaceProp: inertia.replaceProp },
}));
vi.mock('ziggy-js', () => ({
  useRoute: () => (name: string, params?: Record<string, string>) => `/${[name, ...Object.values(params ?? {})].join('/')}`,
}));

// jsdom has no scrolling: the focus helper scrolls the element that gets the focus into view
Element.prototype.scrollIntoView = () => undefined;

const AXE_OPTIONS = { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } };
const violations = async () => (await axe.run(document.body, AXE_OPTIONS)).violations.map((violation) => violation.id);

const community = { cuid: 'c1', name: 'Garden Club', slug: 'garden' };
const saved = (state: GettingStarted['state']): ApiResult<GettingStarted> => ({
  ok: true,
  message: '',
  data: gettingStartedFixture({}, { card: { state } }),
});
const refused: ApiResult<GettingStarted> = { ok: false, status: 422, message: 'Getting started is done', errors: {} };

let update: MockInstance<typeof knowiiApiClient.communities.gettingStarted.update>;
beforeEach(() => {
  inertia.replaceProp.mockClear();
  update = vi.spyOn(knowiiApiClient.communities.gettingStarted, 'update');
});
afterEach(() => {
  vi.restoreAllMocks();
});

const hidden = gettingStartedFixture({ profile: true, landing_space: true }, { card: { state: 'hidden' } });

describe('the section "Getting started" of the page "About" (#1398, design 6.4)', () => {
  it('shows nothing without a hidden card', () => {
    const { container } = render(<GettingStartedSection card={null} community={community} />);

    expect(container).toBeEmptyDOMElement();
  });

  it('shows the count, then the card again with one request: the status line gets the focus', async () => {
    let answer: (result: ApiResult<GettingStarted>) => void = () => undefined;
    update.mockReturnValue(new Promise((resolve) => (answer = resolve)));
    const { rerender } = render(<GettingStartedSection card={hidden} community={community} />);

    const section = screen.getByRole('region', { name: 'Getting started' });
    expect(within(section).getByRole('heading', { level: 2, name: 'Getting started' })).toBeInTheDocument();
    expect(within(section).getByText('2 of 3 steps done.')).toBeInTheDocument();
    expect(await violations()).toEqual([]);

    const show = within(section).getByRole('button', { name: 'Show on the community home' });
    await userEvent.click(show);
    expect(show).toHaveAttribute('aria-busy', 'true');
    expect(show).toHaveFocus();
    await userEvent.keyboard('{Enter}');
    expect(update).toHaveBeenCalledExactlyOnceWith('c1', 'open');

    await act(async () => answer(saved('open')));
    const status = within(section).getByRole('status');
    expect(status).toHaveTextContent('Shown on the community home.');
    expect(status).toHaveFocus();
    expect(within(status).getByRole('link', { name: 'community home' })).toHaveAttribute('href', '/communities.show/garden');
    expect(screen.queryByRole('button')).toBeNull();
    expect(inertia.replaceProp).toHaveBeenCalledExactlyOnceWith('gettingStarted', null);
    expect(await violations()).toEqual([]);

    // The prop is null from now on: the status line and its focus stay
    rerender(<GettingStartedSection card={null} community={community} />);
    expect(screen.getByRole('status')).toHaveFocus();
  });

  it('changes nothing on the page that the member opened before the answer', async () => {
    let answer: (result: ApiResult<GettingStarted>) => void = () => undefined;
    update.mockReturnValue(new Promise((resolve) => (answer = resolve)));
    const { unmount } = render(<GettingStartedSection card={hidden} community={community} />);
    await userEvent.click(screen.getByRole('button', { name: 'Show on the community home' }));

    unmount();
    await act(async () => answer(saved('open')));

    expect(inertia.replaceProp).not.toHaveBeenCalled();
  });

  it('takes the error away when the member tries again', async () => {
    let answer: (result: ApiResult<GettingStarted>) => void = () => undefined;
    update.mockResolvedValueOnce(refused).mockReturnValueOnce(new Promise((resolve) => (answer = resolve)));
    render(<GettingStartedSection card={hidden} community={community} />);
    const button = screen.getByRole('button', { name: 'Show on the community home' });
    await userEvent.click(button);
    expect(await screen.findByRole('alert')).toBeInTheDocument();

    await userEvent.click(button);
    expect(button).toHaveAttribute('aria-busy', 'true');
    expect(screen.queryByRole('alert')).toBeNull();

    await act(async () => answer(saved('open')));
    expect(screen.getByRole('status')).toHaveFocus();
  });

  it('sends one request for two clicks at the same moment', async () => {
    update.mockResolvedValue(saved('open'));
    render(<GettingStartedSection card={hidden} community={community} />);
    const button = screen.getByRole('button', { name: 'Show on the community home' });

    await act(async () => {
      button.click();
      button.click();
    });

    expect(screen.getByRole('status')).toHaveFocus();
    expect(update).toHaveBeenCalledOnce();
  });

  it('keeps the button and the focus when the request fails', async () => {
    update.mockResolvedValue(refused);
    render(<GettingStartedSection card={hidden} community={community} />);

    const show = screen.getByRole('button', { name: 'Show on the community home' });
    await userEvent.click(show);

    expect(await screen.findByRole('alert')).toHaveTextContent('Getting started is done');
    expect(show).toHaveFocus();
    expect(show).toHaveAccessibleDescription('Getting started is done');
    expect(inertia.replaceProp).not.toHaveBeenCalled();
    expect(await violations()).toEqual([]);
  });
});

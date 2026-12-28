import type { MockInstance } from 'vitest';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { ApiResult, GettingStarted } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import { gettingStartedFixture } from '@/test-utils/getting-started';
import { GettingStartedCard } from './GettingStartedCard';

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
let get: MockInstance<typeof knowiiApiClient.communities.gettingStarted.get>;
beforeEach(() => {
  inertia.replaceProp.mockClear();
  update = vi.spyOn(knowiiApiClient.communities.gettingStarted, 'update');
  get = vi
    .spyOn(knowiiApiClient.communities.gettingStarted, 'get')
    .mockResolvedValue({ ok: false, status: 500, message: 'No', errors: {} });
});
afterEach(() => {
  vi.restoreAllMocks();
});

/**
 * The card as the home of the community shows it, under the title of the page
 */
const home = (card: GettingStarted | null) => (
  <main>
    <h1>Garden Club</h1>
    <GettingStartedCard card={card} community={community} />
  </main>
);
const dashboard = (card: GettingStarted | null) => (
  <main>
    <h1>Dashboard</h1>
    <GettingStartedCard card={card} />
  </main>
);
const ofCommunity = (cuid: string, name: string) => ({ community: { cuid, name, slug: cuid } });
const allDone = { profile: true, landing_space: true, first_post: true };
const finished = gettingStartedFixture(allDone, { card: { state: 'done' } });

describe('the "Getting started" card on the community home (#1398, design 6.2)', () => {
  it('shows nothing without a card', () => {
    render(home(null));

    expect(screen.queryByRole('region')).toBeNull();
    expect(screen.queryByRole('status')).toBeNull();
  });

  it('shows the three steps, the state of each one in a word, and the progress', async () => {
    render(home(gettingStartedFixture({ profile: true })));

    const card = screen.getByRole('region', { name: 'Getting started' });
    expect(within(card).getByRole('heading', { level: 2, name: 'Getting started' })).toBeInTheDocument();
    expect(within(card).getByText('A few steps to find your way around. Each one ticks itself when you do it.')).toBeInTheDocument();
    expect(within(card).getByText('1 of 3 done')).toBeInTheDocument();
    const steps = within(card).getAllByRole('listitem');
    expect(steps.map((step) => step.textContent)).toEqual([
      'Done: Complete your profileAdd a picture or a headline so members know who you are.',
      'To do: Read WelcomeThe team put the essentials there.',
      'To do: Write your first post or messageSay hello, ask a question or answer someone.',
    ]);
    expect(within(card).getByRole('link', { name: 'Complete your profile' })).toHaveAttribute('href', '/profile.show');
    expect(within(card).getByRole('link', { name: 'Read Welcome' })).toHaveAttribute('href', '/spaces.show/garden/welcome');
    expect(within(card).getByRole('button', { name: 'Hide' })).toHaveAccessibleDescription('You can show it again from the About page.');
    expect(within(card).queryByRole('link', { name: 'Open Garden Club' })).toBeNull();
    expect(await violations()).toEqual([]);
  });

  it.each([
    [
      { programs: 1, program: { cuid: 'p1', title: 'Notes that work', slug: 'notes-that-work' } },
      'Start with Notes that work',
      'This program shows you the next step.',
      '/programs.show/garden/notes-that-work',
    ],
    [{ programs: 2 }, 'Choose where to start', '2 programs. Each one shows you the next step.', '/programs.index/garden'],
    // One is marked, and the member started another one
    [{ programs: 1 }, 'Choose where to start', 'This program shows you the next step.', '/programs.index/garden'],
  ])('leads to the program that is marked "Start here", or to the list of several (#1864): %j', async (details, label, help, href) => {
    const card = gettingStartedFixture();
    render(home({ ...card, steps: [...(card.steps ?? []), { key: 'program', done: false, ...details }] }));

    const link = screen.getByRole('link', { name: label });
    expect(link).toHaveAttribute('href', href);
    expect(link.closest('li')).toHaveTextContent(help);
    expect(await violations()).toEqual([]);
  });

  it('shows two steps without a landing space', async () => {
    render(home(gettingStartedFixture({ first_post: true }, { space: null })));

    expect(screen.getAllByRole('listitem')).toHaveLength(2);
    expect(screen.getByText('1 of 2 done')).toBeInTheDocument();
    expect(screen.getByText('Write your first post or message')).toBeInTheDocument();
    expect(screen.getAllByRole('link')).toHaveLength(2);
    expect(await violations()).toEqual([]);
  });

  it('leads the first post to the space that the server gives, whatever the landing space takes', () => {
    render(home(gettingStartedFixture({}, { space: { type: 'pages' }, postSpace: { name: 'Talk', slug: 'talk', type: 'chat' } })));

    expect(screen.getByRole('link', { name: 'Read Welcome' })).toHaveAttribute('href', '/spaces.show/garden/welcome');
    expect(screen.getByRole('link', { name: 'Write your first post or message' })).toHaveAttribute('href', '/spaces.show/garden/talk');
  });

  it('has other words, and no link, when no space takes a post of the member', async () => {
    render(home(gettingStartedFixture({}, { postSpace: null })));

    expect(screen.queryByText('Write your first post or message')).toBeNull();
    const step = screen.getByText('Write your first comment or message').closest('li') as HTMLElement;
    expect(step).toHaveTextContent('Under a resource or an event, or to another member.');
    expect(within(step).queryByRole('link')).toBeNull();
    expect(await violations()).toEqual([]);
  });

  it('hides the card with one request: a status line takes its place and the focus', async () => {
    let answer: (result: ApiResult<GettingStarted>) => void = () => undefined;
    update.mockReturnValue(new Promise((resolve) => (answer = resolve)));
    render(home(gettingStartedFixture()));

    const hide = screen.getByRole('button', { name: 'Hide' });
    await userEvent.click(hide);
    expect(hide).toHaveAttribute('aria-busy', 'true');
    expect(hide).toHaveFocus();
    await userEvent.keyboard('{Enter}');
    expect(update).toHaveBeenCalledExactlyOnceWith('c1', 'hidden');

    await act(async () => answer(saved('hidden')));
    expect(screen.queryByRole('region')).toBeNull();
    const status = screen.getByRole('status');
    expect(status).toHaveTextContent('Getting started is hidden. You can show it again from the About page of Garden Club.');
    expect(status).toHaveFocus();
    expect(within(status).getByRole('link', { name: 'About' })).toHaveAttribute('href', '/communities.about/garden');
    expect(inertia.replaceProp).toHaveBeenCalledExactlyOnceWith('gettingStarted', null);
    expect(await violations()).toEqual([]);
  });

  it('changes nothing on the page that the member opened before the answer', async () => {
    let answer: (result: ApiResult<GettingStarted>) => void = () => undefined;
    update.mockReturnValue(new Promise((resolve) => (answer = resolve)));
    const { unmount } = render(home(gettingStartedFixture()));
    await userEvent.click(screen.getByRole('button', { name: 'Hide' }));

    unmount();
    await act(async () => answer(saved('hidden')));

    expect(inertia.replaceProp).not.toHaveBeenCalled();
  });

  it('takes the error away when the member tries again', async () => {
    let answer: (result: ApiResult<GettingStarted>) => void = () => undefined;
    update.mockResolvedValueOnce(refused).mockReturnValueOnce(new Promise((resolve) => (answer = resolve)));
    render(home(gettingStartedFixture()));
    const button = screen.getByRole('button', { name: 'Hide' });
    await userEvent.click(button);
    expect(await screen.findByRole('alert')).toBeInTheDocument();

    await userEvent.click(button);
    expect(button).toHaveAttribute('aria-busy', 'true');
    expect(screen.queryByRole('alert')).toBeNull();

    await act(async () => answer(saved('hidden')));
    expect(screen.getByRole('status')).toHaveFocus();
  });

  it('sends one request for two clicks at the same moment', async () => {
    update.mockResolvedValue(saved('hidden'));
    render(home(gettingStartedFixture()));
    const button = screen.getByRole('button', { name: 'Hide' });

    await act(async () => {
      button.click();
      button.click();
    });

    expect(screen.getByRole('status')).toHaveFocus();
    expect(update).toHaveBeenCalledOnce();
  });

  it('keeps the card, the focus and the words of the server when the request fails', async () => {
    update.mockResolvedValueOnce(refused).mockResolvedValueOnce(saved('hidden'));
    render(home(gettingStartedFixture()));

    const hide = screen.getByRole('button', { name: 'Hide' });
    await userEvent.click(hide);

    expect(await screen.findByRole('alert')).toHaveTextContent('Getting started is done');
    expect(screen.getByRole('region', { name: 'Getting started' })).toBeInTheDocument();
    expect(hide).toHaveFocus();
    expect(hide).toHaveAccessibleDescription('You can show it again from the About page. Getting started is done');
    expect(inertia.replaceProp).not.toHaveBeenCalled();
    expect(await violations()).toEqual([]);

    await userEvent.click(hide);
    expect(await screen.findByRole('status')).toHaveFocus();
    expect(screen.queryByRole('alert')).toBeNull();
  });

  it('shows a finished card one last time, and "Close" gives the focus to the title of the page', async () => {
    render(home(finished));

    const card = screen.getByRole('region', { name: 'You are all set' });
    expect(within(card).getByText('You finished getting started in Garden Club.')).toBeInTheDocument();
    expect(within(card).getAllByText('Done:')).toHaveLength(3);
    expect(within(card).queryByRole('button', { name: 'Hide' })).toBeNull();
    expect(within(card).queryByText(/of 3 done/)).toBeNull();
    expect(await violations()).toEqual([]);

    await userEvent.click(within(card).getByRole('button', { name: 'Close' }));
    expect(screen.queryByRole('region')).toBeNull();
    expect(screen.getByRole('heading', { level: 1 })).toHaveFocus();
    // The page load stored it: the screen sends nothing
    expect(update).not.toHaveBeenCalled();
    expect(inertia.replaceProp).toHaveBeenCalledExactlyOnceWith('gettingStarted', null);
  });
});

describe('the card when the props of the page load again', () => {
  it('keeps a finished card until "Close", also when the server gives no card anymore', async () => {
    const { rerender } = render(home(finished));

    rerender(home(null));
    rerender(home(null));
    expect(screen.getByRole('region', { name: 'You are all set' })).toBeInTheDocument();

    await userEvent.click(screen.getByRole('button', { name: 'Close' }));
    rerender(home(null));
    rerender(home(finished));
    expect(screen.queryByRole('region')).toBeNull();
  });

  it('keeps a finished card of the dashboard when the server gives the card of the next community', () => {
    const { rerender } = render(dashboard({ ...finished, ...ofCommunity('c1', 'Garden Club') }));

    rerender(dashboard(gettingStartedFixture({}, { card: ofCommunity('c2', 'Kitchen') })));

    expect(screen.getByText('You finished getting started in Garden Club.')).toBeInTheDocument();
    expect(screen.queryByText(/Kitchen/)).toBeNull();
  });

  it('follows the steps of an open card, up to its end', () => {
    const { rerender } = render(home(gettingStartedFixture()));

    rerender(home(gettingStartedFixture({ profile: true })));
    expect(screen.getByText('1 of 3 done')).toBeInTheDocument();
    rerender(home(finished));
    expect(screen.getByRole('region', { name: 'You are all set' })).toBeInTheDocument();
    rerender(home(null));
    expect(screen.getByRole('region', { name: 'You are all set' })).toBeInTheDocument();
  });

  it('shows a card that comes later', () => {
    const { rerender } = render(home(null));

    rerender(home(gettingStartedFixture()));

    expect(screen.getByRole('region', { name: 'Getting started' })).toBeInTheDocument();
  });

  it('keeps the status line and its focus after "Hide"', async () => {
    update.mockResolvedValue(saved('hidden'));
    const { rerender } = render(dashboard(gettingStartedFixture({}, { card: ofCommunity('c1', 'Garden Club') })));
    await userEvent.click(screen.getByRole('button', { name: 'Hide' }));

    rerender(dashboard(null));
    rerender(dashboard(gettingStartedFixture({}, { card: ofCommunity('c2', 'Kitchen') })));

    expect(screen.getByRole('status')).toHaveFocus();
    expect(screen.getByRole('status')).toHaveTextContent('page of Garden Club.');
    expect(screen.queryByRole('region')).toBeNull();
  });
});

describe('the card when the window gets the focus again: another tab may have changed it', () => {
  const answer = (data: GettingStarted): ApiResult<GettingStarted> => ({ ok: true, message: '', data });
  const windowFocus = () => act(async () => void fireEvent.focus(window));

  it('becomes the status line when another tab hid the card', async () => {
    get.mockResolvedValue(saved('hidden'));
    render(home(gettingStartedFixture()));

    await windowFocus();

    expect(get).toHaveBeenCalledExactlyOnceWith('c1');
    expect(screen.queryByRole('region')).toBeNull();
    expect(screen.getByRole('status')).toHaveTextContent('Getting started is hidden.');
    // The focus was not in the card: it stays where it was
    expect(screen.getByRole('status')).not.toHaveFocus();
    expect(inertia.replaceProp).toHaveBeenCalledExactlyOnceWith('gettingStarted', null);

    await windowFocus();
    expect(get).toHaveBeenCalledOnce();
  });

  it('gives the focus to the status line when the focus was in the card', async () => {
    get.mockResolvedValue(saved('hidden'));
    render(home(gettingStartedFixture()));
    screen.getByRole('button', { name: 'Hide' }).focus();

    await windowFocus();

    expect(screen.getByRole('status')).toHaveFocus();
  });

  it('shows the finished card when another tab finished it, and "Close" gets the focus of "Hide"', async () => {
    get.mockResolvedValue(answer(finished));
    render(dashboard(gettingStartedFixture({}, { card: { community } })));
    screen.getByRole('button', { name: 'Hide' }).focus();

    await windowFocus();

    expect(screen.getByRole('region', { name: 'You are all set' })).toBeInTheDocument();
    // The answer of the API does not name the community: the card of the dashboard keeps it
    expect(screen.getByRole('link', { name: 'Open Garden Club' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Close' })).toHaveFocus();
    expect(inertia.replaceProp).toHaveBeenCalledExactlyOnceWith('gettingStarted', { ...finished, community });
    expect(update).not.toHaveBeenCalled();

    await windowFocus();
    expect(get).toHaveBeenCalledOnce();
  });

  it('finishes the card when its last step was done in another tab', async () => {
    get.mockResolvedValue(answer(gettingStartedFixture(allDone)));
    update.mockResolvedValue(answer(finished));
    render(home(gettingStartedFixture()));

    await windowFocus();

    expect(update).toHaveBeenCalledExactlyOnceWith('c1', 'done');
    expect(screen.getByRole('region', { name: 'You are all set' })).toBeInTheDocument();
  });

  it('ticks the steps, also when the page renders again with its first props', async () => {
    get.mockResolvedValue(answer(gettingStartedFixture({ profile: true })));
    const first = gettingStartedFixture();
    const { rerender } = render(home(first));

    await windowFocus();
    expect(screen.getByText('1 of 3 done')).toBeInTheDocument();
    rerender(home(first));
    expect(screen.getByText('1 of 3 done')).toBeInTheDocument();

    // Nothing new: the history of the tab is not written again
    await windowFocus();
    expect(inertia.replaceProp).toHaveBeenCalledOnce();
  });

  it('keeps the card when the server does not answer', async () => {
    get.mockResolvedValue({ ok: false, status: 500, message: 'No', errors: {} });
    render(home(gettingStartedFixture()));

    await windowFocus();

    expect(screen.getByRole('region', { name: 'Getting started' })).toBeInTheDocument();
    expect(screen.queryByRole('alert')).toBeNull();
    expect(inertia.replaceProp).not.toHaveBeenCalled();
  });

  it('ignores an answer that comes after "Hide"', async () => {
    let late: (result: ApiResult<GettingStarted>) => void = () => undefined;
    get.mockReturnValue(new Promise((resolve) => (late = resolve)));
    update.mockResolvedValue(saved('hidden'));
    render(home(gettingStartedFixture()));

    await windowFocus();
    await userEvent.click(screen.getByRole('button', { name: 'Hide' }));
    await waitFor(() => expect(screen.getByRole('status')).toHaveFocus());
    await act(async () => late(answer(gettingStartedFixture({ profile: true }))));

    expect(screen.queryByRole('region')).toBeNull();
    expect(inertia.replaceProp).toHaveBeenCalledExactlyOnceWith('gettingStarted', null);
  });

  const later = () => {
    let resolve: (result: ApiResult<GettingStarted>) => void = () => undefined;
    const promise = new Promise<ApiResult<GettingStarted>>((done) => (resolve = done));
    return { promise, answer: (result: ApiResult<GettingStarted>) => act(async () => resolve(result)) };
  };
  const ticked = answer(gettingStartedFixture({ profile: true }));
  const allTicked = answer(gettingStartedFixture(allDone));
  const theEnd = () => screen.getByRole('region', { name: 'You are all set' });

  it('reads nothing while "Hide" runs', async () => {
    const hiding = later();
    update.mockReturnValue(hiding.promise);
    render(home(gettingStartedFixture()));
    await userEvent.click(screen.getByRole('button', { name: 'Hide' }));

    await windowFocus();

    expect(get).not.toHaveBeenCalled();
    await hiding.answer(saved('hidden'));
    expect(screen.getByRole('status')).toHaveFocus();
  });

  it('keeps the newer of two reads', async () => {
    const [first, second] = [later(), later()];
    get.mockReturnValueOnce(first.promise).mockReturnValueOnce(second.promise);
    render(home(gettingStartedFixture()));
    await windowFocus();
    await windowFocus();

    await second.answer(ticked);
    await first.answer(answer(gettingStartedFixture({ profile: true, first_post: true })));

    expect(screen.getByText('1 of 3 done')).toBeInTheDocument();
  });

  it('keeps the newer props of the page when an older read answers after them', async () => {
    const read = later();
    get.mockReturnValue(read.promise);
    const { rerender } = render(home(gettingStartedFixture()));
    await windowFocus();

    rerender(home(gettingStartedFixture({ profile: true, first_post: true })));
    await read.answer(ticked);

    expect(screen.getByText('2 of 3 done')).toBeInTheDocument();
    expect(inertia.replaceProp).not.toHaveBeenCalled();
  });

  it('changes nothing on the page that the member opened before the answer', async () => {
    const [read, finishing] = [later(), later()];
    get.mockReturnValueOnce(read.promise).mockResolvedValueOnce(allTicked);
    update.mockReturnValue(finishing.promise);
    const first = render(home(gettingStartedFixture()));
    await windowFocus();
    first.unmount();
    await read.answer(ticked);
    const second = render(home(gettingStartedFixture()));
    await windowFocus();
    second.unmount();
    await finishing.answer(answer(finished));

    expect(update).toHaveBeenCalledOnce();
    expect(inertia.replaceProp).not.toHaveBeenCalled();
  });

  it('stores the end of the card once for two focuses, and shows it', async () => {
    const finishing = later();
    get.mockResolvedValue(allTicked);
    update.mockReturnValueOnce(finishing.promise).mockResolvedValue(refused);
    render(home(gettingStartedFixture()));

    await windowFocus();
    await windowFocus();
    await finishing.answer(answer(finished));

    expect(update).toHaveBeenCalledOnce();
    expect(theEnd()).toBeInTheDocument();
  });

  it('asks again at the next focus when the end of the card was not stored', async () => {
    get.mockResolvedValue(allTicked);
    update.mockResolvedValueOnce({ ok: false, status: 500, message: 'No', errors: {} }).mockResolvedValueOnce(answer(finished));
    render(home(gettingStartedFixture()));

    await windowFocus();
    expect(screen.getByRole('region', { name: 'Getting started' })).toBeInTheDocument();
    await windowFocus();

    expect(theEnd()).toBeInTheDocument();
  });

  it.each(['before', 'after'])('shows the end without an error when "Hide" is refused %s the answer that stores it', async (order) => {
    const [finishing, hiding] = [later(), later()];
    get.mockResolvedValueOnce(allTicked).mockResolvedValue(answer(finished));
    update.mockImplementation((_community, state) => (state === 'done' ? finishing.promise : hiding.promise));
    render(home(gettingStartedFixture()));
    await windowFocus();
    await userEvent.click(screen.getByRole('button', { name: 'Hide' }));

    if (order === 'before') {
      await hiding.answer(refused);
      await finishing.answer(answer(finished));
    } else {
      await finishing.answer(answer(finished));
      await hiding.answer(refused);
    }

    expect(theEnd()).toBeInTheDocument();
    expect(screen.queryByRole('alert')).toBeNull();
    expect(screen.getByRole('button', { name: 'Close' })).toHaveFocus();
    expect(inertia.replaceProp).toHaveBeenCalledExactlyOnceWith('gettingStarted', finished);
  });

  it('does not bring back a card that the member closed while its end was stored', async () => {
    const finishing = later();
    get.mockResolvedValue(allTicked);
    update.mockReturnValue(finishing.promise);
    const { rerender } = render(home(gettingStartedFixture()));
    await windowFocus();
    rerender(home(finished));
    await userEvent.click(screen.getByRole('button', { name: 'Close' }));

    await finishing.answer(answer(finished));

    expect(inertia.replaceProp).toHaveBeenCalledExactlyOnceWith('gettingStarted', null);
  });

  it('shows the end of the card, not an error, when "Hide" finds it finished in another tab', async () => {
    update.mockResolvedValue(refused);
    get.mockResolvedValue(answer(finished));
    render(home(gettingStartedFixture()));

    await userEvent.click(screen.getByRole('button', { name: 'Hide' }));

    expect(theEnd()).toBeInTheDocument();
    expect(screen.queryByRole('alert')).toBeNull();
  });

  it('says why "Hide" is refused while the card is still open', async () => {
    update.mockResolvedValue(refused);
    get.mockResolvedValue(answer(gettingStartedFixture()));
    render(home(gettingStartedFixture()));

    await userEvent.click(screen.getByRole('button', { name: 'Hide' }));

    expect(await screen.findByRole('alert')).toHaveTextContent('Getting started is done');
  });

  it('keeps the error of "Hide" until the card changes', async () => {
    update.mockResolvedValue({ ok: false, status: 500, message: 'Try again.', errors: {} });
    get.mockResolvedValueOnce(answer(gettingStartedFixture())).mockResolvedValueOnce(answer(finished));
    render(home(gettingStartedFixture()));
    await userEvent.click(screen.getByRole('button', { name: 'Hide' }));

    await windowFocus();
    expect(screen.getByRole('alert')).toHaveTextContent('Try again.');
    await windowFocus();
    expect(theEnd()).toBeInTheDocument();
    expect(screen.queryByRole('alert')).toBeNull();
  });

  it('follows the steps when their number changes, and when another step is done', async () => {
    get
      .mockResolvedValueOnce(answer(gettingStartedFixture({ profile: true }, { space: null })))
      .mockResolvedValueOnce(answer(gettingStartedFixture({ first_post: true }, { space: null })));
    render(home(gettingStartedFixture({ profile: true })));

    await windowFocus();
    expect(screen.getByText('1 of 2 done')).toBeInTheDocument();
    await windowFocus();
    expect(screen.getAllByRole('listitem')[1]).toHaveTextContent('Done:');
  });

  it('leaves the focus where it is when the card finishes: outside the card, or on a step', async () => {
    get.mockResolvedValue(answer(finished));
    const first = render(home(gettingStartedFixture()));
    await windowFocus();
    expect(theEnd()).toBeInTheDocument();
    expect(document.body).toHaveFocus();
    first.unmount();

    render(home(gettingStartedFixture()));
    screen.getByRole('link', { name: 'Complete your profile' }).focus();
    await windowFocus();
    expect(theEnd()).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Complete your profile' })).toHaveFocus();
  });

  it('asks nothing without a card', async () => {
    render(home(null));

    await windowFocus();

    expect(get).not.toHaveBeenCalled();
  });
});

describe('the card on the dashboard (design 6.3)', () => {
  it('names its community, links to it, and hides the card of that community', async () => {
    update.mockResolvedValue(saved('hidden'));
    render(dashboard(gettingStartedFixture({}, { card: { community } })));

    const card = screen.getByRole('region', { name: 'Getting started in Garden Club' });
    expect(within(card).getByRole('link', { name: 'Open Garden Club' })).toHaveAttribute('href', '/communities.show/garden');
    expect(within(card).getByRole('link', { name: 'Read Welcome' })).toHaveAttribute('href', '/spaces.show/garden/welcome');
    expect(await violations()).toEqual([]);

    await userEvent.click(within(card).getByRole('button', { name: 'Hide' }));
    expect(update).toHaveBeenCalledExactlyOnceWith('c1', 'hidden');
    expect(await screen.findByRole('status')).toHaveFocus();
  });

  it('shows a finished card with the link to its community', async () => {
    render(dashboard({ ...finished, community }));

    expect(screen.getByRole('region', { name: 'You are all set' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Open Garden Club' })).toBeInTheDocument();
    expect(await violations()).toEqual([]);

    await userEvent.click(screen.getByRole('button', { name: 'Close' }));
    expect(screen.getByRole('heading', { name: 'Dashboard' })).toHaveFocus();
  });
});

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import { router } from '@inertiajs/react';
import type { Community, OwnershipOffer } from '@knowii/common';
import { AppDataProvider, DPA_URL, knowiiApiClient } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import { OwnershipOfferCard } from './OwnershipOfferCard';

const shared = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));

vi.mock('@inertiajs/react', () => ({
  router: { reload: vi.fn() },
  usePage: () => ({ props: shared.props, url: '/community/garden' }),
}));

const community = { cuid: 'c1', slug: 'garden', name: 'Atlas Garden', member_count: 12 } as Community;

const offerOf = (more: Partial<OwnershipOffer> = {}): OwnershipOffer => ({
  cuid: 'q1',
  owner: { cuid: 'o', name: 'Olivia', username: 'olivia' } as OwnershipOffer['owner'],
  member: { cuid: 'u', name: 'Ursula', username: 'ursula' } as OwnershipOffer['member'],
  accept_member_role: false,
  created_at: '2026-12-30T09:00:00.000000Z',
  ends_at: '2027-01-06T09:00:00.000000Z',
  refusal: null,
  owned_max: 10,
  ...more,
});

const view = (offer: OwnershipOffer | null, more: Partial<Community> = {}) => (
  <AppDataProvider>
    <h1>Atlas Garden</h1>
    <OwnershipOfferCard community={{ ...community, ...more }} offer={offer} />
    <Toaster />
  </AppDataProvider>
);

const TITLE = 'Olivia asks you to become the owner of Atlas Garden';
const card = () => screen.getByRole('region', { name: TITLE });
const messages = () => screen.getByRole('region', { name: 'Status messages' });
const refused = (status: number, message: string) => ({ ok: false as const, status, message, errors: {} });

// A date of another year is written with its year
beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-30T12:00:00Z') });
});
afterEach(() => {
  vi.useRealTimers();
});

describe('the question to a member who can become the owner (#1910)', () => {
  beforeEach(() => {
    shared.props = { auth: { user: null }, legalPages: [] };
    Object.defineProperty(globalThis, 'route', { value: (name: string) => `/${name}`, writable: true, configurable: true });
    vi.mocked(router.reload).mockReset();
    globalThis.location.hash = '';
  });
  afterEach(() => {
    vi.restoreAllMocks();
    globalThis.location.hash = '';
  });

  it('says before the yes what the person gets, what they are responsible for, and what the owner becomes', async () => {
    const { container } = render(view(offerOf()));

    expect(
      within(card())
        .getAllByRole('listitem')
        .map((item) => item.textContent),
    ).toEqual([
      'You run the community: you choose its spaces and who helps you, and you can change its name. You can ask another member to become the owner, or delete the community.',
      'You are responsible for the community and for the data of its 12 members.',
      'It is one of the 10 communities that you can own.',
      'Olivia becomes an admin.',
    ]);
    expect(card()).toHaveTextContent(/Nothing changes before you say yes\. You can answer until Wed 6 Jan 2027, 09:00/);
    expect(within(card()).getByRole('button', { name: 'Become the owner' })).toHaveAccessibleDescription(
      /^Nothing changes before you say yes\./,
    );
    expect(within(card()).queryByRole('link')).not.toBeInTheDocument();
    // The email leads to it
    expect(card()).toHaveAttribute('id', 'ownership');
    expect((await axe.run(container, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
  });

  it.each([
    ['no limit of the communities', offerOf({ owned_max: null }), {}, 3],
    ['one community', offerOf({ owned_max: 1 }), {}, 4],
  ])('says only what is true: %s', (_case, offer, more, lines) => {
    render(view(offer, more));
    expect(within(card()).getAllByRole('listitem')).toHaveLength(lines);
    expect(within(card()).queryByText('It is the one community that you can own.') !== null).toBe(lines === 4);
  });

  it('says that the owner can become a member, and names no number without other members', () => {
    render(view(offerOf({ accept_member_role: true }), { member_count: 1 }));
    expect(card()).toHaveTextContent('Olivia becomes an admin, or a member when the team has no free place at that moment.');
    expect(card()).toHaveTextContent('for the data of its members.');
  });

  it('leads to the data processing agreement when the instance has one: the yes accepts it', () => {
    shared.props = { auth: { user: null }, legalPages: ['dpa'] };
    render(view(offerOf()));
    expect(card()).toHaveTextContent('When you say yes, you accept the data processing agreement.');
    const link = within(card()).getByRole('link', { name: 'data processing agreement' });
    expect(link).toHaveAttribute('target', '_blank');
    expect(link).toHaveAttribute('href', `/${DPA_URL}`);
  });

  it('makes the person the owner with one press, and reads the whole page', async () => {
    const yes = vi.spyOn(knowiiApiClient.communities, 'becomeOwner').mockResolvedValue({ ok: true, message: '', data: community });
    const no = vi.spyOn(knowiiApiClient.communities, 'endOwnershipOffer');
    const screenOf = render(view(offerOf()));
    await userEvent.dblClick(within(card()).getByRole('button', { name: 'Become the owner' }));

    expect(yes).toHaveBeenCalledExactlyOnceWith('c1', 'q1');
    await waitFor(() => expect(router.reload).toHaveBeenCalledExactlyOnceWith({ onFinish: expect.any(Function) }));
    expect(messages()).toHaveTextContent('You are the owner of Atlas Garden now');

    // Until the page is read again, a press more does nothing
    const button = within(card()).getByRole('button', { name: /Become the owner$/ });
    expect(button).toHaveAttribute('aria-busy', 'true');
    await userEvent.click(within(card()).getByRole('button', { name: 'No, thank you' }));
    expect(no).not.toHaveBeenCalled();
    act(() => vi.mocked(router.reload).mock.calls[0]?.[0]?.onFinish?.({} as never));
    expect(button).not.toHaveAttribute('aria-busy', 'true');

    // The card and its button leave: the focus goes to the title of the page
    screenOf.rerender(view(null));
    expect(screen.queryByRole('region', { name: TITLE })).not.toBeInTheDocument();
    expect(screen.getByRole('heading', { level: 1 })).toHaveFocus();
  });

  it('keeps the words "You are the owner" until the person read them (#1910)', async () => {
    vi.useRealTimers();
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'], shouldAdvanceTime: true });
    vi.spyOn(knowiiApiClient.communities, 'becomeOwner').mockResolvedValue({ ok: true, message: '', data: undefined as never });
    render(view(offerOf()));
    fireEvent.click(within(card()).getByRole('button', { name: 'Become the owner' }));
    await waitFor(() => expect(messages()).toHaveTextContent('You are the owner of'));
    // The message starts its own clock after it shows
    await act(async () => new Promise((resolve) => void setImmediate(resolve)));
    act(() => vi.advanceTimersByTime(60_000));
    expect(messages()).toHaveTextContent('You are the owner of');
  });

  it('takes a no with one press, and says nothing of a question that is over after it', async () => {
    globalThis.location.hash = '#ownership';
    const no = vi.spyOn(knowiiApiClient.communities, 'endOwnershipOffer').mockResolvedValue({ ok: true, message: '', data: undefined });
    const screenOf = render(view(offerOf()));
    await userEvent.click(within(card()).getByRole('button', { name: 'No, thank you' }));

    expect(no).toHaveBeenCalledExactlyOnceWith('c1', 'q1');
    await waitFor(() =>
      expect(router.reload).toHaveBeenCalledExactlyOnceWith({ only: ['ownershipOffer'], onFinish: expect.any(Function) }),
    );
    expect(messages()).toHaveTextContent('You said no to Olivia');
    screenOf.rerender(view(null));
    expect(screen.queryByText(/This question is over/)).not.toBeInTheDocument();

    act(() => vi.mocked(router.reload).mock.calls[0]?.[0]?.onFinish?.({} as never));
    // The next question on the same page, which its owner takes back
    screenOf.rerender(view(offerOf({ cuid: 'q2' })));
    screenOf.rerender(view(null));
    expect(screen.getAllByRole('status').map((one) => one.textContent)).toContain(
      'The question of Olivia is over. You do not need to answer it.',
    );
  });

  it('shows the reason in the place of the yes, and the person can still say no', async () => {
    const { container } = render(view(offerOf({ refusal: 'You own 10 communities, the most for one account.' })));
    expect(within(card()).getByRole('status')).toHaveTextContent('You own 10 communities, the most for one account.');
    expect(within(card()).queryByRole('button', { name: 'Become the owner' })).not.toBeInTheDocument();
    expect(within(card()).getByRole('button', { name: 'No, thank you' })).toBeInTheDocument();
    expect((await axe.run(container, { rules: { 'color-contrast': { enabled: false } } })).violations).toEqual([]);
  });

  it('reads the reason again when the server says no to the yes', async () => {
    vi.spyOn(knowiiApiClient.communities, 'becomeOwner').mockResolvedValue(refused(422, 'You own 10 communities.'));
    const screenOf = render(view(offerOf()));
    await userEvent.click(within(card()).getByRole('button', { name: 'Become the owner' }));

    expect(await within(card()).findByRole('alert')).toHaveTextContent('You own 10 communities.');
    expect(router.reload).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ only: ['ownershipOffer'] }));
    // One time only, with the reason of the page
    screenOf.rerender(view(offerOf({ refusal: 'You own 10 communities.' })));
    expect(within(card()).getAllByText('You own 10 communities.')).toHaveLength(1);
    // The button that had the focus is gone
    expect(within(card()).getByRole('status')).toHaveFocus();
  });

  it('says that the question is over when the owner took it back meanwhile', async () => {
    vi.spyOn(knowiiApiClient.communities, 'becomeOwner').mockResolvedValue(refused(409, 'x'));
    render(view(offerOf()));
    await userEvent.click(within(card()).getByRole('button', { name: 'Become the owner' }));

    await waitFor(() => expect(messages()).toHaveTextContent('This question is over.'));
    expect(messages()).not.toHaveTextContent('You are the owner');
    expect(router.reload).toHaveBeenCalledOnce();
  });

  it('keeps both buttons and says why when the server did not answer well', async () => {
    const yes = vi
      .spyOn(knowiiApiClient.communities, 'becomeOwner')
      .mockResolvedValueOnce(refused(500, 'We could not make you the owner.'))
      .mockReturnValueOnce(new Promise(() => undefined));
    render(view(offerOf()));
    await userEvent.click(within(card()).getByRole('button', { name: 'Become the owner' }));

    expect(await within(card()).findByRole('alert')).toHaveTextContent('We could not make you the owner.');
    expect(within(card()).getAllByRole('button')).toHaveLength(2);
    expect(router.reload).not.toHaveBeenCalled();

    // A new try, without the words about the one before
    await userEvent.click(within(card()).getByRole('button', { name: 'Become the owner' }));
    expect(yes).toHaveBeenCalledTimes(2);
    expect(within(card()).queryByRole('alert')).not.toBeInTheDocument();
  });

  it('says that the question came and that it is over, when both happen while the page is open', () => {
    const screenOf = render(view(null));
    const status = () => within(document.body).getAllByRole('status')[0];
    expect(status()).toBeEmptyDOMElement();
    screenOf.rerender(view(offerOf()));
    expect(status()).toHaveTextContent('Olivia asks you to become the owner of Atlas Garden.');
    expect(card()).toBeInTheDocument();
    screenOf.rerender(view(null));
    expect(status()).toHaveTextContent('The question of Olivia is over. You do not need to answer it.');
    expect(status()).not.toHaveClass('sr-only');
    // And the next one
    screenOf.rerender(view(offerOf({ cuid: 'q2' })));
    expect(status()).toHaveTextContent(/^Olivia asks you/);
  });

  it('says nothing about a question that this page answers, also when the live update comes before the answer of the server', async () => {
    let done: (result: { ok: true; message: string; data: null }) => void = () => undefined;
    vi.spyOn(knowiiApiClient.communities, 'endOwnershipOffer').mockReturnValue(new Promise((resolve) => (done = resolve)) as never);
    const screenOf = render(view(offerOf()));
    await userEvent.click(within(card()).getByRole('button', { name: 'No, thank you' }));
    screenOf.rerender(view(null));
    await act(async () => done({ ok: true, message: '', data: null }));
    expect(screen.queryByText(/is over/)).not.toBeInTheDocument();
  });

  it('moves the focus only when the card had it', () => {
    // A page without a question
    const none = render(view(null));
    expect(document.body).toHaveFocus();
    none.unmount();

    const other = document.body.appendChild(document.createElement('button'));
    const screenOf = render(view(offerOf()));
    other.focus();
    screenOf.rerender(view(null));
    expect(other).toHaveFocus();
    other.remove();
  });

  it.each([
    ['the link of the email', '#ownership', true],
    ['another way', '', false],
  ])('without an open question, says that it is over only to a person who comes from %s', (_case, hash, isSaid) => {
    globalThis.location.hash = hash;
    render(view(null));
    expect(screen.queryByText('This question is over. Or it was for another account.') !== null).toBe(isSaid);
  });
});

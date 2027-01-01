import { describe, expect, it, vi } from 'vitest';
import { act, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { SpaceEvent } from '@knowii/common';
import { AppDataProvider } from '@knowii/common';
import { EVENT_END, eventFixture, replayFixture } from '@/test-utils/events';
import { EventAfter } from './EventAfter';
import { EVENT_WORDS } from './event-words';

// The player of a stored film asks who reads it
vi.mock('@knowii/common', async (original) => ({
  ...(await original<object>()),
  useTypedPage: () => ({ props: { auth: { user: { cuid: 'ada' } } } }),
}));

// An hour after the end of the event of the fixture, and an hour before its start
const AFTER = new Date('2026-11-18T18:00:00Z');
const BEFORE = new Date('2026-11-18T15:00:00Z');
const EDIT = '/community/tests/space/office-hours/event/weekly-review/edit#event-after';

// A link of one of the two video hosts of lessons, as the server sends its player (VideoEmbed::parse)
const PLAYER = {
  provider: 'youtube',
  id: 'dQw4w9WgXcQ',
  url: 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
  embed_url: 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ',
} as const;

const PUBLISHED = replayFixture({ state: 'published', source: 'link', url: PLAYER.url, video: PLAYER });
const LINK = replayFixture({ state: 'published', source: 'link', url: 'https://example.com/replay' });

const past = (changes: Record<string, unknown> = {}) => eventFixture('e1', 'Weekly review', { is_past: true, ...changes });

function renderAfter(event: SpaceEvent, { canUpdate = false, now = AFTER }: { canUpdate?: boolean; now?: Date } = {}) {
  return render(
    <AppDataProvider>
      <main>
        <EventAfter
          communityCuid="c1"
          spaceCuid="s1"
          event={event}
          canUpdate={canUpdate}
          editHref={EDIT}
          isFirst={false}
          now={now}
          onChanged={vi.fn()}
        />
      </main>
    </AppDataProvider>,
  );
}

async function expectNoViolation(container: HTMLElement) {
  const results = await axe.run(container, { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } });
  expect(results.violations).toEqual([]);
}

describe('EventAfter, the section after the event (#1516, design 2.4 and 6.2 point 2)', () => {
  it('shows nothing before the end, on a draft and on a cancelled event, also with a replay and notes', () => {
    const full = { replay: PUBLISHED, notes: 'The slides', notes_html: '<p>The slides</p>' };
    for (const [event, now] of [
      [past(full), BEFORE],
      [past({ ...full, state: 'draft' }), AFTER],
      [past({ ...full, state: 'cancelled' }), AFTER],
    ] as const) {
      const { container, unmount } = renderAfter(event, { canUpdate: true, now });
      expect(container.querySelector('section')).toBeNull();
      unmount();
    }
  });

  it('gives the people who run a cancelled event the link of its replay, and says that members do not see it', async () => {
    const team = { state: 'ready', url: 'https://example.com/replay', video: null, film: null, version: 'v1', members_told: true };
    const cancelled = past({ state: 'cancelled', replay: replayFixture({ team }), notes: 'The slides', notes_html: '<p>The slides</p>' });
    const { container, unmount } = renderAfter(cancelled, { canUpdate: true });

    const section = screen.getByRole('region', { name: 'Replay' });
    expect(within(section).getByText(EVENT_WORDS.replayOfCancelled)).toBeInTheDocument();
    expect(within(section).getByRole('link', { name: /Watch the replay/ })).toHaveAttribute('href', 'https://example.com/replay');
    expect(within(section).queryByRole('button')).toBeNull();
    expect(screen.queryByText('The slides')).toBeNull();
    await expectNoViolation(container);
    unmount();

    // Before the end, and without a link, there is nothing to say
    for (const [event, now] of [
      [cancelled, BEFORE],
      [past({ state: 'cancelled', replay: replayFixture({ team: { ...team, state: 'none', url: null } }) }), AFTER],
    ] as const) {
      const { container: empty, unmount: away } = renderAfter(event, { canUpdate: true, now });
      expect(empty.querySelector('section')).toBeNull();
      away();
    }
  });

  it.each([
    ['cancelled', { state: 'cancelled' }, AFTER, [EVENT_WORDS.replayCancelled]],
    ['a draft again', { state: 'draft' }, AFTER, [EVENT_WORDS.replayPublishNever]],
    ['moved to a later day', {}, BEFORE, ['You can publish it when the event is over']],
  ])('the people who run an event that is %s still find who did not agree, and answer them', async (_case, changes, now, words) => {
    const request = { cuid: 'r1', name: 'Kim', username: 'kim', is_changed: false, asked_before: true, at_ms: null, sentence: null };
    const team = {
      state: 'ready',
      source: 'link',
      url: 'https://example.com/replay',
      video: null,
      film: null,
      version: 'v1',
      members_told: true,
      requests: [{ ...request, sent_at: new Date('2126-11-19T10:00:00Z'), due_at: new Date('2126-11-26T10:00:00Z') }],
    };
    renderAfter(past({ ...changes, replay: replayFixture({ team } as never) }), { canUpdate: true, now });
    const section = screen.getByRole('region', { name: EVENT_WORDS.replayBeforeEnd });
    for (const said of words) {
      expect(section).toHaveTextContent(said);
    }
    expect(section).not.toHaveTextContent(/as it was/);
    expect(within(section).getByRole('button', { name: 'Remove' })).toBeInTheDocument();
    // The server takes no other link now
    expect(within(section).queryByRole('button', { name: EVENT_WORDS.replayChangeLink })).toBeNull();
    await userEvent.click(within(section).getByRole('button', { name: 'Answer: Kim' }));
    expect(await screen.findByRole('dialog')).toHaveTextContent(EVENT_WORDS.replayRequests.changeLinkLater);
  });

  it('shows the player of a lesson that loads nothing before Play, then the notes, then the link of the host', async () => {
    const { container } = renderAfter(
      past({ replay: PUBLISHED, notes: 'The **slides**', notes_html: '<p>The <strong>slides</strong></p>' }),
      { canUpdate: true },
    );

    const section = screen.getByRole('region', { name: EVENT_WORDS.afterEvent });
    expect(within(section).getByRole('heading', { level: 2, name: EVENT_WORDS.afterEvent })).toBeInTheDocument();
    // Nothing from the video host before Play: no frame
    expect(container.querySelector('iframe')).toBeNull();
    const play = within(section).getByRole('button', { name: /Play the video/ });
    const notes = within(section).getByRole('heading', { level: 3, name: EVENT_WORDS.notes });
    const edit = within(section).getByRole('link', { name: EVENT_WORDS.editNotes });
    expect(play.compareDocumentPosition(notes) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(notes.compareDocumentPosition(edit) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(within(section).getByText('slides').tagName).toBe('STRONG');
    expect(edit).toHaveAttribute('href', EDIT);
    await expectNoViolation(container);

    await userEvent.click(play);
    expect(container.querySelector('iframe')).toHaveAttribute('src', `${PLAYER.embed_url}?autoplay=1`);
    expect(container.querySelector('iframe')).toHaveAttribute('title', 'Video: Weekly review');
  });

  it('shows another address as a plain link that opens in a new tab', async () => {
    const { container } = renderAfter(past({ replay: LINK }));

    const link = screen.getByRole('link', { name: `${EVENT_WORDS.watchReplay} (${EVENT_WORDS.opensInNewTab})` });
    expect(link).toHaveAttribute('href', 'https://example.com/replay');
    expect(link).toHaveAttribute('target', '_blank');
    expect(link).toHaveAttribute('rel', 'noopener noreferrer');
    expect(container.querySelector('iframe, button')).toBeNull();
    await expectNoViolation(container);
  });

  it('makes no link of an address that is not an absolute http or https one', () => {
    const { container } = renderAfter(past({ replay: replayFixture({ state: 'published', url: ['java', 'script:alert(1)'].join('') }) }));

    expect(container.querySelector('a')).toBeNull();
  });

  it('tells a member that the host plans a replay, without a link yet', async () => {
    const { container } = renderAfter(past({ replay: replayFixture({ state: 'planned' }) }));

    expect(screen.getByText(EVENT_WORDS.replayPlanned)).toBeInTheDocument();
    await expectNoViolation(container);
  });

  it('says nothing about a replay after a session that was not recorded, and the team reads how to add one (#1939)', () => {
    const { unmount } = renderAfter(past({ replay: replayFixture({ state: 'absent' }) }));
    expect(screen.queryByRole('heading')).toBeNull();
    expect(screen.queryByText(/replay/i)).toBeNull();
    unmount();

    const team = { state: null, url: null, video: null, film: null, version: 'v1', members_told: false, reason: 'not_recorded' as const };
    renderAfter(past({ replay: replayFixture({ state: 'absent', team }) }), { canUpdate: true });
    expect(screen.getByText(/^This session was not recorded/)).toHaveTextContent(EVENT_WORDS.replayMembersReadNothing);
    expect(screen.getByRole('textbox', { name: EVENT_WORDS.fieldReplayUrl })).toBeVisible();
    // There is no plan to take back
    expect(screen.queryByRole('button', { name: EVENT_WORDS.replayNever })).toBeNull();
  });

  it('tells a member that the replay is made again, and not why (#1941)', async () => {
    const { container } = renderAfter(past({ replay: replayFixture({ state: 'again' }) }));

    expect(screen.getByText('We are making this replay again. You can watch it here when it is published.')).toBeInTheDocument();
    await expectNoViolation(container);
  });

  it('tells a member that the replay is not available, with the words of the design (#1936)', async () => {
    const { container } = renderAfter(past({ replay: replayFixture({ state: 'unavailable' }) }));

    expect(screen.getByText('The replay is not available for this session.')).toBeInTheDocument();
    expect(screen.queryByText(EVENT_WORDS.replayPlanned)).toBeNull();
    await expectNoViolation(container);
  });

  it('shows the block of the team when the server sends it, and never without it (#1936)', () => {
    const team = { state: 'ready', url: 'https://example.com/replay', video: null, film: null, version: 'v1', members_told: true };
    const { unmount } = renderAfter(past({ replay: replayFixture({ state: 'planned', team }) }), { canUpdate: true });
    expect(screen.getByRole('heading', { level: 3, name: 'Replay: Not published' })).toBeInTheDocument();
    unmount();

    renderAfter(past({ replay: replayFixture({ state: 'planned' }) }));
    expect(screen.queryByRole('heading', { level: 3 })).toBeNull();
    expect(screen.queryByRole('button')).toBeNull();
  });

  describe('the film of a recording comes when it comes (#1940)', () => {
    const filmOf = (state: string, changes: Record<string, unknown> = {}) =>
      replayFixture({
        state: 'planned',
        team: { state, source: 'recording', url: null, video: null, film: null, version: 'v1', members_told: false, ...changes },
      });
    const file = { url: '/film?film=f1', download_url: '/film?film=f1&download=1', duration_ms: 3_720_000, size_bytes: 432_013_312 };

    it('the people who run the event read about it before the planned end, without the rest of the section', async () => {
      const notes = { notes: 'The slides', notes_html: '<p>The slides</p>' };
      const { container } = renderAfter(past({ ...notes, replay: filmOf('making', { progress: 40 }) }), { canUpdate: true, now: BEFORE });

      const section = screen.getByRole('region', { name: 'The replay of this event' });
      expect(within(section).getByRole('heading', { level: 3, name: 'Replay: Being made' })).toBeInTheDocument();
      expect(within(section).getByRole('button', { name: 'Remove' })).toBeInTheDocument();
      expect(screen.queryByText('The slides')).toBeNull();
      expect(screen.queryByRole('link', { name: EVENT_WORDS.editNotes })).toBeNull();
      await expectNoViolation(container);
    });

    it.each([
      ['published', BEFORE, /You can publish it when the event is over: Wed 18 Nov, \d\d:\d\d\./],
      ['draft', AFTER, /You can publish it when the event is published and over\./],
    ])('a film that is there and cannot be published yet says so: %s', (state, now, words) => {
      renderAfter(past({ state, replay: filmOf('ready', { film: file, missing_ms: 0 }) }), { canUpdate: true, now });

      expect(screen.getByText(words)).toBeInTheDocument();
      expect(screen.queryByRole('button', { name: 'Publish the replay' })).toBeNull();
      expect(screen.getByRole('button', { name: 'Delete the replay' })).toBeInTheDocument();
    });

    // Only after the end has the page of a member a section about the replay. Before it, the plan stands under their answer
    it.each([
      [
        'before the end',
        'published',
        BEFORE,
        `${EVENT_WORDS.replayMembersReadBefore} From 25 November on, they read that it is not available.`,
      ],
      ['before the end, without a plan', 'published', BEFORE, EVENT_WORDS.replayMembersReadNothing],
      ['a draft', 'draft', AFTER, EVENT_WORDS.replayMembersReadNothing],
      ['a cancelled event', 'cancelled', AFTER, EVENT_WORDS.replayMembersReadNothing],
      ['after the end', 'published', AFTER, EVENT_WORDS.replayMembersRead(EVENT_WORDS.replayPlanned)],
    ])('the host reads what the members really read at that moment: %s', (name, state, now, words) => {
      const isPlanned = name !== 'before the end, without a plan';
      const replay = {
        ...filmOf('making', { progress: 40 }),
        ...(isPlanned ? { state: 'planned' as const, planned_until: new Date('2026-11-25T17:00:00Z') } : { state: 'absent' as const }),
      };
      renderAfter(past({ state, replay }), { canUpdate: true, now });
      const says = screen.getByText(/Members read/);
      expect(says).toHaveTextContent(words);
      expect(says.textContent?.match(/Members read/g)).toHaveLength(1);
      expect(says.textContent?.includes('From 25 November on')).toBe(isPlanned && state === 'published');
    });

    it('before the end, a member reads nothing of a recording that became no replay, and the host reads that', () => {
      const replay = { ...filmOf('failed', { reason: 'broken', can_try_again: true }), state: 'unavailable' as const };
      renderAfter(past({ replay }), { canUpdate: true, now: BEFORE });

      expect(screen.getByText(/Members read/)).toHaveTextContent(EVENT_WORDS.replayMembersReadNothing);
    });

    it('a session that was recorded and then cancelled keeps what the host can do', () => {
      const { unmount } = renderAfter(past({ state: 'cancelled', replay: filmOf('failed', { reason: 'broken', can_try_again: true }) }), {
        now: BEFORE,
      });
      expect(screen.getByRole('button', { name: 'Try again' })).toBeInTheDocument();
      unmount();

      // The film too, before the end and after it: it shows people, so the host can delete it
      for (const now of [BEFORE, AFTER]) {
        const { unmount: leave } = renderAfter(past({ state: 'cancelled', replay: filmOf('ready', { film: file, missing_ms: 0 }) }), {
          now,
        });
        expect(screen.getByText(/The event is cancelled, so members do not see it\./)).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Delete the replay' })).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Download the film' })).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Publish the replay' })).toBeNull();
        leave();
      }
    });

    it('the block goes away with its recording before the end, and the title of the page takes the focus that was in it', () => {
      Element.prototype.scrollIntoView = vi.fn();
      const page = (replay: ReturnType<typeof filmOf>) => (
        <AppDataProvider>
          <h1 id="event-title" tabIndex={-1}>
            Weekly review
          </h1>
          <EventAfter
            communityCuid="c1"
            spaceCuid="s1"
            event={past({ replay })}
            canUpdate
            editHref={EDIT}
            isFirst={false}
            now={BEFORE}
            onChanged={vi.fn()}
          />
        </AppDataProvider>
      );
      const nothing = replayFixture({ team: { state: null, url: null, video: null, film: null, version: 'v0' } });
      const { rerender } = render(page(filmOf('waiting')));
      rerender(page(nothing));
      // Nobody was in it: the page stays where it is
      expect(document.body).toHaveFocus();

      rerender(page(filmOf('waiting')));
      act(() => screen.getByRole('button', { name: 'Remove' }).focus());
      rerender(page(nothing));
      expect(screen.getByRole('heading', { level: 1 })).toHaveFocus();
    });

    it('a link or nothing shows only after the end, as before', () => {
      const link = replayFixture({
        team: {
          state: 'ready',
          source: 'link',
          is_recorded: true,
          url: 'https://example.com/replay',
          video: null,
          film: null,
          version: 'v1',
        },
      });
      const nothing = replayFixture({ team: { state: null, url: null, video: null, film: null, version: 'v0' } });
      for (const replay of [link, nothing]) {
        const { container, unmount } = renderAfter(past({ replay }), { canUpdate: true, now: BEFORE });
        expect(container.querySelector('section')).toBeNull();
        unmount();
      }
    });

    it('a member reads nothing about it, before the end and after it', () => {
      const { container, unmount } = renderAfter(past({ replay: replayFixture({ state: 'planned' }) }), { now: BEFORE });
      expect(container.querySelector('section')).toBeNull();
      unmount();

      renderAfter(past({ replay: replayFixture({ state: 'planned' }) }));
      expect(screen.getByText(EVENT_WORDS.replayPlanned)).toBeInTheDocument();
      expect(screen.queryByRole('heading', { level: 3 })).toBeNull();
    });
  });

  it('gives a visitor the notes and nothing about the replay', async () => {
    const visitor = { replay: null, replay_expected: true };
    const { container, unmount } = renderAfter(past({ ...visitor, notes: 'The slides', notes_html: '<p>The slides</p>' }));

    expect(screen.getByRole('heading', { level: 3, name: EVENT_WORDS.notes })).toBeInTheDocument();
    expect(screen.queryByText(EVENT_WORDS.replayPlanned)).toBeNull();
    expect(screen.queryByText(/replay/i)).toBeNull();
    expect(container.querySelector('iframe, button')).toBeNull();
    await expectNoViolation(container);
    unmount();

    // Without notes, a visitor gets no section at all
    const { container: empty } = renderAfter(past(visitor));
    expect(empty.querySelector('section')).toBeNull();
  });

  it('gives the people who change the event "Add notes" when there are none', async () => {
    const { container } = renderAfter(past(), { canUpdate: true });

    const section = screen.getByRole('region', { name: EVENT_WORDS.afterEvent });
    expect(within(section).getByRole('link', { name: EVENT_WORDS.addNotes })).toHaveAttribute('href', EDIT);
    expect(within(section).queryByRole('heading', { level: 3 })).toBeNull();
    await expectNoViolation(container);
  });

  it('shows no section to a member when there is nothing in it', () => {
    const { container } = renderAfter(past());

    expect(container.querySelector('section')).toBeNull();
  });

  it('counts an event that ends now as over', () => {
    renderAfter(past({ notes: 'The slides', notes_html: '<p>The slides</p>' }), { now: new Date(EVENT_END) });

    expect(screen.getByRole('region', { name: EVENT_WORDS.afterEvent })).toBeInTheDocument();
  });
});

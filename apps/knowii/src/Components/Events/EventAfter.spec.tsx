import { describe, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { SpaceEvent } from '@knowii/common';
import { AppDataProvider } from '@knowii/common';
import { EVENT_END, eventFixture, replayFixture } from '@/test-utils/events';
import { EventAfter } from './EventAfter';
import { EVENT_WORDS } from './event-words';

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

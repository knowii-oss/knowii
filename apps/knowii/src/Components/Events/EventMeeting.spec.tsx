import { describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import { EVENT_END, EVENT_TEST_NOW, eventFixture } from '@/test-utils/events';
import { EventMeeting } from './EventMeeting';

vi.mock('@inertiajs/react', () => ({ usePage: () => ({ props: { auth: { user: { cuid: 'me' } } } }) }));

const HERE = 'This event is here, in a live room.';

describe('the meeting of an event in a live room (#1933)', () => {
  it('says that the event is in a live room, with its place, and never that an address comes', () => {
    render(
      <EventMeeting
        event={eventFixture('e1', 'Review', { has_room: true, meeting_url: null, place: 'Library' })}
        isMember
        now={EVENT_TEST_NOW}
      />,
    );
    expect(screen.getByText(HERE)).toBeVisible();
    expect(screen.getByText('Library')).toBeVisible();
    expect(screen.queryByText('Meeting address to come')).toBeNull();
  });

  it.each([
    ['is over', { is_past: true }, new Date(new Date(EVENT_END).getTime() + 60_000)],
    ['is cancelled', { state: 'cancelled' as const }, EVENT_TEST_NOW],
  ])('says it no more when the event %s: the place is left, and without a place the block goes', (_name, changes, now) => {
    const room = { has_room: true, meeting_url: null, ...changes };
    const { container, rerender } = render(
      <EventMeeting event={eventFixture('e1', 'Review', { ...room, place: null })} isMember now={now} />,
    );
    expect(container).toBeEmptyDOMElement();

    rerender(<EventMeeting event={eventFixture('e1', 'Review', { ...room, place: 'Library' })} isMember now={now} />);
    expect(screen.getByText('Library')).toBeVisible();
    expect(screen.queryByText(HERE)).toBeNull();
  });

  it.each([
    [true, true, 'The room is for the members who answer Yes.'],
    [true, false, 'The room is for the members who answered Yes.'],
    [false, true, 'The meeting address is for the members who answer Yes.'],
  ])('tells a member without a Yes who it is for (room: %s, takes answers: %s)', (has_room, can_answer, words) => {
    const event = eventFixture('e1', 'Review', { has_room, can_answer, can_view_location: false, meeting_url: null, place: null });
    render(<EventMeeting event={event} isMember now={EVENT_TEST_NOW} />);
    expect(screen.getByText(words)).toBeVisible();
    expect(screen.queryByText(HERE)).toBeNull();
  });

  it('says that an address comes for an event without a room', () => {
    render(<EventMeeting event={eventFixture('e1', 'Review', { meeting_url: null, place: null })} isMember now={EVENT_TEST_NOW} />);
    expect(screen.getByText('Meeting address to come')).toBeVisible();
    expect(screen.queryByText(HERE)).toBeNull();
  });
});

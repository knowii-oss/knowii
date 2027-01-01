import type { Community, EventReplay, Pagination, Space, SpaceEvent, UserRecording } from '@knowii/common';

/**
 * Data of the specs of the screens of events (#1514). The instant of the journeys of the design: 18 November 2026,
 * 16:00 UTC, which is 17:00 in Brussels, 11:00 in New York and Thursday 00:00 in Singapore.
 */
export const EVENT_START = '2026-11-18T16:00:00.000000Z';
export const EVENT_END = '2026-11-18T17:00:00.000000Z';
// A week before the event
export const EVENT_TEST_NOW = new Date('2026-11-11T09:00:00Z');

export const eventsCommunity = {
  cuid: 'c1',
  name: 'Tests',
  slug: 'tests',
  description: '',
  visibility: 'private',
  join_policy: 'invitation',
  is_member: true,
} as Community;

export const eventsSpace = {
  cuid: 's1',
  name: 'Office hours',
  slug: 'office-hours',
  type: 'events',
  visibility: 'members',
  posting_policy: 'moderators',
  emoji: '',
} as Space;

/**
 * What the people who run the event read about a replay that is no film of a recording (#1940)
 */
const NO_FILM = {
  source: null,
  progress: null,
  reason: null,
  is_recorded: false,
  can_try_again: false,
  recording_until: null,
  missing_ms: null,
  people: null,
  is_made_again: false,
  made_again_at: null,
  has_unwatched_session: false,
  is_full: false,
  can_be_made_again: null,
  taken_out_at: null,
  goes_at: null,
  requests: null,
  next: null,
};

/**
 * An event whose recording the reader is in, and nobody took them out (#1941)
 */
export function ownRecordingFixture(changes: Partial<Record<keyof UserRecording, unknown>> = {}): UserRecording {
  return {
    event: 'e1',
    title: 'Weekly review',
    starts_at: EVENT_START,
    community: { cuid: 'c1', name: 'Atlas Garden' },
    agreed_at: EVENT_START,
    taken_out_at: null,
    taken_out_by_team: false,
    replay: 'published',
    in_the_replay: true,
    in_a_newer_replay: false,
    stays_in_it: false,
    left_out: false,
    can_be_made_again: true,
    is_alone: false,
    kept_by_team: false,
    can_manage_replay: false,
    goes_at: null,
    files_deleted: false,
    can_ask: false,
    request: null,
    ...changes,
  } as UserRecording;
}

/**
 * The replay of an event, as a member reads it. By default nobody spoke of one (#1936)
 */
export function replayFixture(changes: Partial<Record<keyof EventReplay, unknown>> = {}): EventReplay {
  const team = changes.team == null ? null : { ...NO_FILM, ...changes.team };
  return {
    state: 'absent',
    source: null,
    url: null,
    video: null,
    film: null,
    published_at: null,
    planned_until: null,
    mine: null,
    ...changes,
    team,
  } as EventReplay;
}

/**
 * An event as the page gets it from the server: the dates of an Inertia prop are texts (rules.md, Front-end 6)
 */
export function eventFixture(cuid: string, title: string, changes: Partial<Record<keyof SpaceEvent, unknown>> = {}): SpaceEvent {
  return {
    cuid,
    title,
    slug: title.toLowerCase().replaceAll(' ', '-'),
    state: 'published',
    starts_at: EVENT_START,
    ends_at: EVENT_END,
    time_zone: 'Europe/Brussels',
    is_past: false,
    location_visibility: 'members',
    can_view_location: true,
    meeting_url: 'https://meet.example.com/abc',
    place: null,
    has_room: false,
    // The answers (#1515): a member who did not answer an event without a limit and without a replay
    my_answer: null,
    can_answer: true,
    replay_expected: false,
    places_left: null,
    capacity: null,
    cover: null,
    cover_alt: null,
    host: { cuid: 'u1', name: 'Ada Lovelace', username: 'ada', avatar_url: null, can_open: true },
    space: { cuid: 's1', slug: 'office-hours', name: 'Office hours' },
    // The community of the event, as "Your events" gets it (#1515)
    community: { cuid: 'c1', slug: 'tests', name: 'Tests' },
    body: null,
    body_html: null,
    // After the event (#1516): no replay and no notes
    replay: replayFixture(),
    notes: null,
    notes_html: null,
    created_at: '2026-11-10T10:00:00.000000Z',
    updated_at: '2026-11-10T10:00:00.000000Z',
    ...changes,
  } as unknown as SpaceEvent;
}

export function eventsPagination(nextOffset: number | null, totalCount: number): Pagination {
  return { limit: 20, offset: 0, previousOffset: null, nextOffset, currentPage: 1, pageCount: nextOffset === null ? 1 : 2, totalCount };
}

/**
 * The address of a page of events, as the route helper of the application builds it
 */
export function eventsRoute(name: string, params: Record<string, string> = {}): string {
  const space = `/community/${params['communitySlug']}/space/${params['spaceSlug']}`;
  switch (name) {
    case 'events.show':
      return `${space}/event/${params['eventSlug']}`;
    case 'events.edit':
      return `${space}/event/${params['eventSlug']}/edit`;
    case 'events.create':
      return `${space}/events/new`;
    case 'spaces.show':
      return space;
    case 'communities.show':
      return `/community/${params['communitySlug']}`;
    case 'events.index':
      return '/events';
    case 'members.show':
      return `/community/${params['communitySlug']}/member/${params['username']}`;
    default:
      return `/${name}`;
  }
}

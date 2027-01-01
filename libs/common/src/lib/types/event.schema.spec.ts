import { describe, expect, it } from 'vitest';
import { eventLocationVisibilitySchema, eventReplaySchema, eventSchema, eventStateSchema } from './event.schema';

// The shape that EventResource.php sends, for a member who may read the meeting address
const fromServer = {
  cuid: 'e1',
  title: 'Weekly review office hour',
  slug: 'weekly-review-office-hour',
  state: 'published',
  starts_at: '2026-11-18T16:00:00.000000Z',
  ends_at: '2026-11-18T17:00:00.000000Z',
  time_zone: 'Europe/Brussels',
  is_past: false,
  location_visibility: 'members',
  can_view_location: true,
  meeting_url: 'https://meet.example.com/abc',
  has_room: false,
  place: null,
  my_answer: 'yes',
  can_answer: true,
  replay_expected: true,
  places_left: 28,
  capacity: null,
  cover: null,
  cover_alt: null,
  host: { cuid: 'u1', name: 'Ada', username: 'ada', avatar_url: null },
  space: { cuid: 's1', slug: 'office-hours', name: 'Office hours' },
  body: null,
  body_html: null,
  replay: {
    state: 'absent',
    source: null,
    url: null,
    video: null,
    film: null,
    published_at: null,
    planned_until: null,
    mine: null,
    team: null,
  },
  notes: null,
  notes_html: null,
  created_at: '2026-11-10T10:00:00.000000Z',
  updated_at: '2026-11-10T10:00:00.000000Z',
};

describe('eventSchema (#1513)', () => {
  it('reads an event of the server, with the start and the end as instants', () => {
    const event = eventSchema.parse(fromServer);

    expect(event.starts_at.toISOString()).toBe('2026-11-18T16:00:00.000Z');
    expect(event.ends_at.toISOString()).toBe('2026-11-18T17:00:00.000Z');
    expect(event.time_zone).toBe('Europe/Brussels');
    expect(event.host?.name).toBe('Ada');
  });

  it('reads the cut of a visitor: no address, no place, a deleted host, no space', () => {
    const { space: _space, ...withoutSpace } = fromServer;
    const event = eventSchema.parse({
      ...withoutSpace,
      can_view_location: false,
      meeting_url: null,
      has_room: null,
      host: null,
      my_answer: null,
      can_answer: false,
      places_left: null,
      capacity: null,
    });

    // The answers (#1515): null, false, the boolean, null, null
    expect(event.my_answer).toBeNull();
    expect(event.can_answer).toBe(false);
    expect(event.replay_expected).toBe(true);
    expect(event.places_left).toBeNull();
    expect(event.capacity).toBeNull();
    expect(event.can_view_location).toBe(false);
    expect(event.meeting_url).toBeNull();
    // Nothing about a live room either (#1931)
    expect(event.has_room).toBeNull();
    expect(event.host).toBeNull();
    expect(event.space).toBeUndefined();
  });

  it('reads the five fields of the answers: the answer of the reader, the places that are left, and the limit for the host', () => {
    const member = eventSchema.parse(fromServer);
    expect(member.my_answer).toBe('yes');
    expect(member.can_answer).toBe(true);
    expect(member.replay_expected).toBe(true);
    expect(member.places_left).toBe(28);
    expect(member.capacity).toBeNull();

    const host = eventSchema.parse({ ...fromServer, my_answer: null, places_left: 0, capacity: 40 });
    expect(host.my_answer).toBeNull();
    expect(host.places_left).toBe(0);
    expect(host.capacity).toBe(40);
  });

  it('refuses an answer that does not exist, a negative number of places and an event without the five fields', () => {
    expect(eventSchema.safeParse({ ...fromServer, my_answer: 'maybe' }).success).toBe(false);
    expect(eventSchema.safeParse({ ...fromServer, places_left: -1 }).success).toBe(false);
    expect(eventSchema.safeParse({ ...fromServer, capacity: 0 }).success).toBe(false);
    for (const field of ['my_answer', 'can_answer', 'replay_expected', 'places_left', 'capacity'] as const) {
      const { [field]: _dropped, ...without } = fromServer;
      expect(eventSchema.safeParse(without).success, field).toBe(false);
    }
  });

  it('knows the three states and the two visibilities of the address, and nothing else', () => {
    expect(eventStateSchema.options).toEqual(['draft', 'published', 'cancelled']);
    expect(eventLocationVisibilitySchema.options).toEqual(['members', 'going']);
    expect(eventSchema.safeParse({ ...fromServer, state: 'past' }).success).toBe(false);
    expect(eventSchema.safeParse({ ...fromServer, location_visibility: 'everyone' }).success).toBe(false);
  });

  it('reads the community of an event when the read gives it, and an event without it (#1515)', () => {
    const community = { cuid: 'c1', slug: 'example-community', name: 'Example community' };

    expect(eventSchema.parse({ ...fromServer, community }).community).toEqual(community);
    expect(eventSchema.parse(fromServer).community).toBeUndefined();
    expect(eventSchema.safeParse({ ...fromServer, community: { cuid: 'c1' } }).success).toBe(false);
  });

  it('reads the replay and the notes after the event, and the cut of a visitor (#1516)', () => {
    const player = {
      provider: 'youtube',
      id: 'dQw4w9WgXcQ',
      url: 'https://youtu.be/dQw4w9WgXcQ',
      embed_url: 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ',
    };
    const member = eventSchema.parse({
      ...fromServer,
      is_past: true,
      replay: {
        state: 'published',
        source: 'link',
        url: player.url,
        video: player,
        film: null,
        published_at: '2026-11-19T09:00:00.000000Z',
        planned_until: null,
        mine: {
          event: 'e1',
          title: 'Weekly review',
          starts_at: '2026-11-18T16:00:00.000000Z',
          community: { cuid: 'c1', name: 'Atlas Garden' },
          agreed_at: '2026-11-18T16:01:00.000Z',
          taken_out_at: '2026-11-20T09:00:00.000Z',
          taken_out_by_team: false,
          replay: 'not_published',
          in_the_replay: false,
          in_a_newer_replay: false,
          stays_in_it: false,
          left_out: false,
          can_be_made_again: null,
          is_alone: false,
          kept_by_team: true,
          can_manage_replay: false,
          goes_at: '2026-11-27T09:00:00.000Z',
          files_deleted: true,
          can_ask: false,
          request: null,
        },
        team: {
          state: 'ready',
          source: 'link',
          progress: null,
          reason: null,
          is_recorded: false,
          can_try_again: false,
          recording_until: null,
          missing_ms: null,
          people: [
            { cuid: 'ada', name: 'Ada', username: 'ada', is_out: true },
            { cuid: null, name: null, username: null, is_out: false },
          ],
          is_made_again: false,
          has_unwatched_session: false,
          is_full: false,
          made_again_at: null,
          can_be_made_again: false,
          taken_out_at: '2026-11-20T09:00:00.000000Z',
          goes_at: '2026-11-27T09:00:00.000000Z',
          url: player.url,
          video: player,
          film: null,
          requests: null,
          next: {
            ...{ state: null, progress: null, reason: null, recording_until: null, missing_ms: null, can_be_made_again: null },
            ...{ people: null, film: null },
            parts: [{ started_at: '2026-11-21T09:00:00.000000Z', from_ms: null, is_new: true }],
            ...{ can_be_made: true, left_out: ['2026-11-18T09:00:00.000000Z'], deleted_people: 0, version: '5b2c9a0b7d52e846' },
          },
          version: '3f1c9a0b7d52e846',
          members_told: true,
        },
      },
      notes: 'The **slides**',
      notes_html: '<p>The <strong>slides</strong></p>',
    });
    expect(member.replay?.video?.provider).toBe('youtube');
    expect(member.replay?.published_at).toEqual(new Date('2026-11-19T09:00:00Z'));
    expect(member.replay?.team?.members_told).toBe(true);
    const next = member.replay?.team?.next;
    expect([next?.parts[0]?.started_at, next?.left_out[0]]).toEqual([new Date('2026-11-21T09:00:00Z'), new Date('2026-11-18T09:00:00Z')]);
    expect(member.replay?.team?.taken_out_at).toEqual(new Date('2026-11-20T09:00:00Z'));
    expect(member.replay?.mine?.taken_out_at).toEqual(new Date('2026-11-20T09:00:00Z'));
    expect([member.replay?.team?.goes_at, member.replay?.mine?.goes_at]).toEqual(Array(2).fill(new Date('2026-11-27T09:00:00Z')));
    expect(member.notes_html).toContain('<strong>slides</strong>');

    const visitor = eventSchema.parse({ ...fromServer, replay: null, notes: 'The slides' });
    expect(visitor.replay).toBeNull();
    expect(visitor.notes).toBe('The slides');
  });

  it('refuses an event without the replay or the notes, an unknown state and a player of another host (#1516, #1936)', () => {
    for (const field of ['replay', 'notes', 'notes_html'] as const) {
      const { [field]: _dropped, ...without } = fromServer;
      expect(eventSchema.safeParse(without).success, field).toBe(false);
    }
    const player = { provider: 'other', id: 'x', url: 'https://example.com', embed_url: 'https://example.com' };
    expect(eventReplaySchema.safeParse(fromServer.replay).success).toBe(true);
    expect(eventReplaySchema.safeParse({ ...fromServer.replay, video: player }).success).toBe(false);
    // A film is an address of this server and a length that can be unknown (#1937)
    expect(eventReplaySchema.safeParse({ ...fromServer.replay, film: { url: '/api/v1/film?film=a', duration_ms: null } }).success).toBe(
      true,
    );
    expect(eventReplaySchema.safeParse({ ...fromServer.replay, film: { url: null, duration_ms: 1000 } }).success).toBe(false);
    expect(eventReplaySchema.safeParse({ ...fromServer.replay, state: 'ready' }).success).toBe(false);
  });
});

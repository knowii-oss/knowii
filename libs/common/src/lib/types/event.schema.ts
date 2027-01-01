import { z } from 'zod';
import { eventAnswerValueSchema } from './event-answer.schema';
import { pageVideoSchema } from './page.schema';
import { authorSchema } from './post.schema';
import { uploadSchema } from './upload.schema';
import { userRecordingSchema } from './user-recording.schema';

/**
 * The state of an event (#1513, ADR 0053). "Past" is not a state: `is_past` says it, from the end.
 * WARNING: aligned with KnowiiEventState.php
 */
export const EVENT_STATES = ['draft', 'published', 'cancelled'] as const;
export const eventStateSchema = z.enum(EVENT_STATES);
export type EventState = z.infer<typeof eventStateSchema>;

/**
 * Who gets the meeting address and the place. WARNING: aligned with KnowiiEventLocationVisibility.php
 */
export const EVENT_LOCATION_VISIBILITIES = ['members', 'going'] as const;
export const eventLocationVisibilitySchema = z.enum(EVENT_LOCATION_VISIBILITIES);
export type EventLocationVisibility = z.infer<typeof eventLocationVisibilitySchema>;

/**
 * What the members read about the replay of an event (#1936, ADR 0096). `again`: it is made again without a person who took themselves
 * out, and they have it when it is published (#1941). WARNING: aligned with KnowiiEventReplayState.php
 */
export const eventReplayStateSchema = z.enum(['published', 'again', 'planned', 'unavailable', 'absent']);
export type EventReplayState = z.infer<typeof eventReplayStateSchema>;

// The film of a recording for the team, the one of now and a newer one. WARNING: aligned with KnowiiFilmProblem.php and EventReplayResource.php
const filmReasonSchema = z.enum(['incomplete', 'no_space', 'no_answer', 'no_place', 'broken', 'empty', 'expired', 'taken_out']).nullable();
const filmPeopleSchema = z
  .array(z.object({ cuid: z.string().nullable(), name: z.string().nullable(), username: z.string().nullable(), is_out: z.boolean() }))
  .nullable();
const teamFilmSchema = z.object({ url: z.string(), download_url: z.string(), duration_ms: z.number().nullable(), size_bytes: z.number() });

/**
 * The replay of an event (#1936, ADR 0096), for the members who can see the event. Every field but `team` and `mine` is what they read, the
 * same for every reader: a replay that is not published is not in them, and a cancelled event gives none. `team` is for the people who run the event, else null.
 * `mine` is about the reader alone (#1941): null when they are not in the replay, and in a list.
 */
export const eventReplaySchema = z.object({
  state: eventReplayStateSchema,
  // WARNING: aligned with KnowiiReplaySource.php
  source: z.enum(['recording', 'file', 'link']).nullable(),
  url: z.string().nullable(),
  // The click-to-load player of a lesson, for a link of one of its two video hosts
  video: pageVideoSchema.nullable(),
  // A film of this server (#1937): the browser asks for it part by part. Its length can be unknown until the browser reads it
  film: z.object({ url: z.string(), duration_ms: z.number().nullable() }).nullable(),
  published_at: z.coerce.date().nullable(),
  // From this moment on, a planned replay is not available
  planned_until: z.coerce.date().nullable(),
  mine: userRecordingSchema.nullable(),
  team: z
    .object({
      // Null: nothing yet. `none`: the team said that there is no replay. A film can be anything but `none`, a link is `ready`.
      // WARNING: aligned with KnowiiReplayState.php
      state: z.enum(['uploading', 'waiting', 'making', 'ready', 'failed', 'none']).nullable(),
      source: z.enum(['recording', 'file', 'link']).nullable(),
      // The film of a recording (#1940): how much of it is made (100: not stored yet), why it waits or why there is none, whether the
      // team can ask for it again, when its recording is deleted (null in a list), and the time in which something is missing in it
      progress: z.number().nullable(),
      // `empty` is also there without a replay (`state` null), when nobody said yes to the recording
      reason: z.enum([...filmReasonSchema.unwrap().options, 'not_recorded']).nullable(),
      can_try_again: z.boolean(),
      // A session was recorded, and its replay comes within minutes if something is in it, or once the link is removed. Only in the read of one event
      is_recorded: z.boolean(),
      recording_until: z.coerce.date().nullable(),
      missing_ms: z.number().nullable(),
      // Who says that they are in it and did not agree (#1941), without an answer yet, the first day first. After it, nobody publishes the
      // replay before the answer. Null as `people`
      requests: z
        .array(
          z.object({
            cuid: z.string(),
            name: z.string(),
            username: z.string(),
            // Another film or link is there since then
            is_changed: z.boolean(),
            // They asked about this event before, and had an answer
            asked_before: z.boolean(),
            at_ms: z.number().nullable(),
            sentence: z.string().nullable(),
            sent_at: z.coerce.date(),
            due_at: z.coerce.date(),
          }),
        )
        .nullable(),
      // Who is in the film (#1941), once it is ready: all three are null for an account that was deleted. Null in a list, and for a token that
      // cannot read events. `is_out`: they were taken out, and this film still shows them
      people: filmPeopleSchema,
      // It is made again without somebody who was taken out, or that failed; and when the film of now was stored after it
      is_made_again: z.boolean(),
      made_again_at: z.coerce.date().nullable(),
      // A session of it could not be read, so nobody has watched it: when it is made again with that session, a person publishes it. Only in
      // the read of one event
      has_unwatched_session: z.boolean(),
      // What happens when somebody is taken out of it: it is made again without them, or it stays offline. Null as `people`
      can_be_made_again: z.boolean().nullable(),
      // Somebody took themselves out, and this film cannot be made again without them: since then only the team sees it, for good (#1941)
      taken_out_at: z.coerce.date().nullable(),
      // That film is deleted then, by itself. A link takes its place before
      goes_at: z.coerce.date().nullable(),
      url: z.string().nullable(),
      video: pageVideoSchema.nullable(),
      // Only a film that can be watched, published or not
      film: teamFilmSchema.nullable(),
      // Another session was recorded, and it cannot get in: this replay has as many parts as a replay can have. Only in the read of one event
      is_full: z.boolean(),
      // A newer replay (#1941), once a session was recorded that this one does not have: its `state` is null until the team asks for it. Null:
      // none, and in a list. `version` is about both replays
      next: z
        .object({
          state: z.enum(['waiting', 'making', 'ready', 'failed']).nullable(),
          can_be_made: z.boolean(),
          progress: z.number().nullable(),
          reason: filmReasonSchema,
          recording_until: z.coerce.date().nullable(),
          missing_ms: z.number().nullable(),
          can_be_made_again: z.boolean().nullable(),
          people: filmPeopleSchema,
          film: teamFilmSchema.nullable(),
          // Each recording that it has or would have, and where it begins in the film (null: no film yet, or nothing of it could be read)
          parts: z.array(z.object({ started_at: z.coerce.date(), from_ms: z.number().nullable(), is_new: z.boolean() })),
          // What only the replay of now has: parts whose recording is gone or goes within a day, and people who deleted their account
          left_out: z.array(z.coerce.date()),
          deleted_people: z.number(),
          version: z.string(),
        })
        .nullable(),
      // What the replay is now: a change names it (`expected_version`), and another one is refused (409)
      version: z.string(),
      // The members who answered were told, which happens once
      members_told: z.boolean(),
    })
    .nullable(),
});
export type EventReplay = z.infer<typeof eventReplaySchema>;

/**
 * An event of an events space (#1513, ADR 0053). The start and the end are UTC instants; `time_zone` is the zone in which
 * the host entered them. The server cuts the meeting address and the place for the readers who may not see them: they are
 * null and `can_view_location` is false. Lists carry no description: get one event for its Markdown and its HTML.
 *
 * The answers (#1515): `my_answer` is the answer of the reader and of nobody else, and `places_left` is the number of
 * places that are left when the event has a limit. `capacity`, the limit itself, is only for the people who read the
 * answers (the host, the owner and the admins). A visitor and a person who is not a member get null, false, null and null.
 *
 * After the event (#1516, #1936): `replay` is for the members who can see the event. A visitor and a person who is not a
 * member get null, and nothing that says whether a replay exists. `notes` (Markdown) and `notes_html` are for every reader
 * of the event, with the description: lists carry none.
 * WARNING: aligned with EventResource.php
 */
export const eventSchema = z.object({
  cuid: z.string(),
  title: z.string(),
  slug: z.string(),
  state: eventStateSchema,
  starts_at: z.coerce.date(),
  ends_at: z.coerce.date(),
  time_zone: z.string(),
  is_past: z.boolean(),
  location_visibility: eventLocationVisibilitySchema,
  can_view_location: z.boolean(),
  meeting_url: z.string().nullable(),
  place: z.string().nullable(),
  // The event takes place in a live room of the platform (#1931), in place of a meeting address. Null for a visitor and a person who
  // is not a member
  has_room: z.boolean().nullable(),
  // What its live room says about "Happening now" (#1935). True: it is open, for a person who may know it. False: a session ended after the
  // start. Null: the planned time says it
  is_happening: z.boolean().nullish(),
  // The answer of the reader. Null: no answer, a visitor, a person who is not a member
  my_answer: eventAnswerValueSchema.nullable(),
  // A member who can see the event, while it is published and not over
  can_answer: z.boolean(),
  // The host says that a replay will exist: "Replay only" is an answer
  replay_expected: z.boolean(),
  // From 0, for a member who can see an event with a limit. Null: no limit, or not a member
  places_left: z.number().int().nonnegative().nullable(),
  // The limit of places, for the host, the owner and the admins. Null for the others, and when there is no limit
  capacity: z.number().int().positive().nullable(),
  cover: uploadSchema.nullable(),
  // Empty: a decorative image
  cover_alt: z.string().nullable(),
  // Null when the account of the host was deleted ("Deleted member")
  host: authorSchema.nullable(),
  // Who created the event (ADR 0053 point 5): for the owner and the admins, on a read of one event, when it is not the
  // host. Null for the other readers, in a list, and when the account was deleted
  created_by: authorSchema.nullish(),
  space: z.object({ cuid: z.string(), slug: z.string(), name: z.string() }).optional(),
  // How many messages of its live sessions the reader reads (#1935), in a read of one event. Null for a reader who gets no chat
  chat_count: z.number().int().nullish(),
  // The community of the event, when the read gives it (#1515): "Your events" names it on its rows
  community: z.object({ cuid: z.string(), slug: z.string(), name: z.string() }).optional(),
  body: z.string().nullable(),
  body_html: z.string().nullable(),
  // After the event (#1516): the server cuts the replay for a visitor and a person who is not a member
  // Null for them
  replay: eventReplaySchema.nullable(),
  // With the description only. Empty: no notes
  notes: z.string().nullable(),
  notes_html: z.string().nullable(),
  created_at: z.coerce.date(),
  updated_at: z.coerce.date(),
});
// Not `Event`: the name of the DOM events
export type SpaceEvent = z.infer<typeof eventSchema>;

/**
 * What the reader may do on the page of an event (#1514). All false for a visitor and for a person who is not a member.
 * WARNING: aligned with EventController::show
 */
export interface EventPermissions {
  // Edit, publish, publish again, back to draft: the owner, the admins and the host
  canUpdate: boolean;
  // Those people, and the moderators of the space
  canCancel: boolean;
  canDelete: boolean;
  // The right to change this event, and the right to create one in the space
  canDuplicate: boolean;
  // Read who answered Yes and Replay only (#1515): the owner, the admins and the host, never for a draft, never a moderator
  canViewAnswers: boolean;
  // Comment the event (#1516): a member who can see it, never on a draft
  canComment: boolean;
  // Delete the comments of others and their replies: the people who moderate the space
  canModerate: boolean;
  // A delete would be refused (#1516): it names no rule (an own event, or an event without a host), and the event is
  // published, not over, and members answered Yes or Replay only. "Delete" offers to cancel it first
  mustCancelBeforeDelete: boolean;
}

/**
 * The live rooms, for the form of an event (#1933). Null: the community may not use them. WARNING: aligned with EventController::form
 */
export interface EventFormRooms {
  // How many people one room holds, the host with them
  max_people: number;
  // How long an event in a room lasts at most
  longest_minutes: number;
  // How many people the room of this event holds, when it has a size of its own: it is for the members who said Yes. Null: `max_people`
  own_people: number | null;
}

/**
 * What the reader may do in the form of an event (#1514). WARNING: aligned with EventController::form
 */
export interface EventFormPermissions {
  // "Publish now": tells the members without the 5 minutes of waiting
  canNotifyNow: boolean;
  // The owner and the admins see and change the events of every host
  canManageAllEvents: boolean;
  // The field "Host" (ADR 0053 point 5): the owner and the admins; for an event that exists, its host among them or a
  // person who ranks above its host
  canChooseHost: boolean;
}

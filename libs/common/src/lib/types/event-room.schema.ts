import { z } from 'zod';
import { planNoticeSchema } from './plan-refusal.schema';
import { authorSchema } from './post.schema';

/**
 * A person who is in the live room of an event now, and what they send
 */
export const roomPersonSchema = z.object({
  author: authorSchema,
  // The host, the owner or an admin: they can run the room
  runs_room: z.boolean(),
  microphone: z.boolean(),
  camera: z.boolean(),
  screen: z.boolean(),
  // Since when their hand is up (#1935): the earliest one asked first, and two are never alike
  hand_raised_at: z.coerce.date().nullable(),
  // Whether the reader can remove this person from the session. Only for a reader who can moderate
  can_remove: z.boolean().optional(),
  // Only while small groups are open (#2048): this person is in another room than the reader, and nothing is said of what they send
  in_other_room: z.boolean().optional(),
});
export type RoomPerson = z.infer<typeof roomPersonSchema>;

/**
 * What a person reads before they say yes to a recording. A yes counts for this version only
 */
export const recordingNoticeSchema = z.object({
  version: z.string(),
  title: z.string(),
  what: z.string(),
  texts: z.array(z.string()),
  // What a no means
  no: z.string(),
});
export type RecordingNotice = z.infer<typeof recordingNoticeSchema>;

/**
 * The recording of the open room (#1939, ADR 0095 and 0101), and what the reader said about it. Nobody reads the answer of another person
 */
export const roomRecordingSchema = z.object({
  id: z.string().nullable(),
  // `stopping`: the recorder has not said yet that it stopped. Null: nothing is recorded
  state: z.enum(['starting', 'running', 'stopping']).nullable(),
  started_by: z.string().nullable(),
  // The event says that there will be a replay
  is_planned: z.boolean(),
  // The team said "Not this time" about the open session
  is_skipped: z.boolean(),
  // A recording of the open session began to store. It can be over
  began: z.boolean(),
  // An earlier session of the event has a recording, and its files are there: the replay is of both
  began_before: z.boolean(),
  // False: nobody can record now. The people who run the room read why (`cannot_start`)
  can_start: z.boolean(),
  notice: recordingNoticeSchema,
  // For the place that the reader has now. Null: they did not answer, or the notice changed since
  your_answer: z.boolean().nullable(),
  // The people who run the event took the reader out (#1941). Until they answer again
  taken_out_by_team: z.boolean(),
  // For the people who run the room: why they cannot record, whether nobody said yes, whether the recorder is silent, and why it ended
  cannot_start: planNoticeSchema.nullable().optional(),
  is_empty: z.boolean().optional(),
  has_no_answer: z.boolean().optional(),
  last_ended_because: z
    .enum(['asked', 'session', 'no_host', 'disk', 'too_long', 'connection', 'recorder', 'not_started', 'answer', 'off', 'groups'])
    .nullable()
    .optional(),
});
export type RoomRecording = z.infer<typeof roomRecordingSchema>;

/**
 * A small group of the open round (#2048, ADR 0106): the people who belong to it, and whether each of them is in its room now
 */
export const roomGroupSchema = z.object({
  id: z.string(),
  number: z.number().int().positive(),
  people: z.array(z.object({ author: authorSchema, is_there: z.boolean() })),
});
export type RoomGroup = z.infer<typeof roomGroupSchema>;

/**
 * The open round of small groups. The page counts from `now`, the clock of our server
 */
export const roomGroupsSchema = z.object({
  id: z.string(),
  opened_at: z.coerce.date(),
  closes_at: z.coerce.date(),
  now: z.coerce.date(),
  // The group of the reader. Null: they have none
  yours: roomGroupSchema.nullable(),
  // Each group, only for a reader who can moderate
  all: z.array(roomGroupSchema).optional(),
});
export type RoomGroups = z.infer<typeof roomGroupsSchema>;

/**
 * The live room of an event (#1931, ADR 0092), for the members who can join it and the people who run it. Everybody else, and
 * a person who was removed from the open session, gets the answer of an event that does not exist (404). For the removed person it
 * says why. WARNING: aligned with EventRoomResource.php
 */
export const eventRoomSchema = z.object({
  open: z.boolean(),
  // The open session: the live channel of its chat has its name (useSocket, #1935)
  session: z.string().nullable(),
  opened_at: z.coerce.date().nullable(),
  // From this moment on, the people who run the room can open it
  opens_at: z.coerce.date(),
  // The room closes by itself then. Null until some minutes before, and again when the reason is gone
  closes_at: z.coerce.date().nullable(),
  // The rooms are booked for another event, the session lasted as long as it can, or nobody who is there can run the room
  closes_because: z.enum(['booked', 'too_long', 'no_host']).nullable(),
  // When and why the last session ended: it can be long before `opens_at`. Null while the room is open, and when it never was
  ended_at: z.coerce.date().nullable(),
  ended_because: z.enum(['host', 'team', 'no_host', 'empty', 'too_long', 'booked', 'event', 'off']).nullable(),
  max_people: z.number().int().positive(),
  // About the reader
  can_join: z.boolean(),
  can_run: z.boolean(),
  can_moderate: z.boolean(),
  // What the team turned off for the reader in the last minute: a page that comes back after a lost connection leaves it off, unless
  // the reader turned it on again after the page read this moment
  turned_off: z.array(z.object({ what: z.enum(['microphone', 'screen']), at: z.coerce.date() })),
  // When the reader cannot read the space any more. Null while one of their ways to it has no end
  access_ends_at: z.coerce.date().nullable(),
  // Null: the rooms do not answer at the moment
  people: z.array(roomPersonSchema).nullable(),
  // Only when the plan of the community has no live rooms (#1910): why the room cannot open, in the words for the reader
  cannot_open: planNoticeSchema.optional(),
  // Only on an instance with a recorder
  recording: roomRecordingSchema.optional(),
  // Only while small groups are open, and only for a person who is in the session. The list of the people has no order then
  groups: roomGroupsSchema.optional(),
});
export type EventRoom = z.infer<typeof eventRoomSchema>;

/**
 * A place in the room, for the person who asked for it: the address of the media server, and a token that opens the room until
 * `expires_at`. Never store it or write it to a log. WARNING: aligned with RoomPlaceResource.php
 */
export const roomPlaceSchema = z.object({
  url: z.string(),
  token: z.string(),
  expires_at: z.coerce.date(),
  // Only on an instance with a recorder: the name of the place, for an answer about the recording
  id: z.string().optional(),
  // The small group whose room this place opens (#2048). Null or absent: the session
  group: roomGroupSchema.pick({ id: true, number: true }).nullable().optional(),
});
export type RoomPlace = z.infer<typeof roomPlaceSchema>;

/**
 * The answer to PUT /room/answer. Null: nothing is recorded now
 */
export const roomAnswerSchema = z.object({ in_recording: z.boolean().nullable() });

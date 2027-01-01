import { z } from 'zod';

/**
 * How a request of a person who did not agree to be in a replay ended (#1941). WARNING: aligned with KnowiiReplayAnswer.php
 */
const endOfRequest = z.enum(['taken_out', 'not_in_it', 'gone']);

/**
 * What the reader reads about themselves in the replay of an event (#1941, ADR 0104): their yes with "Take me out", and "I did not agree".
 * WARNING: aligned with UserRecordingResource.php
 */
export const userRecordingSchema = z.object({
  // The cuid of the event: the address of "Take me out"
  event: z.string(),
  title: z.string(),
  starts_at: z.coerce.date(),
  community: z.object({ cuid: z.string(), name: z.string() }),
  agreed_at: z.coerce.date().nullable(),
  // Null: their yes counts, or they said none (`agreed_at`)
  taken_out_at: z.coerce.date().nullable(),
  taken_out_by_team: z.boolean(),
  // What the members have. `other`: a link or a film that the people who run the event added, and nobody knows who is in it.
  // `not_published`: also a replay that is made again, or that failed. `deleted`: there was one
  replay: z.enum(['published', 'other', 'not_published', 'deleted', 'none']),
  in_the_replay: z.boolean(),
  // Only a newer replay shows them, and no member can watch it
  in_a_newer_replay: z.boolean(),
  // The replay is made again without somebody else, and they are in the new one too
  stays_in_it: z.boolean(),
  // They were there as far as our server knows, and nothing that they sent is in the replay
  left_out: z.boolean(),
  // Whether the replay, or else the newer one, can be made again without them. Null: they are in none
  can_be_made_again: z.boolean().nullable(),
  // Nobody else is in the replay: after them, there is none
  is_alone: z.boolean(),
  // They went out, and the people who run the event still have the film that shows them
  kept_by_team: z.boolean(),
  // They run the event themselves, so they can take its replay back and delete it
  can_manage_replay: z.boolean(),
  // That film is deleted then, at the latest
  goes_at: z.coerce.date().nullable(),
  // Nothing of them is in the raw files of the recordings
  files_deleted: z.boolean(),
  // They can say that they are in this replay and did not agree
  can_ask: z.boolean(),
  // The last time that they said it. Without an answer the replay goes offline at `due_at`. The reason is of "not in it"
  request: z
    .object({ sent_at: z.coerce.date(), due_at: z.coerce.date(), answer: endOfRequest.nullable(), reason: z.string().nullable() })
    .nullable(),
});
export type UserRecording = z.infer<typeof userRecordingSchema>;

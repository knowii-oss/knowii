import { z } from 'zod';

/**
 * An event where the reader said yes to a recording (#1941, ADR 0104), with what "Take me out" does. Nobody else reads it.
 * WARNING: aligned with UserRecordingResource.php
 */
export const userRecordingSchema = z.object({
  // The cuid of the event: the address of "Take me out"
  event: z.string(),
  title: z.string(),
  starts_at: z.coerce.date(),
  community: z.object({ cuid: z.string(), name: z.string() }),
  agreed_at: z.coerce.date().nullable(),
  // Null: their yes counts
  taken_out_at: z.coerce.date().nullable(),
  taken_out_by_team: z.boolean(),
  // What the members have. `other`: a link or a film that the people who run the event added, and nobody knows who is in it.
  // `not_published`: also a replay that is made again, or that failed
  replay: z.enum(['published', 'other', 'not_published', 'none']),
  in_the_replay: z.boolean(),
  // Whether the replay can be made again without them. Null: they are in none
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
});
export type UserRecording = z.infer<typeof userRecordingSchema>;

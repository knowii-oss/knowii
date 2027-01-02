import { z } from 'zod';
import { NOTIFICATION_EMAIL_PAUSES, NOTIFICATION_EMAIL_RHYTHMS } from '../constants';

export const notificationEmailRhythmSchema = z.enum(NOTIFICATION_EMAIL_RHYTHMS);
export type NotificationEmailRhythm = z.infer<typeof notificationEmailRhythmSchema>;

export const notificationEmailPauseSchema = z.enum(NOTIFICATION_EMAIL_PAUSES);
export type NotificationEmailPause = z.infer<typeof notificationEmailPauseSchema>;

/**
 * The settings of the notification email of the current member (#1393, ADR 0084), for every community. The quiet hours are
 * wall times ("22:00") in the time zone of the account: the same value twice means no quiet hours. A group is true when
 * the member did not turn it off, also with the rhythm `never`. `paused_until` is null without a pause.
 * `member_places` is there only for the owner and the admins of a community, on an instance with plans (#1910).
 * `cohorts` is there only for a person who is in a cohort or has a kept place (#2064).
 * `stopped_communities`: the communities of the member whose email they stopped. `time_zone`: the zone of the times, the one
 * of the account, or of the instance when the account has none.
 * WARNING: aligned with App\Http\Resources\NotificationEmailSettingsResource
 */
export const notificationEmailSettingsSchema = z.object({
  rhythm: notificationEmailRhythmSchema,
  quiet_hours: z.object({ from: z.string(), until: z.string() }),
  groups: z.object({
    replies_and_mentions: z.boolean(),
    direct_messages: z.boolean(),
    member_places: z.boolean().optional(),
    cohorts: z.boolean().optional(),
  }),
  paused_until: z.string().nullable(),
  stopped_communities: z.array(z.object({ cuid: z.string(), name: z.string(), slug: z.string() })),
  time_zone: z.string(),
});
export type NotificationEmailSettings = z.infer<typeof notificationEmailSettingsSchema>;

/**
 * A change of the settings: what is not given does not change, also one of the two times of the quiet hours
 */
export type NotificationEmailSettingsChange = {
  rhythm?: NotificationEmailRhythm;
  quiet_hours?: Partial<NotificationEmailSettings['quiet_hours']>;
  groups?: Partial<NotificationEmailSettings['groups']>;
};

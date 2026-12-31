import { z } from 'zod';
import { MAX_LENGTH_CHAT_MESSAGE } from '../constants';
import { followReasonSchema, followStateSchema } from './notification-follow.schema';
import { authorSchema } from './post.schema';
import { reactionSummarySchema } from './reaction.schema';

/**
 * A message of a chat space (#1185). A deleted message is a marker: no text, no author.
 * WARNING: aligned with ChatMessageResource.php
 */
export const chatMessageSchema = z.object({
  cuid: z.string(),
  body: z.string().nullable(),
  body_html: z.string().nullable(),
  author: authorSchema.nullable(),
  // `left`: a line of a conversation that says that its author left the group (ADR 0028), without a text. Null: a message
  notice: z.literal('left').nullish(),
  parent_cuid: z.string().nullable(),
  reply_count: z.number().int(),
  last_reply_at: z.coerce.date().nullable(),
  edited_at: z.coerce.date().nullable(),
  deleted_at: z.coerce.date().nullable(),
  reactions: reactionSummarySchema.optional(),
  created_at: z.coerce.date(),
  // What the current member chose for the thread of a first-level message (#1497): following, muted, stopped, or null
  follow_state: followStateSchema.nullable().optional(),
  // Why (#1584): they wrote it, they replied, or they chose it. Null when there is no choice
  follow_reason: followReasonSchema.nullable().optional(),
  // Whether the reader may delete it: their own, or one of a person below their rank in a space that they moderate (#1394)
  can_delete: z.boolean().optional(),
  // The live session of a message of an event (#1935)
  session: z.object({ cuid: z.string(), opened_at: z.coerce.date() }).nullish(),
});

export type ChatMessage = z.infer<typeof chatMessageSchema>;

// WARNING: aligned with CreateChatMessage::rules()
export const chatMessageFormSchema = z.object({
  body: z
    .string()
    .trim()
    .min(1, { error: 'Write something' })
    .max(MAX_LENGTH_CHAT_MESSAGE, { error: `The message is too long (maximum ${MAX_LENGTH_CHAT_MESSAGE} characters)` }),
});

export type ChatMessageForm = z.infer<typeof chatMessageFormSchema>;

/**
 * A thread: its first message and the replies, oldest first
 */
export const chatThreadSchema = z.object({
  message: chatMessageSchema,
  replies: z.array(chatMessageSchema),
});

export type ChatThread = z.infer<typeof chatThreadSchema>;

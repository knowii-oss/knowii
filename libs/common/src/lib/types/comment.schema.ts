import { z } from 'zod';
import { baseEntitySchema } from './base-entity.schema';
import type { Paginated } from './post.schema';
import { authorSchema } from './post.schema';
import { MAX_LENGTH_COMMENT_BODY } from '../constants';

/**
 * WARNING: aligned with CommentResource.php
 */
const commentBaseSchema = baseEntitySchema.extend({
  // The Markdown source, for the editor of the author: null for a reader who may not get it (ADR 0044). Every reader gets
  // the HTML
  body: z.string().nullable(),
  body_html: z.string(),
  edited_at: z.coerce.date().nullable(),
  // Set for the marker of a deleted comment (#1344): no text, no author
  deleted_at: z.coerce.date().nullable(),
  // Only for the author of a comment that a decision of the team removed (#1394): the cuid of the decision
  removal_case_cuid: z.string().optional(),
  // Whether the reader may delete it: their own, or one of a person below their rank in a space that they moderate (#1394).
  // False for a marker, which goes only with its replies
  can_delete: z.boolean().optional(),
  author: authorSchema.nullable(),
  // null for a top-level comment
  parent_cuid: z.string().nullable(),
  reactions: z.array(z.object({ emoji: z.string(), count: z.number().int(), reacted: z.boolean() })).optional(),
});

export type Comment = z.infer<typeof commentBaseSchema> & { replies?: Comment[] | undefined };

export const commentSchema: z.ZodType<Comment> = commentBaseSchema.extend({
  replies: z.lazy(() => z.array(commentSchema)).optional(),
});

/**
 * A line of the notifications that the page shows and that the member did not see yet, in the state that the page knows
 * (#1393, #1853). WARNING: aligned with App\Support\UnseenOnPage (back-end)
 */
export const unseenLineSchema = z.object({ cuid: z.string(), updated_at: z.string() });
export type UnseenLine = z.infer<typeof unseenLineSchema>;

/**
 * One page of comments (ADR 0073), with the lines whose last comment is on this page (#1853)
 */
export type CommentPage = Paginated<Comment> & { unseenNotifications: UnseenLine[] };

/**
 * WARNING: aligned with CreateComment.php
 */
export const commentFormSchema = z.object({
  body: z
    .string()
    .trim()
    .min(1, { error: 'Write something' })
    .max(MAX_LENGTH_COMMENT_BODY, { error: `The comment is too long (maximum ${MAX_LENGTH_COMMENT_BODY} characters)` }),
});
export type CommentForm = z.infer<typeof commentFormSchema>;

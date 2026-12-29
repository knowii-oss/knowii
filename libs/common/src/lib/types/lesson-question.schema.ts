import { z } from 'zod';
import { commentSchema } from './comment.schema';

/**
 * The two lists of the lesson comments: the threads that wait for an answer, or every one. WARNING: aligned with
 * LessonQuestions.php
 */
export type LessonQuestionsView = 'waiting' | 'all';

/**
 * A thread of the list of the lesson comments, for the people who manage the pages of its space (#1440, ADR 0097).
 * WARNING: aligned with LessonQuestionResource.php
 */
export const lessonQuestionSchema = z.object({
  // The first comment of the thread
  comment: commentSchema,
  page: z.object({ cuid: z.string(), slug: z.string(), title: z.string() }),
  space: z.object({ cuid: z.string(), slug: z.string(), name: z.string(), emoji: z.string() }),
  replies_count: z.number().int(),
  // The last comment of the thread, when the person who started it wrote it: they wrote again
  last_words: commentSchema.nullable(),
  // Somebody of the team (the owner, an admin or a moderator) answered once
  answered_by_team: z.boolean(),
  // Somebody of the team said "No answer needed" after the last comment
  settled: z.boolean(),
  waiting: z.boolean(),
  // The comments of the page are on
  can_reply: z.boolean(),
});
export type LessonQuestion = z.infer<typeof lessonQuestionSchema>;

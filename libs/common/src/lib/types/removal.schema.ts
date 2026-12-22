import { z } from 'zod';
import { MODERATION_NOTE_MAX_LENGTH } from '../constants';
import { moderationGroundNeedsNote, moderationGroundSchema } from './report.schema';

const noteSchema = z
  .string()
  .max(MODERATION_NOTE_MAX_LENGTH, { error: `The note is too long (maximum ${MODERATION_NOTE_MAX_LENGTH} characters)` })
  .nullable()
  .optional();

/**
 * Why a person of the team deletes the content of another person (#1394): the rule, and a note that the author reads. The
 * note is required with "Illegal content" and "A rule of this community".
 * WARNING: aligned with RemovalReason::forContent()
 */
export const contentRemovalInputSchema = z
  .object({ ground: moderationGroundSchema.nullable(), note: noteSchema })
  .superRefine((input, context) => {
    if (input.ground === null) {
      context.addIssue({ code: 'custom', path: ['ground'], message: 'Choose the rule that it breaks.' });
    } else if (moderationGroundNeedsNote(input.ground) && !input.note?.trim()) {
      context.addIssue({ code: 'custom', path: ['note'], message: 'Name the law or the rule, and say why.' });
    }
  });
export type ContentRemovalInput = z.infer<typeof contentRemovalInputSchema>;

/**
 * Why a manager removes a member because of what they wrote or of their profile (#1394): the rule and the note, both
 * required. The removal names no item, so the note tells the member what it is about.
 * WARNING: aligned with RemovalReason::forMember()
 */
export const memberRemovalInputSchema = z
  .object({ ground: moderationGroundSchema.nullable(), note: noteSchema })
  .superRefine((input, context) => {
    if (input.ground === null) {
      context.addIssue({ code: 'custom', path: ['ground'], message: 'Choose the rule that they broke.' });
    }
    if (!input.note?.trim()) {
      context.addIssue({ code: 'custom', path: ['note'], message: 'Say what they wrote, or what in their profile breaks the rule.' });
    }
  });
export type MemberRemovalInput = z.infer<typeof memberRemovalInputSchema>;

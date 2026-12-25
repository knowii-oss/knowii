import { z } from 'zod';
import { MODERATION_NOTE_MAX_LENGTH, REPORT_TEXT_MAX_LENGTH } from '../constants';
import { authorSchema } from './post.schema';

/**
 * The kinds of items that a member reports (#1394, ADR 0081). A comment of a post, of a resource and of an event is one
 * kind. The author of an event is its host.
 * WARNING: aligned with KnowiiReportItemKind.php
 */
export const REPORT_ITEM_KINDS = ['post', 'comment', 'chat_message', 'direct_message', 'resource', 'event', 'profile'] as const;
export const reportItemKindSchema = z.enum(REPORT_ITEM_KINDS);
export type ReportItemKind = z.infer<typeof reportItemKindSchema>;

/**
 * The word of each kind in a sentence: "Report this post"
 */
export const REPORT_ITEM_KIND_LABELS: Record<ReportItemKind, string> = {
  post: 'post',
  comment: 'comment',
  chat_message: 'chat message',
  direct_message: 'direct message',
  resource: 'resource',
  event: 'event',
  profile: 'profile',
};

/**
 * Why a member reports an item. "Against the law" needs a text and the statement of good faith; "Something else" needs a
 * text. WARNING: aligned with KnowiiReportReason.php
 */
export const REPORT_REASONS = ['spam', 'harassment', 'rules', 'illegal', 'other'] as const;
export const reportReasonSchema = z.enum(REPORT_REASONS);
export type ReportReason = z.infer<typeof reportReasonSchema>;

export const REPORT_REASON_LABELS: Record<ReportReason, string> = {
  spam: 'Spam',
  harassment: 'Harassment or hate',
  rules: 'Against the rules of this community',
  illegal: 'Against the law',
  other: 'Something else',
};

/**
 * What the reporter reads about the item of their report: never the rule, the note or who decided.
 * WARNING: aligned with KnowiiReportResult.php
 */
export const REPORT_RESULTS = [
  'open',
  'removed',
  'kept',
  'gone',
  'not_decided',
  'removed_from_community',
  'kept_member_removed',
  'withdrawn',
] as const;
export const reportResultSchema = z.enum(REPORT_RESULTS);
export type ReportResult = z.infer<typeof reportResultSchema>;

/**
 * The state of a moderation case. WARNING: aligned with KnowiiModerationCaseStatus.php
 */
export const MODERATION_CASE_STATUSES = ['open', 'decided', 'gone', 'not_decided'] as const;
export const moderationCaseStatusSchema = z.enum(MODERATION_CASE_STATUSES);
export type ModerationCaseStatus = z.infer<typeof moderationCaseStatusSchema>;

/**
 * What the team did with the content of a decided case. WARNING: aligned with KnowiiModerationContentAction.php
 */
export const MODERATION_CONTENT_ACTIONS = ['kept', 'removed', 'removed_with_replies'] as const;
export const moderationContentActionSchema = z.enum(MODERATION_CONTENT_ACTIONS);
export type ModerationContentAction = z.infer<typeof moderationContentActionSchema>;

/**
 * The rule that a removal applies: a rule of section 2 of the content policy, or a rule of the community.
 * WARNING: aligned with KnowiiModerationGround.php
 */
export const MODERATION_GROUNDS = [
  'policy_illegal',
  'policy_harassment',
  'policy_minors',
  'policy_personal_data',
  'policy_impersonation',
  'policy_spam',
  'policy_malware',
  'policy_rights',
  'community_rules',
] as const;
export const moderationGroundSchema = z.enum(MODERATION_GROUNDS);
export type ModerationGround = z.infer<typeof moderationGroundSchema>;

export const MODERATION_GROUND_LABELS: Record<ModerationGround, string> = {
  policy_illegal: 'Illegal content',
  policy_harassment: 'Harassment and hate',
  policy_minors: 'Sexual content involving minors',
  policy_personal_data: 'Personal data of others',
  policy_impersonation: 'Impersonation',
  policy_spam: 'Spam',
  policy_malware: 'Malware and phishing',
  policy_rights: 'Content without the right to share it',
  community_rules: 'A rule of this community',
};

/**
 * What started a moderation case: a report of a member, or the team itself. WARNING: aligned with KnowiiModerationSource.php
 */
export const MODERATION_SOURCES = ['report', 'team'] as const;
export const moderationSourceSchema = z.enum(MODERATION_SOURCES);
export type ModerationSource = z.infer<typeof moderationSourceSchema>;

/**
 * A report, for the person who sent it only: the item, the reason, their own text and the result for the item. It never
 * holds another reporter, the rule, the note or who decided.
 * WARNING: aligned with ReportResource.php
 */
export const reportSchema = z.object({
  cuid: z.string(),
  community: z.object({
    cuid: z.string(),
    slug: z.string(),
    name: z.string(),
  }),
  item_kind: reportItemKindSchema,
  item_cuid: z.string(),
  reason: reportReasonSchema,
  text: z.string().nullable(),
  good_faith: z.boolean(),
  result: reportResultSchema,
  // The words of the result, from the server: shown as they come
  result_label: z.string(),
  // Who decided, or why nobody did, and how to contest, from the server (#1480); null while the report is open
  result_text: z.string().nullable(),
  // The address of the item while the reporter can read it, else null
  item_url: z.string().nullable(),
  created_at: z.coerce.date(),
});
export type Report = z.infer<typeof reportSchema>;

/**
 * The reasons that need a text: the team must know what is wrong. WARNING: aligned with ReportContent.php
 */
export const REPORT_REASONS_WITH_TEXT: readonly ReportReason[] = ['illegal', 'other'];

/**
 * The fields of the report dialog: a reason, a text (required with "Against the law" and "Something else") and the
 * statement of good faith (required with "Against the law"). WARNING: aligned with ReportContent.php
 */
export const reportFormSchema = z
  .object({
    reason: reportReasonSchema.nullable(),
    text: z.string().max(REPORT_TEXT_MAX_LENGTH, { error: `The text is too long (maximum ${REPORT_TEXT_MAX_LENGTH} characters)` }),
    good_faith: z.boolean(),
  })
  .superRefine((values, context) => {
    if (values.reason === null) {
      context.addIssue({ code: 'custom', path: ['reason'], message: 'Choose a reason.' });
      return;
    }
    if (REPORT_REASONS_WITH_TEXT.includes(values.reason) && values.text.trim() === '') {
      context.addIssue({ code: 'custom', path: ['text'], message: 'Say what is wrong.' });
    }
    if (values.reason === 'illegal' && !values.good_faith) {
      context.addIssue({ code: 'custom', path: ['good_faith'], message: 'Confirm that your report is correct and complete.' });
    }
  });
export type ReportForm = z.infer<typeof reportFormSchema>;

/**
 * The body of a report. WARNING: aligned with ReportApiController::store
 */
export interface ReportInput {
  item_kind: ReportItemKind;
  item_cuid: string;
  reason: ReportReason;
  text?: string;
  good_faith?: boolean;
}

/**
 * A report as the people who may decide on its case read it: who reported (null for a deleted account), the reason and
 * the text. `is_mine` is the report of the reader ("You reported this").
 * WARNING: aligned with ModerationCaseReportResource.php
 */
export const moderationCaseReportSchema = z.object({
  cuid: z.string(),
  reporter: authorSchema.nullable(),
  reason: reportReasonSchema,
  text: z.string().nullable(),
  good_faith: z.boolean(),
  created_at: z.coerce.date(),
  is_mine: z.boolean(),
});
export type ModerationCaseReport = z.infer<typeof moderationCaseReportSchema>;

/**
 * An earlier decision of the team on the same item
 */
export const moderationCaseEarlierDecisionSchema = z.object({
  cuid: z.string(),
  // The words of the result, from the server
  result: z.string(),
  content_action: moderationContentActionSchema.nullable(),
  member_removed: z.boolean(),
  ground: moderationGroundSchema.nullable(),
  note: z.string().nullable(),
  decided_by: authorSchema.nullable(),
  decided_at: z.coerce.date().nullable(),
});
export type ModerationCaseEarlierDecision = z.infer<typeof moderationCaseEarlierDecisionSchema>;

/**
 * A line of the window of a reported direct message: a message of its author or of a person who reported it (`message`),
 * or messages of other participants (`other`, without text, name or date). A deleted message has no text.
 * WARNING: aligned with DirectMessageWindow.php
 */
export const MODERATION_CASE_CONTEXT_KINDS = ['message', 'other'] as const;
export const moderationCaseContextLineSchema = z.object({
  kind: z.enum(MODERATION_CASE_CONTEXT_KINDS),
  author: authorSchema.nullable(),
  body: z.string().nullable(),
  is_deleted: z.boolean(),
  created_at: z.coerce.date().nullable(),
});
export type ModerationCaseContextLine = z.infer<typeof moderationCaseContextLineSchema>;

/**
 * A moderation case, for the people who may decide on it only. A line of the queue never holds a reporter; the case alone
 * (the large fields) adds the whole copy, the item as it is now, the reports and the earlier decisions.
 * WARNING: aligned with ModerationCaseResource.php
 */
export const moderationCaseSchema = z.object({
  cuid: z.string(),
  item_kind: reportItemKindSchema,
  item_cuid: z.string(),
  source: moderationSourceSchema,
  status: moderationCaseStatusSchema,
  // Null for a profile, a direct message, and an item whose space is gone
  space: z.object({ cuid: z.string(), slug: z.string(), name: z.string() }).nullable(),
  // Null for a deleted account ("Deleted member")
  author: authorSchema.nullable(),
  content_title: z.string().nullable(),
  // Plain text, MODERATION_CASE_EXCERPT_LENGTH characters at most; null once the copy is cleared
  excerpt: z.string().nullable(),
  reports_count: z.number().int(),
  reasons: z.array(reportReasonSchema),
  // The words of the result, from the server ("Open", "Kept", "Removed", "No longer there", ...): shown as they come
  result: z.string(),
  content_action: moderationContentActionSchema.nullable(),
  member_removed: z.boolean(),
  ground: moderationGroundSchema.nullable(),
  note: z.string().nullable(),
  decided_by: authorSchema.nullable(),
  decided_at: z.coerce.date().nullable(),
  closed_at: z.coerce.date().nullable(),
  created_at: z.coerce.date(),
  content_copy: z.string().nullable().optional(),
  content_copied_at: z.coerce.date().nullable().optional(),
  // The operator holds the case while a complaint or a request of an authority is open
  held: z.boolean().optional(),
  // The reader may also remove the author from the community with the decision
  can_remove_member: z.boolean().optional(),
  // "Next open report": the oldest other open case that the reader may decide on
  next_case_cuid: z.string().nullable().optional(),
  // The item as it is now: null when it is gone
  current: z
    .object({
      is_marker: z.boolean(),
      title: z.string().nullable(),
      copy: z.string().nullable(),
      changed: z.boolean(),
      // Null for a direct message: only the participants open a conversation
      url: z.string().nullable(),
      // The comments of a post or the replies of a comment ("Also delete the replies (N)"); null for the other kinds
      replies_count: z.number().int().nullable(),
    })
    .nullable()
    .optional(),
  // A direct message: the earlier messages of the two people of the report, oldest first; null for the other kinds
  context: z.array(moderationCaseContextLineSchema).nullable().optional(),
  reports: z.array(moderationCaseReportSchema).optional(),
  earlier_decisions: z.array(moderationCaseEarlierDecisionSchema).optional(),
});
export type ModerationCase = z.infer<typeof moderationCaseSchema>;

/**
 * A decision of the team about the content or the membership of the reader: the fields of the statement of reasons and
 * the copy of the content. It never holds who reported or who decided.
 * WARNING: aligned with ModerationDecisionResource.php
 */
export const moderationDecisionSchema = z.object({
  cuid: z.string(),
  community: z.object({
    cuid: z.string(),
    slug: z.string(),
    name: z.string(),
  }),
  item_kind: reportItemKindSchema,
  item_cuid: z.string(),
  source: moderationSourceSchema,
  content_action: moderationContentActionSchema,
  member_removed: z.boolean(),
  ground: moderationGroundSchema.nullable(),
  note: z.string().nullable(),
  decided_at: z.coerce.date(),
  // The words of the statement of reasons, from the server: shown as they come. WARNING: aligned with ModerationStatement.php
  statement: z.object({
    decision: z.string(),
    // Which content a removal of the member only is about (#1480); null when the first sentence names it
    about: z.string().nullable(),
    rule: z.string().nullable(),
    origin: z.string(),
    effect: z.string(),
    contest: z.string(),
  }),
  content_title: z.string().nullable(),
  content_copy: z.string().nullable(),
  content_copied_at: z.coerce.date().nullable(),
});
export type ModerationDecision = z.infer<typeof moderationDecisionSchema>;

/**
 * The kinds whose removal can take the replies with it: the comments of a post, the replies of a comment (ADR 0050)
 */
export const MODERATION_KINDS_WITH_REPLIES: readonly ReportItemKind[] = ['post', 'comment'];

/**
 * The decision of the team on one case of the given kind. A profile is kept: the action on it is `remove_member`.
 * `delete_replies` goes only with the removal of a post or a comment. A removal needs `ground`; `note` is required with
 * `policy_illegal` and `community_rules`; a "keep" without the removal of the member carries neither.
 * WARNING: aligned with DecideModerationCase.php
 */
export const moderationCaseDecisionInputSchemaFor = (itemKind: ReportItemKind) =>
  z
    .object({
      content_action: z.enum(['kept', 'removed']),
      delete_replies: z.boolean().optional(),
      remove_member: z.boolean().optional(),
      ground: moderationGroundSchema.nullable().optional(),
      note: z.string().max(MODERATION_NOTE_MAX_LENGTH).nullable().optional(),
    })
    .superRefine((input, context) => {
      const removesContent = input.content_action === 'removed';
      if (removesContent && itemKind === 'profile') {
        context.addIssue({
          code: 'custom',
          path: ['content_action'],
          message: 'A profile is kept. To act on it, remove the member from the community.',
        });
      }
      if (input.delete_replies === true && (!removesContent || !MODERATION_KINDS_WITH_REPLIES.includes(itemKind))) {
        context.addIssue({
          code: 'custom',
          path: ['delete_replies'],
          message: 'Only the removal of a post or a comment also deletes its replies.',
        });
      }
      refineRuleAndNote(input, context);
    });

/**
 * The rule and the note of a decision: a removal names its rule, two rules need a note, a "keep" carries neither
 */
function refineRuleAndNote(input: DecisionFields, context: z.RefinementCtx): void {
  const removes = input.content_action === 'removed' || input.remove_member === true;
  if (!removes) {
    if (input.ground) {
      context.addIssue({ code: 'custom', path: ['ground'], message: 'A rule goes with a removal only.' });
    }
    if (input.note) {
      context.addIssue({ code: 'custom', path: ['note'], message: 'A note to the author goes with a removal only.' });
    }
    return;
  }
  if (!input.ground) {
    context.addIssue({ code: 'custom', path: ['ground'], message: 'Choose the rule that it breaks.' });
  } else if (moderationGroundNeedsNote(input.ground) && !input.note?.trim()) {
    context.addIssue({ code: 'custom', path: ['note'], message: 'Name the law or the rule, and say why.' });
  }
}

interface DecisionFields {
  content_action: 'kept' | 'removed';
  remove_member?: boolean | undefined;
  ground?: ModerationGround | null | undefined;
  note?: string | null | undefined;
}

/**
 * The rules whose removal needs a note to the author: it names the law or the rule. WARNING: aligned with
 * KnowiiModerationGround::needsNote()
 */
export function moderationGroundNeedsNote(ground: ModerationGround): boolean {
  return ground === 'policy_illegal' || ground === 'community_rules';
}

export type ModerationCaseDecisionInput = z.infer<ReturnType<typeof moderationCaseDecisionInputSchemaFor>>;

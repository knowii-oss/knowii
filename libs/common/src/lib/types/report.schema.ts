import { z } from 'zod';

/**
 * The kinds of items that a member reports (#1394, ADR 0081). A comment of a post, of a resource and of an event is one
 * kind. `direct_message` comes with the reports of direct messages (slice R2c).
 * WARNING: aligned with KnowiiReportItemKind.php
 */
export const REPORT_ITEM_KINDS = ['post', 'comment', 'chat_message', 'direct_message', 'resource', 'profile'] as const;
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
export const REPORT_RESULTS = ['open', 'removed', 'kept', 'gone', 'not_decided', 'removed_from_community'] as const;
export const reportResultSchema = z.enum(REPORT_RESULTS);
export type ReportResult = z.infer<typeof reportResultSchema>;

export const REPORT_RESULT_LABELS: Record<ReportResult, string> = {
  open: 'Open',
  removed: 'Removed',
  kept: 'Kept',
  gone: 'No longer there',
  not_decided: 'Not decided',
  removed_from_community: 'Removed from the community',
};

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
  created_at: z.coerce.date(),
});
export type Report = z.infer<typeof reportSchema>;

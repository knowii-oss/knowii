import { describe, expect, it } from 'vitest';
import {
  MODERATION_CASE_STATUSES,
  MODERATION_CONTENT_ACTIONS,
  MODERATION_GROUND_LABELS,
  MODERATION_GROUNDS,
  MODERATION_SOURCES,
  REPORT_ITEM_KIND_LABELS,
  REPORT_ITEM_KINDS,
  REPORT_REASON_LABELS,
  REPORT_REASONS,
  reportFormSchema,
  REPORT_RESULTS,
  moderationCaseDecisionInputSchemaFor,
  moderationCaseSchema,
  moderationDecisionSchema,
  reportSchema,
} from './report.schema';

describe('moderationDecisionSchema (#1394)', () => {
  const decision = {
    cuid: 'm1',
    community: { cuid: 'c1', slug: 'notes', name: 'Notes' },
    item_kind: 'post',
    item_cuid: 'p1',
    source: 'report',
    content_action: 'removed',
    member_removed: false,
    ground: 'community_rules',
    note: 'Rule 3: no selling.',
    decided_at: '2026-12-20T09:00:00.000000Z',
    statement: {
      decision: 'Removed.',
      about: null,
      rule: null,
      origin: 'The team found it.',
      effect: 'For good.',
      contest: 'Write to us.',
    },
    content_title: 'A loud post',
    content_copy: 'Buy now',
    content_copied_at: '2026-12-19T09:00:00.000000Z',
  };

  it('reads a decision as ModerationDecisionResource.php sends it', () => {
    const parsed = moderationDecisionSchema.parse(decision);

    expect(parsed.ground).toBe('community_rules');
    expect(parsed.decided_at.toISOString()).toBe('2026-12-20T09:00:00.000Z');
    expect(moderationDecisionSchema.safeParse({ ...decision, content_action: 'kept', member_removed: true }).success).toBe(true);
  });

  it('refuses a value that the server never sends', () => {
    expect(moderationDecisionSchema.safeParse({ ...decision, content_action: null }).success).toBe(false);
    expect(moderationDecisionSchema.safeParse({ ...decision, source: 'filter' }).success).toBe(false);
  });
});

describe('reportSchema (#1394)', () => {
  it('knows the values of the enums of the server', () => {
    expect(REPORT_ITEM_KINDS).toEqual(['post', 'comment', 'chat_message', 'direct_message', 'resource', 'event', 'profile']);
    expect(REPORT_REASONS).toEqual(['spam', 'harassment', 'rules', 'illegal', 'other']);
    expect(REPORT_RESULTS).toEqual([
      'open',
      'removed',
      'kept',
      'gone',
      'not_decided',
      'removed_from_community',
      'kept_member_removed',
      'withdrawn',
    ]);
    expect(MODERATION_CASE_STATUSES).toEqual(['open', 'decided', 'gone', 'not_decided']);
    expect(MODERATION_CONTENT_ACTIONS).toEqual(['kept', 'removed', 'removed_with_replies']);
    expect(MODERATION_SOURCES).toEqual(['report', 'team']);
    expect(MODERATION_GROUNDS).toHaveLength(9);
  });

  it('has a label for each value', () => {
    expect(Object.keys(REPORT_ITEM_KIND_LABELS)).toEqual([...REPORT_ITEM_KINDS]);
    expect(Object.keys(REPORT_REASON_LABELS)).toEqual([...REPORT_REASONS]);
    expect(Object.keys(MODERATION_GROUND_LABELS)).toEqual([...MODERATION_GROUNDS]);
    expect(REPORT_REASON_LABELS.illegal).toBe('Against the law');
  });

  it('needs a reason, a text for two reasons, and the good faith for "Against the law"', () => {
    const fields = (values: unknown) => reportFormSchema.safeParse(values).error?.issues.map((issue) => issue.path[0]) ?? [];

    expect(fields({ reason: null, text: '', good_faith: false })).toEqual(['reason']);
    for (const reason of ['spam', 'harassment', 'rules']) {
      expect(fields({ reason, text: '', good_faith: false })).toEqual([]);
    }
    expect(fields({ reason: 'other', text: '  ', good_faith: false })).toEqual(['text']);
    expect(fields({ reason: 'illegal', text: '', good_faith: false })).toEqual(['text', 'good_faith']);
    expect(fields({ reason: 'illegal', text: 'A law', good_faith: true })).toEqual([]);
    expect(fields({ reason: 'spam', text: 'x'.repeat(1001), good_faith: false })).toEqual(['text']);
  });

  it('reads a report as ReportResource.php sends it', () => {
    const report = reportSchema.parse({
      cuid: 'r1',
      community: { cuid: 'c1', slug: 'notes', name: 'Notes' },
      item_kind: 'post',
      item_cuid: 'p1',
      reason: 'illegal',
      text: 'It shares the home address of a person.',
      good_faith: true,
      result: 'open',
      result_label: 'Open',
      result_text: null,
      item_url: null,
      created_at: '2026-12-20T09:00:00.000000Z',
    });

    expect(report.item_kind).toBe('post');
    expect(report.result).toBe('open');
    expect(report.created_at.toISOString()).toBe('2026-12-20T09:00:00.000Z');
  });

  it('refuses a value that the server never sends', () => {
    const base = {
      cuid: 'r1',
      community: { cuid: 'c1', slug: 'notes', name: 'Notes' },
      item_kind: 'post',
      item_cuid: 'p1',
      reason: 'spam',
      text: null,
      good_faith: false,
      result: 'open',
      result_label: 'Open',
      result_text: null,
      item_url: null,
      created_at: '2026-12-20T09:00:00.000000Z',
    };

    expect(reportSchema.safeParse(base).success).toBe(true);
    expect(reportSchema.safeParse({ ...base, reason: 'rude' }).success).toBe(false);
    expect(reportSchema.safeParse({ ...base, item_kind: 'page' }).success).toBe(false);
    expect(reportSchema.safeParse({ ...base, result: 'in_review' }).success).toBe(false);
  });
});

describe('moderationCaseSchema (#1394)', () => {
  const line = {
    cuid: 'm1',
    item_kind: 'post',
    item_cuid: 'p1',
    source: 'report',
    status: 'open',
    space: { cuid: 's1', slug: 'general', name: 'General' },
    author: { cuid: 'u1', name: 'Ana', username: 'ana', avatar_url: null },
    content_title: 'A loud post',
    excerpt: 'Buy now at a link',
    reports_count: 3,
    reasons: ['spam', 'harassment'],
    result: 'Open',
    content_action: null,
    member_removed: false,
    ground: null,
    note: null,
    decided_by: null,
    decided_at: null,
    closed_at: null,
    created_at: '2026-12-20T09:00:00.000000Z',
  };

  it('reads a line of the queue as ModerationCaseResource.php sends it, without a reporter', () => {
    const parsed = moderationCaseSchema.parse(line);

    expect(parsed.reasons).toEqual(['spam', 'harassment']);
    expect(parsed.reports).toBeUndefined();
    expect(moderationCaseSchema.safeParse({ ...line, author: null, space: null, excerpt: null }).success).toBe(true);
    expect(moderationCaseSchema.safeParse({ ...line, status: 'in_review' }).success).toBe(false);
  });

  it('reads a case with its copy, its current item, its reports and its earlier decisions', () => {
    const parsed = moderationCaseSchema.parse({
      ...line,
      content_copy: 'Buy **now** at a link',
      content_copied_at: '2026-12-20T09:00:00.000000Z',
      held: true,
      can_remove_member: true,
      next_case_cuid: 'm2',
      current: { is_marker: false, title: 'A loud post', copy: 'Buy later', changed: true, url: 'https://example.com/p', replies_count: 2 },
      reports: [
        {
          cuid: 'r1',
          reporter: null,
          reason: 'other',
          text: 'It sells a scam',
          good_faith: false,
          created_at: '2026-12-20T09:00:00.000000Z',
          is_mine: true,
        },
      ],
      earlier_decisions: [
        {
          cuid: 'm0',
          result: 'Kept',
          content_action: 'kept',
          member_removed: false,
          ground: null,
          note: null,
          decided_by: { cuid: 'u2', name: 'Bo', username: 'bo' },
          decided_at: '2026-12-18T09:00:00.000000Z',
        },
      ],
    });

    expect(parsed.current?.changed).toBe(true);
    expect(parsed.current?.replies_count).toBe(2);
    expect(parsed.held).toBe(true);
    expect(parsed.reports?.[0]?.is_mine).toBe(true);
    expect(parsed.earlier_decisions?.[0]?.content_action).toBe('kept');
    expect(moderationCaseSchema.safeParse({ ...line, current: null }).success).toBe(true);
  });

  it('reads the window of a direct message: the messages of the people of the report, and the other participants without a name', () => {
    const parsed = moderationCaseSchema.parse({
      ...line,
      item_kind: 'direct_message',
      space: null,
      current: { is_marker: false, title: null, copy: 'A threat', changed: false, url: null, replies_count: null },
      context: [
        {
          kind: 'message',
          author: { cuid: 'u1', name: 'Ana', username: 'ana', avatar_url: null },
          body: 'Earlier',
          is_deleted: false,
          created_at: '2026-12-20T09:00:00.000000Z',
        },
        { kind: 'other', author: null, body: null, is_deleted: false, created_at: null },
      ],
    });

    expect(parsed.current?.url).toBeNull();
    expect(parsed.context?.[1]?.kind).toBe('other');
    expect(moderationCaseSchema.safeParse({ ...line, context: null }).success).toBe(true);
    expect(
      moderationCaseSchema.safeParse({
        ...line,
        context: [{ kind: 'reaction', author: null, body: null, is_deleted: false, created_at: null }],
      }).success,
    ).toBe(false);
  });
});

describe('moderationCaseDecisionInputSchemaFor (#1394)', () => {
  it('takes a keep, and a removal with its rule', () => {
    expect(moderationCaseDecisionInputSchemaFor('post').safeParse({ content_action: 'kept' }).success).toBe(true);
    expect(moderationCaseDecisionInputSchemaFor('post').safeParse({ content_action: 'removed', ground: 'policy_spam' }).success).toBe(true);
    expect(
      moderationCaseDecisionInputSchemaFor('post').safeParse({
        content_action: 'kept',
        remove_member: true,
        ground: 'policy_impersonation',
      }).success,
    ).toBe(true);
  });

  it('refuses what the server refuses', () => {
    expect(
      moderationCaseDecisionInputSchemaFor('post').safeParse({ content_action: 'removed_with_replies', ground: 'policy_spam' }).success,
    ).toBe(false);
    expect(moderationCaseDecisionInputSchemaFor('post').safeParse({ content_action: 'removed' }).success).toBe(false);
    expect(
      moderationCaseDecisionInputSchemaFor('post').safeParse({ content_action: 'removed', ground: 'policy_illegal', note: '  ' }).success,
    ).toBe(false);
    expect(moderationCaseDecisionInputSchemaFor('post').safeParse({ content_action: 'removed', ground: 'community_rules' }).success).toBe(
      false,
    );
    expect(moderationCaseDecisionInputSchemaFor('post').safeParse({ content_action: 'kept', ground: 'policy_spam' }).success).toBe(false);
    expect(moderationCaseDecisionInputSchemaFor('post').safeParse({ content_action: 'kept', note: 'Fine' }).success).toBe(false);
    expect(
      moderationCaseDecisionInputSchemaFor('post').safeParse({ content_action: 'removed', ground: 'policy_spam', note: 'a'.repeat(1001) })
        .success,
    ).toBe(false);
  });

  it('takes the replies with the removal of a post or a comment only', () => {
    for (const kind of ['post', 'comment'] as const) {
      expect(
        moderationCaseDecisionInputSchemaFor(kind).safeParse({ content_action: 'removed', delete_replies: true, ground: 'policy_spam' })
          .success,
      ).toBe(true);
    }
    for (const kind of ['chat_message', 'direct_message', 'resource'] as const) {
      const parsed = moderationCaseDecisionInputSchemaFor(kind).safeParse({
        content_action: 'removed',
        delete_replies: true,
        ground: 'policy_spam',
      });
      expect(parsed.success).toBe(false);
      expect(parsed.error?.issues[0]?.path).toEqual(['delete_replies']);
    }
  });

  it('refuses the replies on a keep, as the server does', () => {
    const parsed = moderationCaseDecisionInputSchemaFor('post').safeParse({ content_action: 'kept', delete_replies: true });

    expect(parsed.success).toBe(false);
    expect(parsed.error?.issues.map((issue) => issue.message)).toEqual([
      'Only the removal of a post or a comment also deletes its replies.',
    ]);
    expect(moderationCaseDecisionInputSchemaFor('post').safeParse({ content_action: 'kept', delete_replies: false }).success).toBe(true);
  });

  it('keeps a profile: the action on it is the removal of the member', () => {
    const removed = moderationCaseDecisionInputSchemaFor('profile').safeParse({
      content_action: 'removed',
      ground: 'policy_impersonation',
    });

    expect(removed.success).toBe(false);
    expect(removed.error?.issues[0]?.path).toEqual(['content_action']);
    expect(removed.error?.issues[0]?.message).toBe('A profile is kept. To act on it, remove the member from the community.');
    expect(moderationCaseDecisionInputSchemaFor('profile').safeParse({ content_action: 'kept' }).success).toBe(true);
    expect(
      moderationCaseDecisionInputSchemaFor('profile').safeParse({
        content_action: 'kept',
        remove_member: true,
        ground: 'policy_impersonation',
      }).success,
    ).toBe(true);
  });
});

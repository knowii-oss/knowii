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
  REPORT_RESULT_LABELS,
  REPORT_RESULTS,
  reportSchema,
} from './report.schema';

describe('reportSchema (#1394)', () => {
  it('knows the values of the enums of the server', () => {
    expect(REPORT_ITEM_KINDS).toEqual(['post', 'comment', 'chat_message', 'direct_message', 'resource', 'profile']);
    expect(REPORT_REASONS).toEqual(['spam', 'harassment', 'rules', 'illegal', 'other']);
    expect(REPORT_RESULTS).toEqual(['open', 'removed', 'kept', 'gone', 'not_decided', 'removed_from_community']);
    expect(MODERATION_CASE_STATUSES).toEqual(['open', 'decided', 'gone', 'not_decided']);
    expect(MODERATION_CONTENT_ACTIONS).toEqual(['kept', 'removed', 'removed_with_replies']);
    expect(MODERATION_SOURCES).toEqual(['report', 'team']);
    expect(MODERATION_GROUNDS).toHaveLength(9);
  });

  it('has a label for each value', () => {
    expect(Object.keys(REPORT_ITEM_KIND_LABELS)).toEqual([...REPORT_ITEM_KINDS]);
    expect(Object.keys(REPORT_REASON_LABELS)).toEqual([...REPORT_REASONS]);
    expect(Object.keys(REPORT_RESULT_LABELS)).toEqual([...REPORT_RESULTS]);
    expect(Object.keys(MODERATION_GROUND_LABELS)).toEqual([...MODERATION_GROUNDS]);
    expect(REPORT_REASON_LABELS.illegal).toBe('Against the law');
    expect(REPORT_RESULT_LABELS.gone).toBe('No longer there');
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
      created_at: '2026-12-20T09:00:00.000000Z',
    };

    expect(reportSchema.safeParse(base).success).toBe(true);
    expect(reportSchema.safeParse({ ...base, reason: 'rude' }).success).toBe(false);
    expect(reportSchema.safeParse({ ...base, item_kind: 'page' }).success).toBe(false);
    expect(reportSchema.safeParse({ ...base, result: 'in_review' }).success).toBe(false);
  });
});

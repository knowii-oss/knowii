import { z } from 'zod';
import type { ProgramState } from '@knowii/common';
import { lockedSpaceSchema, programDoorSchema, programPageAccessSchema, programStepSchema, programStepTypeSchema } from '@knowii/common';
import type { ProgramDraft } from './path-editor';

/*
 * The changes of a program that are not saved, in the `sessionStorage` of the tab (#1863): "Back", a crash and a reload leave
 * the page without a question that can stop them, and the editor offers the changes again at its next opening. The key has the
 * account, so another account in the same tab never gets them, and they go when the account of the tab changes
 * (history-account.ts).
 */

const PREFIX = 'knowii:program-draft:';

const stepSchema = z.object({
  key: z.string(),
  cuid: z.string().optional(),
  stage: z.string(),
  type: programStepTypeSchema,
  target: programStepSchema.shape.target,
  event: programStepSchema.shape.event,
  resource_type: programStepSchema.shape.resource_type,
  lessons: z.number().optional(),
  page: z.object({ cuid: z.string(), slug: z.string(), space: z.object({ cuid: z.string(), slug: z.string() }) }).optional(),
  pageTitle: z.string().nullable(),
  url: z.string(),
  ownTitle: z.string(),
  minutes: z.string(),
  textMinutes: z.number().nullable().optional(),
  required: z.boolean(),
  onlyIf: z.string(),
  canOpen: z.boolean(),
  gone: z.boolean(),
  // Of the moment when the tab kept it. A mark can change after that: use-free-previews.ts asks again
  access: programPageAccessSchema.optional(),
  lockedSpace: lockedSpaceSchema.optional(),
});
const stageSchema = z.object({ key: z.string(), cuid: z.string().optional(), title: z.string(), text: z.string(), result: z.string() });
/**
 * A tab can hold a draft from before #1915, with the link under its old names. Without this, the draft would not be offered
 */
const withNewNames = (door: unknown): unknown => {
  if (typeof door !== 'object' || door === null) {
    return door;
  }
  const { offerName, offerUrl }: { offerName?: unknown; offerUrl?: unknown } = door;
  // Each name for itself, and a new name wins
  return { wayInName: offerName, wayInUrl: offerUrl, ...door };
};
const draftSchema = z.object({
  words: z.object({ title: z.string(), emoji: z.string(), outcome: z.string(), description: z.string(), start_here_for: z.string() }),
  door: z.preprocess(
    withNewNames,
    z.object({
      who: programDoorSchema,
      groups: z.array(z.object({ cuid: z.string(), name: z.string() })),
      wayInName: z.string(),
      wayInUrl: z.string(),
    }),
  ),
  next: z
    .array(
      z.object({
        key: z.string(),
        program: z
          .object({
            cuid: z.string(),
            title: z.string(),
            slug: z.string(),
            emoji: z.string(),
            state: z.enum(['draft', 'published', 'archived']).optional(),
          })
          .nullable(),
        forWhom: z.string(),
      }),
    )
    .default([]),
  stages: z.array(stageSchema).min(1),
  steps: z.array(stepSchema),
});
const storedSchema = z.object({
  version: z.number().nullable(),
  state: z.enum(['draft', 'published', 'archived']).nullable(),
  base: draftSchema,
  draft: draftSchema,
});

export interface StoredDraft {
  /**
   * The version and the state of the program that the person changed. Null for a program that was never saved
   */
  version: number | null;
  state: ProgramState | null;
  /**
   * What that version held: the difference with `draft` is what the person changed
   */
  base: ProgramDraft;
  draft: ProgramDraft;
}

export const draftKey = (account: string, community: string, program: string | null): string =>
  `${PREFIX}${account}:${community}:${program ?? 'new'}`;

/**
 * Null when there is none, and for a text that this version of the application did not write
 */
export function readDraft(key: string): StoredDraft | null {
  try {
    const found = storedSchema.safeParse(JSON.parse(window.sessionStorage.getItem(key) ?? 'null'));
    return found.success ? (found.data as StoredDraft) : null;
  } catch {
    return null;
  }
}

export function keepDraft(key: string, draft: StoredDraft): void {
  try {
    window.sessionStorage.setItem(key, JSON.stringify(draft));
  } catch {
    // No storage, or a full one: the page still holds the changes
  }
}

export function forgetDraft(key: string): void {
  try {
    window.sessionStorage.removeItem(key);
  } catch {
    // Nothing was kept
  }
}

/**
 * Every program of the tab: the account of the tab is another one now
 */
export function forgetProgramDrafts(): void {
  try {
    for (const key of Object.keys(window.sessionStorage)) {
      if (key.startsWith(PREFIX)) {
        window.sessionStorage.removeItem(key);
      }
    }
  } catch {
    // Nothing was kept
  }
}

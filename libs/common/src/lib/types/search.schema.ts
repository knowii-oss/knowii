import { z } from 'zod';
import type { CommunityMember } from './member.schema';
import { authorSchema } from './post.schema';
import { spaceTypeSchema } from './space.schema';

/**
 * The kinds of the search page of a community (#123, ADR 0099), in the order of the page. The value is in its address.
 * WARNING: aligned with KnowiiSearchTab.php
 */
export const SEARCH_KINDS = ['posts', 'comments', 'pages', 'members'] as const;
export type SearchKind = (typeof SEARCH_KINDS)[number];
/** The kinds with a text and an extract: each has its route in the API */
export type SearchTextKind = Exclude<SearchKind, 'members'>;

/**
 * A piece of a title or of an extract: plain text. `match`: these words answer the question. The page shows them in a mark, and
 * never reads HTML
 */
export const matchPartSchema = z.object({ text: z.string(), match: z.boolean() });
export type MatchPart = z.infer<typeof matchPartSchema>;

/**
 * The space of a result. Without a `cuid`, or locked, for a free lesson of a space that the reader cannot open (#1881)
 */
export const searchSpaceSchema = z.object({
  cuid: z.string().optional(),
  name: z.string(),
  slug: z.string(),
  emoji: z.string().optional(),
  type: spaceTypeSchema,
  locked: z.boolean(),
});

/**
 * What a comment is about
 */
export const searchItemSchema = z.object({
  type: z.enum(['post', 'lesson', 'page', 'event', 'resource']),
  cuid: z.string(),
  slug: z.string(),
  // Empty for a deleted post, which stays while it has comments of other people
  title: z.string(),
  is_deleted: z.boolean(),
});
export type SearchItem = z.infer<typeof searchItemSchema>;

/**
 * A text that the search found. WARNING: aligned with SearchResultResource.php
 */
export const searchResultSchema = z.object({
  cuid: z.string(),
  type: z.enum(['post', 'lesson', 'page', 'comment']),
  // null for a comment: its address and its title are the ones of `item`
  slug: z.string().nullable(),
  title: z.string().nullable(),
  title_parts: z.array(matchPartSchema).nullable(),
  extract: z.array(matchPartSchema),
  author: authorSchema.nullable(),
  created_at: z.coerce.date(),
  space: searchSpaceSchema,
  item: searchItemSchema.nullable(),
});
export type SearchResult = z.infer<typeof searchResultSchema>;

/**
 * What an answer of the search says beside its pagination. `isCapped`: there are more than SEARCH_MOST. `isComplete`: false while the
 * instance still reads its older texts
 */
export const searchMetadataSchema = z.object({ isCapped: z.boolean(), isComplete: z.boolean() });
export type SearchMetadata = z.infer<typeof searchMetadataSchema>;

/**
 * The results of one kind on the page: the first ones, and how many there are (SEARCH_MOST at most)
 */
export interface SearchList<T> {
  items: T[];
  total: number;
  isCapped: boolean;
}

export type SearchLists = Record<SearchTextKind, SearchList<SearchResult>> & { members: SearchList<CommunityMember> };

/**
 * Why there is no answer: too many searches in a minute, or a question that the server did not answer, with its words
 */
export type SearchRefusal = { reason: 'too-many'; message: null } | { reason: 'not-read'; message: string };

/**
 * The prop `search` of the search page. WARNING: aligned with SearchController.php
 */
export interface CommunitySearch {
  /** The question as the person wrote it, without the spaces around it */
  query: string;
  /** The kind that shows alone. null: the first results of each kind */
  kind: SearchKind | null;
  /** How many results of this kind the page has asked for: the address holds it, so a step back gives them again */
  shown: number;
  /** Only the first words of the question count */
  wasCut: boolean;
  /** null: no question yet, or a refusal */
  results: SearchLists | null;
  refusal: SearchRefusal | null;
  /** When nothing answers: the first discussion where the person can write */
  askIn: { name: string; slug: string } | null;
  isComplete: boolean;
}

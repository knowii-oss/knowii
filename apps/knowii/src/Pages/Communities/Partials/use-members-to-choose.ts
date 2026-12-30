import { useCallback, useEffect, useState } from 'react';
import type { ApiResult, CommunityMember, Paginated } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';

// The most that the API gives. The owner comes first, then the team: the first page holds the whole team of a normal community, and all of a
// small one. A search that finds more people than this needs more words
const PAGE_SIZE = 100;

const SEARCH_DELAY_MS = 150;

const NO_SEARCH = { query: '', found: [] };

interface Props {
  communityCuid: string;
  /**
   * Nothing loads while this is false
   */
  open: boolean;
  /**
   * Changes when the members changed: the first page loads again
   */
  refreshKey: number;
  /**
   * What the person types in the search field
   */
  query: string;
}

interface Loaded {
  people: CommunityMember[];
  /**
   * The first page holds every member: a search has nobody else to find
   */
  isEveryone: boolean;
}

const withoutTheOwner = (result: Extract<ApiResult<Paginated<CommunityMember>>, { ok: true }>) =>
  result.data.items.filter((member) => member.role !== 'owner');

const without = (people: readonly CommunityMember[], others: readonly CommunityMember[]) =>
  people.filter((person) => !others.some((other) => other.cuid === person.cuid));

/**
 * The members of a community, without its owner, for a field that chooses one of them (#1910): the first page, and the ones that the
 * search on the server finds while the person types. A search only adds people, so the order of its answers says nothing.
 */
export function useMembersToChoose({ communityCuid, open, refreshKey, query }: Props) {
  const [loaded, setLoaded] = useState<Loaded | null>(null);
  // The list did not come: never "nobody", which a failed load does not know (#1595)
  const [hasFailed, setHasFailed] = useState(false);
  const [tries, setTries] = useState(0);
  // The last search with an answer: who it found, and the words when it did not work
  const [answered, setAnswered] = useState<{ query: string; found: readonly string[]; error?: string | undefined }>(NO_SEARCH);

  useEffect(() => {
    if (!open) {
      return;
    }
    let cancelled = false;
    void knowiiApiClient.communities.members.list(communityCuid, PAGE_SIZE, 0).then((result) => {
      if (cancelled) {
        return;
      }
      setHasFailed(!result.ok);
      if (!result.ok) {
        return;
      }
      const people = withoutTheOwner(result);
      const isEveryone = result.data.pagination.nextOffset === null;
      setLoaded((current) => ({ people: isEveryone ? people : [...people, ...without(current?.people ?? [], people)], isEveryone }));
    });
    return () => {
      cancelled = true;
    };
  }, [open, communityCuid, refreshKey, tries]);

  const wanted = loaded === null || loaded.isEveryone ? '' : query.trim();
  useEffect(() => {
    if (!open || wanted === '') {
      return;
    }
    let cancelled = false;
    const timer = setTimeout(() => {
      void knowiiApiClient.communities.members.list(communityCuid, PAGE_SIZE, 0, wanted).then((result) => {
        if (cancelled) {
          return;
        }
        const found = result.ok ? withoutTheOwner(result) : [];
        setAnswered({ query: wanted, found: found.map((member) => member.cuid), error: result.ok ? undefined : result.message });
        if (result.ok) {
          setLoaded((current) => current && { ...current, people: [...without(current.people, found), ...found] });
        }
      });
    }, SEARCH_DELAY_MS);
    return () => {
      cancelled = true;
      clearTimeout(timer);
    };
  }, [open, communityCuid, wanted]);

  return {
    /**
     * Null: not loaded yet
     */
    people: loaded?.people ?? null,
    hasFailed,
    isRetry: tries > 0,
    retry: () => {
      setHasFailed(false);
      setTries((all) => all + 1);
    },
    isSearching: wanted !== '' && answered.query !== wanted,
    searchError: wanted !== '' && answered.query === wanted ? answered.error : undefined,
    /**
     * The server found this person for these words. It reads more than the field does: the words of a name in any order, "o" for "ø"
     */
    isFound: useCallback((cuid: string, words: string) => answered.query === words.trim() && answered.found.includes(cuid), [answered]),
    /**
     * The person is no member any more
     */
    forget: (cuid: string) =>
      setLoaded((current) => current && { ...current, people: current.people.filter((person) => person.cuid !== cuid) }),
    reset: () => {
      setLoaded(null);
      setHasFailed(false);
      setTries(0);
      setAnswered(NO_SEARCH);
    },
  };
}

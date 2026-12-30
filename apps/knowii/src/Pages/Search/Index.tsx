import { useEffect, useRef, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import type {
  Community,
  CommunitySearch,
  CommunityMember,
  NavigationSpaceGroup,
  SearchKind,
  SearchLists,
  SearchResult,
} from '@knowii/common';
import {
  COMMUNITY_URL,
  HttpStatus,
  isolate,
  knowiiApiClient,
  SEARCH_FIRST_RESULTS,
  SEARCH_KINDS,
  SEARCH_MOST,
  SEARCH_PAGE_SIZE,
  SEARCH_QUESTION_MAX_LENGTH,
  SPACE_URL,
} from '@knowii/common';
import { FaMagnifyingGlass } from 'react-icons/fa6';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import { FoundMember } from '@/Components/Search/FoundMember';
import { searchAddress } from '@/Components/Search/search-address';
import { SEARCH_WORDS } from '@/Components/Search/search-words';
import { SearchResultEntry } from '@/Components/Search/SearchResultEntry';
import { CommunityShell } from '@/Components/Spaces/CommunityShell';
import type { BreadcrumbItem } from '@/Components/ui';
import {
  Button,
  Callout,
  Card,
  EmptyState,
  focusInView,
  LinkButton,
  LinkTabs,
  LoadMoreButton,
  PageHeading,
  sentence,
  TextInput,
  useCoarsePointer,
  useFocusAfterRender,
} from '@/Components/ui';
import { cameFromHistory } from '@/history-moves';
import { holdsFreeLesson, rememberFreeLesson } from '@/history-spaces';

interface Props {
  // WARNING: aligned with SearchController::index()
  community: Community;
  spaceGroups: NavigationSpaceGroup[];
  search: CommunitySearch;
}

/**
 * The end of a "Load more" of the open results: how many it added, or why it did not. Another search takes it away
 */
interface MoreState {
  of: string;
  loaded: number | null;
  error: string | null;
}

// The minute of the budget of the searches
const SECOND_TRY_MS = 60_000;
const LOOKS_AGAIN_MS = 1000;

const numberOf = ({ total, isCapped }: { total: number; isCapped: boolean }): string => (isCapped ? `${total}+` : String(total));

/**
 * The number of all the kinds together. With more than 500 of one kind, nobody counted them all
 */
const numberOfAll = (results: SearchLists) => ({
  total: SEARCH_KINDS.reduce((sum, one) => sum + results[one].total, 0),
  isCapped: SEARCH_KINDS.some((one) => results[one].isCapped),
});

/**
 * The search of a community (#123, ADR 0099): one field, and what the reader can open with these words, by kind.
 *
 * The address holds the question, the kind and how many results show, so a reload, "Back" and a shared link give the search again, for the
 * person who opens it. "Load more" reads the API, and puts its results in the page of the history too: "Back" from a result shows them at the
 * same place at once, and the page then asks the server again, for the rights of now.
 *
 * A search starts with Enter or the button, never at each letter. The last question wins: another one ends the search that runs, and an
 * answer never takes words that the person typed since, nor their focus. A refusal is a state of the page: the question stays in its field.
 */
export default function SearchPage({ community, spaceGroups, search }: Props) {
  const { query, kind, shown, wasCut, results, refusal, askIn, isComplete } = search;
  const [text, setText] = useState(query);
  // The words of the field when the last search started
  const [sentText, setSentText] = useState(query);
  const [shownQuery, setShownQuery] = useState(query);
  if (shownQuery !== query) {
    // Another search opened. After an answer that was lost, the question of the page is the one of before, and the field keeps its words.
    // It also keeps the words that the person typed while the search ran
    setShownQuery(query);
    if (query === '' || text === sentText) {
      setText(query);
    }
  }
  const [isSearching, setIsSearching] = useState(false);
  const [isLoadingMore, setIsLoadingMore] = useState(false);
  // After "Back", the page asks for the results of now: "Load more" waits for them, because they take the place of the list
  const [isRefreshing, setIsRefreshing] = useState(false);
  const isAdding = useRef(false);
  const [more, setMore] = useState<MoreState | null>(null);
  const isTouch = useCoarsePointer();
  // The focus goes to the line with the number: a screen reader reads it there, and not a second time as news
  const [isFocused, setIsFocused] = useState(false);
  const fieldRef = useRef<HTMLInputElement>(null);
  const statusRef = useRef<HTMLParagraphElement>(null);
  const resultsRef = useRef<HTMLDivElement>(null);
  const focusAfterRender = useFocusAfterRender();

  const address = searchAddress(community.slug, { query, kind });
  // The search that shows now: an answer of "Load more" for another one is dropped
  const addressRef = useRef(address);
  useEffect(() => {
    addressRef.current = address;
  }, [address]);

  // The page without a question is there to type in
  const isStart = query === '';
  useEffect(() => {
    if (isStart) {
      fieldRef.current?.focus();
    }
  }, [isStart]);

  useEffect(() => {
    if (!cameFromHistory() || isStart) {
      return;
    }
    let cancel: (() => void) | undefined;
    let nextTry: number | undefined;
    const refresh = () =>
      router.reload({
        only: ['search'],
        onCancelToken: (token) => {
          cancel = () => token.cancel();
        },
        onStart: () => setIsRefreshing(true),
        // The results of the history stay when the person made too many searches in a minute, and the page asks again after it
        onHttpException: ({ status }) => {
          if (status !== HttpStatus.TOO_MANY_REQUESTS) {
            return undefined;
          }
          nextTry = window.setTimeout(refreshAgain, SECOND_TRY_MS);
          return false;
        },
        onFinish: () => setIsRefreshing(false),
      });
    // The answer takes the place of the list, so it waits for the results that "Load more" adds
    const refreshAgain = () => {
      if (isAdding.current) {
        nextTry = window.setTimeout(refreshAgain, LOOKS_AGAIN_MS);
      } else {
        refresh();
      }
    };
    const stop = () => {
      window.clearTimeout(nextTry);
      cancel?.();
    };
    refresh();
    // Another search or another page opens: a late answer about the results of the history must not take its place
    const stopListening = router.on('before', ({ detail: { visit } }) => {
      if (!visit.async) {
        stop();
      }
    });
    return () => {
      stopListening();
      stop();
    };
    // Once, when the page opens: a page that comes from the history starts again
  }, []);

  // "Show all" opens the results of one kind, and its link goes away: the focus goes to the line with the number, at the top of the new
  // list. Not the focus of a person who went somewhere else meanwhile. A refused search has no number: the field, as after Enter
  const goesToNumber = useRef(false);
  const showAllVisit = {
    onStart: () => setIsFocused(true),
    onSuccess: ({ props }: { props: object }) => {
      const active = document.activeElement;
      const stayed = active === null || active === document.body || active.closest('[data-show-all]') !== null;
      const hasResults = ((props as Partial<Props>).search?.results ?? null) !== null;
      goesToNumber.current = stayed && hasResults;
      if (stayed) {
        focusAfterRender(() => (hasResults ? statusRef.current : fieldRef.current));
      }
    },
    onFinish: () => {
      if (!goesToNumber.current) {
        setIsFocused(false);
      }
      goesToNumber.current = false;
    },
  };

  // The number of the last search of the field: what an older one, or a "Load more" from before it, still answers does not count
  const lastSearch = useRef(0);

  const startSearch = () => {
    // An address has a limit of its own, and only the first words count
    const question = Array.from(text.trim()).slice(0, SEARCH_QUESTION_MAX_LENGTH).join('').trim();
    if (question === '') {
      fieldRef.current?.focus();
      return;
    }
    if (isSearching && text === sentText) {
      return;
    }
    const number = ++lastSearch.current;
    setSentText(text);
    let hasResults = false;
    router.visit(searchAddress(community.slug, { query: question, kind }), {
      preserveState: true,
      only: ['search'],
      onStart: () => {
        setIsSearching(true);
        setMore(null);
        setIsFocused(isTouch);
      },
      onSuccess: ({ props }) => {
        hasResults = ((props as Partial<Props>).search?.results ?? null) !== null;
      },
      onFinish: () => {
        if (lastSearch.current !== number) {
          // Another question took its place
          return;
        }
        setIsSearching(false);
        const field = fieldRef.current;
        const isUntouched =
          field !== null &&
          [text, question].includes(field.value) &&
          [field, document.body].includes(document.activeElement as HTMLElement);
        if (isTouch && hasResults && isUntouched) {
          // On a touch screen the focus leaves the field, so the keyboard closes and the results show
          focusAfterRender(() => statusRef.current);
        } else {
          setIsFocused(false);
        }
      },
    });
  };

  // The result that gets the focus when the next ones are on the page: the router shows them a moment after the answer
  const nextFocus = useRef<string | null>(null);
  useEffect(() => {
    const link = Array.from(resultsRef.current?.querySelectorAll<HTMLElement>('[data-result-link]') ?? []).find(
      (one) => one.dataset['resultLink'] === nextFocus.current,
    );
    nextFocus.current = null;
    if (link) {
      focusInView(link);
    }
  }, [results]);

  const loadMore = async (open: SearchKind) => {
    const number = lastSearch.current;
    const pressed = document.activeElement;
    isAdding.current = true;
    setIsLoadingMore(true);
    setMore(null);
    const answer =
      open === 'members'
        ? await knowiiApiClient.communities.members.list(community.cuid, SEARCH_PAGE_SIZE, shown, query)
        : await knowiiApiClient.communities.search(community.cuid, open, query, SEARCH_PAGE_SIZE, shown);
    isAdding.current = false;
    setIsLoadingMore(false);
    if (addressRef.current !== address || lastSearch.current !== number) {
      // Another search opened meanwhile
      return;
    }
    if (!answer.ok) {
      const error = answer.status === HttpStatus.TOO_MANY_REQUESTS ? SEARCH_WORDS.tooMany : answer.message;
      setMore({ of: address, loaded: null, error });
      return;
    }

    const { items, pagination } = answer.data;
    const known = new Set((results?.[open].items ?? []).map(({ cuid }) => cuid));
    // A new text moves the others one place down: a result that shows already comes once
    const added = (items as (SearchResult | CommunityMember)[]).filter(({ cuid }) => !known.has(cuid));
    const list = {
      total: Math.min(pagination.totalCount, SEARCH_MOST),
      isCapped: 'metadata' in answer.data ? answer.data.metadata.isCapped : pagination.totalCount > SEARCH_MOST,
    };
    const nowShown = Math.min(shown + SEARCH_PAGE_SIZE, SEARCH_MOST);
    if (holdsFreeLesson(open === 'pages' ? added : [])) {
      rememberFreeLesson(community.cuid);
    }
    const last = results?.[open].items.at(-1);
    const next = added[0] ?? (nowShown >= list.total ? last : undefined);
    // The button can go away: the reader goes on at the first new result, or at the last one. Not a reader who went somewhere else meanwhile
    nextFocus.current = document.activeElement === pressed ? (next?.cuid ?? null) : null;
    // The page of the history gets the results too, without a new entry
    router.replace<{ search: CommunitySearch }>({
      url: searchAddress(community.slug, { query, kind: open, shown: nowShown }),
      props: (page) => ({
        ...page,
        search: withMore(page.search, open, added, list, nowShown),
      }),
      preserveState: true,
      preserveScroll: true,
    });
    setMore({ of: address, loaded: added.length > 0 ? added.length : null, error: null });
  };

  const all = results === null ? null : numberOfAll(results);
  const open = results === null || all === null ? null : kind === null ? all : results[kind];
  const isNone = open?.total === 0;
  const found = (count: string) =>
    kind === null ? SEARCH_WORDS.found(count, isolate(query)) : SEARCH_WORDS.foundOf(kind, count, isolate(query));
  const none = kind === null ? SEARCH_WORDS.none(isolate(query)) : SEARCH_WORDS.noneOf(kind, isolate(query));

  const listOf = (one: SearchKind, lists: SearchLists) => (
    <Card className="p-0">
      <ul className="divide-y divide-border">
        {one === 'members'
          ? lists.members.items.map((member) => <FoundMember key={member.cuid} member={member} communitySlug={community.slug} />)
          : lists[one].items.map((result) => <SearchResultEntry key={result.cuid} result={result} communitySlug={community.slug} />)}
      </ul>
    </Card>
  );

  const breadcrumbItems: BreadcrumbItem[] = [
    {
      label: community.name,
      href: route(COMMUNITY_URL, { communitySlug: community.slug }),
    },
    { label: SEARCH_WORDS.title, icon: <FaMagnifyingGlass aria-hidden="true" /> },
  ];

  return (
    <AppLayout
      browserPageTitle={`${SEARCH_WORDS.title} - ${community.name}`}
      breadcrumbItems={breadcrumbItems}
      breadcrumbHome={breadcrumbHome()}
      titleInContent
    >
      <CommunityShell community={community} spaceGroups={spaceGroups} contentWidth="readable">
        <div className="flex flex-col gap-5">
          <PageHeading>{SEARCH_WORDS.title}</PageHeading>

          <div className="flex flex-col gap-2">
            <form
              role="search"
              aria-label={SEARCH_WORDS.field}
              className="flex gap-2"
              onSubmit={(event) => {
                event.preventDefault();
                startSearch();
              }}
            >
              <TextInput
                ref={fieldRef}
                type="search"
                enterKeyHint="search"
                value={text}
                onChange={(event) => setText(event.target.value)}
                placeholder={SEARCH_WORDS.placeholder}
                aria-label={SEARCH_WORDS.field}
                autoComplete="off"
                icon={<FaMagnifyingGlass aria-hidden="true" />}
                wrapperClassName="min-w-0 grow"
              />
              {/* On a phone, the keyboard has the button. It takes another question while a search runs */}
              <Button type="submit" loading={isSearching && text === sentText} className="h-11 max-sm:hidden">
                {SEARCH_WORDS.submit}
              </Button>
            </form>
            {wasCut && <p className="text-sm text-muted">{SEARCH_WORDS.cut}</p>}
            {!isComplete && <p className="text-sm text-muted">{SEARCH_WORDS.notComplete}</p>}
          </div>

          {/* It goes away while the next search runs, so a second refusal is said too */}
          {refusal !== null && !isSearching && (
            <div role="alert">
              <Callout tone="warning">{refusal.reason === 'too-many' ? SEARCH_WORDS.tooMany : refusal.message}</Callout>
            </div>
          )}

          {isStart && (
            <div className="flex flex-col gap-3 text-sm">
              <p>
                {SEARCH_WORDS.start.before} <span dir="auto">{community.name}</span> {SEARCH_WORDS.start.after}
              </p>
              <ul className="flex flex-col gap-2 text-muted">
                {SEARCH_WORDS.tips.map(([example, says]) => (
                  <li key={example}>
                    <strong className="text-primary">{example}</strong> {says}
                  </li>
                ))}
              </ul>
            </div>
          )}

          {/* Always in the page, so that a screen reader says each change once. The empty place shows the same words */}
          <p
            ref={statusRef}
            role="status"
            aria-live={isFocused ? 'off' : 'polite'}
            tabIndex={-1}
            onBlur={() => setIsFocused(false)}
            className={open === null || isNone ? 'sr-only' : 'scroll-mt-4 rounded text-sm wrap-anywhere text-muted'}
          >
            {open !== null && (isNone ? none : found(numberOf(open)))}
          </p>
          <p role="status" className="sr-only">
            {more?.of === address && more.loaded !== null && SEARCH_WORDS.loaded(more.loaded)}
          </p>

          {results !== null && all !== null && all.total > 0 && (
            <LinkTabs
              ariaLabel={SEARCH_WORDS.tabs}
              items={[
                { label: SEARCH_WORDS.all, href: searchAddress(community.slug, { query, kind: null }), current: kind === null },
                ...SEARCH_KINDS.filter((one) => results[one].total > 0 || kind === one).map((one) => ({
                  label: `${SEARCH_WORDS.kinds[one]} ${numberOf(results[one])}`,
                  href: searchAddress(community.slug, { query, kind: one }),
                  current: kind === one,
                })),
              ]}
            />
          )}

          {isNone && (
            <EmptyState
              icon={<FaMagnifyingGlass />}
              title={none}
              description={SEARCH_WORDS.tryThis}
              action={
                askIn && (
                  <LinkButton variant="secondary" href={route(SPACE_URL, { communitySlug: community.slug, spaceSlug: askIn.slug })}>
                    {sentence`${SEARCH_WORDS.ask} ${askIn.name}`}
                  </LinkButton>
                )
              }
            />
          )}

          {results !== null && !isNone && (
            <div ref={resultsRef} aria-busy={isSearching || isLoadingMore} className="flex flex-col gap-7">
              {kind === null ? (
                SEARCH_KINDS.filter((one) => results[one].total > 0).map((one) => (
                  <section key={one} aria-labelledby={`found-${one}`} className="flex flex-col gap-2">
                    <h2 id={`found-${one}`} className="text-lg font-extrabold">
                      {SEARCH_WORDS.kinds[one]}
                    </h2>
                    {listOf(one, results)}
                    {results[one].total > SEARCH_FIRST_RESULTS && (
                      <Link
                        href={searchAddress(community.slug, { query, kind: one })}
                        preserveState={true}
                        {...showAllVisit}
                        data-show-all
                        className="touch-target w-fit rounded text-sm font-bold text-secondary-text underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-primary"
                      >
                        {SEARCH_WORDS.showAll(one, numberOf(results[one]))}
                      </Link>
                    )}
                  </section>
                ))
              ) : (
                <div className="flex flex-col gap-3">
                  <h2 className="sr-only">{SEARCH_WORDS.kinds[kind]}</h2>
                  {results[kind].isCapped && <p className="text-sm text-muted">{SEARCH_WORDS.most}</p>}
                  {listOf(kind, results)}
                  {more?.of === address && more.error !== null && (
                    <p role="alert" className="text-center text-sm text-danger-text">
                      {more.error}
                    </p>
                  )}
                  {shown < results[kind].total && (
                    <LoadMoreButton onClick={() => void loadMore(kind)} loading={isLoadingMore || isRefreshing}>
                      {SEARCH_WORDS.loadMore}
                    </LoadMoreButton>
                  )}
                </div>
              )}
            </div>
          )}
        </div>
      </CommunityShell>
    </AppLayout>
  );
}

/**
 * The search with the next results of its open kind
 */
function withMore(
  search: CommunitySearch,
  open: SearchKind,
  added: readonly (SearchResult | CommunityMember)[],
  numbers: { total: number; isCapped: boolean },
  shown: number,
): CommunitySearch {
  if (search.results === null) {
    return search;
  }
  const list = { items: [...search.results[open].items, ...added], ...numbers };

  return { ...search, shown, results: { ...search.results, [open]: list } };
}

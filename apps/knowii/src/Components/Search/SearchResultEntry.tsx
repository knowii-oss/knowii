import { Link } from '@inertiajs/react';
import type { SearchResult } from '@knowii/common';
import { MemberIdentity } from '@/Components/Members/MemberIdentity';
import { MarkedText, RelativeTime } from '@/Components/ui';
import { resultAddress } from './search-address';
import { SEARCH_WORDS } from './search-words';

export interface SearchResultEntryProps {
  result: SearchResult;
  communitySlug: string;
}

/**
 * A text that the search found: its title as the one link to the item, some lines around the words that match, the author, the date and the
 * space. A comment has the title of what it is about. A lesson and a page have only their space, as on their own pages
 */
export function SearchResultEntry({ result, communitySlug }: SearchResultEntryProps) {
  const { item, space } = result;
  const spaceName = (
    <span dir="auto">
      {space.emoji && <span aria-hidden="true">{space.emoji} </span>}
      {space.name}
    </span>
  );

  return (
    <li className="flex min-w-0 flex-col gap-1 px-4 py-3 max-md:pt-1">
      <h3 dir="auto" className="flex text-base font-bold">
        <Link
          href={resultAddress(communitySlug, result)}
          data-result-link={result.cuid}
          className="min-w-0 rounded leading-6 wrap-anywhere hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary max-md:py-2.5"
        >
          {item === null ? (
            <MarkedText parts={result.title_parts ?? []} />
          ) : item.is_deleted ? (
            <span className="font-normal text-muted">{SEARCH_WORDS.onDeletedPost}</span>
          ) : (
            <>
              <span className="font-normal text-muted">{SEARCH_WORDS.onItem}</span> <span dir="auto">{item.title}</span>
            </>
          )}
        </Link>
      </h3>
      {result.extract.length > 0 && (
        <p dir="auto" className="line-clamp-3 text-sm wrap-anywhere md:line-clamp-2">
          <MarkedText parts={result.extract} />
        </p>
      )}
      {result.type === 'lesson' || result.type === 'page' ? (
        <p className="text-xs text-muted">{spaceName}</p>
      ) : (
        <MemberIdentity author={result.author} communitySlug={communitySlug} className="mt-1">
          <RelativeTime date={result.created_at} />
          {spaceName}
        </MemberIdentity>
      )}
    </li>
  );
}

import { Link } from '@inertiajs/react';
import type { FreePreviewLink, LockedAccess, SpaceLockScreen } from '@knowii/common';
import { COMMUNITY_ABOUT_URL, lockedSpaceEmoji, PAGE_URL, safeHttpUrl } from '@knowii/common';
import { FaArrowRight, FaArrowUpRightFromSquare, FaLock } from 'react-icons/fa6';
import { FREE_PREVIEW_WORDS } from '@/Components/SpacePages/free-preview-words';
import { ownAccessWords } from '@/Components/Communities/AccessReasons';
import { MarkdownContent, PageHeading, useAccountTimeZone } from '@/Components/ui';

export interface LockScreenProps {
  lockScreen: SpaceLockScreen;
  /**
   * The community of the space: the page "About" lists its team, the general way in
   */
  communitySlug: string;
  /**
   * The free lessons of the space (#1881), in the order of the course, with the name of the community whose members open them
   */
  tryFirst?: { communityName: string; pages: FreePreviewLink[] } | undefined;
  /**
   * The level of the heading of the title: 1 on the lock page, lower where the page has its own `h1` (the preview of
   * the editor). "Try it first" and "Ways in" are one level below
   */
  headingLevel?: 1 | 2 | 3 | undefined;
  /**
   * The groups that open the space and that the reader had, or that open for them later (#1452)
   */
  access?: LockedAccess[] | undefined;
  /**
   * The start of the ids of the headings: two lock screens on one page (the editor and its preview) never share an id
   */
  idPrefix?: string | undefined;
}

const HEADINGS = { 1: 'h1', 2: 'h2', 3: 'h3', 4: 'h4' } as const;

/**
 * The lock screen of a space (#1421, ADR 0082, design 6.2): what a member without access reads about a space that its
 * managers show locked, and the ways in. Only what the managers wrote for it, and the locked shape of the space: never
 * its description, a count, a member or an item. The one exception: the lessons that every member can open (#1881). An empty lock screen still says what to do (design 3.12). One column at
 * every width: the image takes the full width, the ways in stack.
 */
export function LockScreen({
  lockScreen,
  communitySlug,
  tryFirst,
  access = [],
  headingLevel = 1,
  idPrefix = 'lock-screen',
}: LockScreenProps) {
  const { space } = lockScreen;
  const zone = useAccountTimeZone();
  const emoji = lockedSpaceEmoji(space);
  const aboutHref = route(COMMUNITY_ABOUT_URL, { communitySlug });
  const Title = HEADINGS[headingLevel];
  const PartHeading = HEADINGS[(headingLevel + 1) as 2 | 3 | 4];
  const titleId = `${idPrefix}-title`;
  const waysInId = `${idPrefix}-ways-in`;
  const tryFirstId = `${idPrefix}-try-first`;
  const [firstFree] = tryFirst?.pages ?? [];

  return (
    <article aria-labelledby={titleId} className="flex flex-col gap-5">
      <header className="flex flex-col gap-2 border-b border-border pb-4">
        {Title === 'h1' ? (
          <PageHeading dir="auto" id={titleId}>
            {lockScreen.title}
          </PageHeading>
        ) : (
          <Title dir="auto" id={titleId} className="text-2xl font-extrabold break-words">
            {lockScreen.title}
          </Title>
        )}
        {lockScreen.title !== space.name && (
          <p className="flex items-center gap-2 text-muted">
            {emoji !== '' && <span aria-hidden="true">{emoji}</span>}
            <span dir="auto" className="min-w-0 break-words">
              {space.name}
            </span>
          </p>
        )}
        <p className="flex items-center gap-2 text-sm font-semibold">
          <FaLock aria-hidden="true" className="shrink-0" />
          Locked: you do not have access to this space.
        </p>
        {access.map(
          ({ group, state, at }) =>
            at !== null && (
              <p key={group.cuid} className="wrap-anywhere">
                {ownAccessWords(group.name, state, at, zone)}
              </p>
            ),
        )}
      </header>

      {lockScreen.image && (
        <img
          src={lockScreen.image.url}
          alt={lockScreen.image.alt}
          width={lockScreen.image.width}
          height={lockScreen.image.height}
          // The server gives the sizes with the srcset: one value for every single image
          {...(lockScreen.image.srcset && lockScreen.image.sizes ? { srcSet: lockScreen.image.srcset, sizes: lockScreen.image.sizes } : {})}
          className="h-auto w-full rounded-xl border border-border"
        />
      )}

      {lockScreen.body_html !== '' ? <MarkdownContent html={lockScreen.body_html} /> : <p>This space is open to some members only.</p>}

      {tryFirst && firstFree && (
        <section aria-labelledby={tryFirstId} className="flex flex-col gap-3">
          <div className="flex flex-col gap-1">
            <PartHeading id={tryFirstId} className="text-lg font-bold">
              {FREE_PREVIEW_WORDS.tryFirst}
            </PartHeading>
            <p>{FREE_PREVIEW_WORDS.freeFor(firstFree.type, tryFirst.pages.length, tryFirst.communityName)}</p>
          </div>
          <ul aria-labelledby={tryFirstId} className="flex flex-col divide-y divide-border rounded-xl border border-border">
            {tryFirst.pages.map((page) => (
              <li key={page.cuid}>
                <Link
                  href={route(PAGE_URL, { communitySlug, spaceSlug: space.slug, pageSlug: page.slug })}
                  className="flex min-h-11 items-center gap-3 px-4 py-2 font-bold hover:bg-overlay/5 hover:underline focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary"
                >
                  <span dir="auto" className="min-w-0 grow wrap-anywhere">
                    {page.title}
                  </span>
                  <FaArrowRight aria-hidden="true" className="size-3 shrink-0 text-muted" />
                </Link>
              </li>
            ))}
          </ul>
        </section>
      )}

      {lockScreen.ways_in.length > 0 ? (
        <section aria-labelledby={waysInId} className="flex flex-col gap-3">
          <PartHeading id={waysInId} className="text-lg font-bold">
            Ways in
          </PartHeading>
          <ul className="flex flex-col gap-3">
            {lockScreen.ways_in.map((wayIn, index) => (
              <WayInItem key={`${index}-${wayIn.url}`} name={wayIn.name} text={wayIn.text} url={wayIn.url} />
            ))}
          </ul>
        </section>
      ) : (
        <p>
          Ask{' '}
          <Link href={aboutHref} className="text-secondary-text underline underline-offset-2">
            the team of the community
          </Link>{' '}
          how to get access.
        </p>
      )}
    </article>
  );
}

/**
 * One way in: its name is the link, its short text below. The link opens in a new tab and sends no address of the space
 * (`noreferrer`). An address that is not http or https is no link
 */
function WayInItem({ name, text, url }: { name: string; text: string; url: string }) {
  const href = safeHttpUrl(url);

  return (
    <li className="flex flex-col gap-1 rounded-xl border border-border p-4">
      {href ? (
        <a
          href={href}
          target="_blank"
          rel="noopener noreferrer"
          className="inline-flex min-h-11 items-center gap-2 self-start font-bold break-words text-secondary-text underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary md:min-h-0"
        >
          <span dir="auto" className="min-w-0 break-words">
            {name}
          </span>
          <FaArrowUpRightFromSquare aria-hidden="true" className="shrink-0 text-sm" /> <span className="sr-only">(opens in a new tab)</span>
        </a>
      ) : (
        <span dir="auto" className="font-bold break-words">
          {name}
        </span>
      )}
      {text !== '' && (
        <p dir="auto" className="text-muted break-words">
          {text}
        </p>
      )}
    </li>
  );
}

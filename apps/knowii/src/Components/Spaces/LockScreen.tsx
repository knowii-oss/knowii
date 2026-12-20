import { Link } from '@inertiajs/react';
import type { SpaceLockScreen } from '@knowii/common';
import { COMMUNITY_ABOUT_URL, safeHttpUrl, SPACE_TYPE_LABELS } from '@knowii/common';
import { FaArrowUpRightFromSquare, FaLock } from 'react-icons/fa6';
import { MarkdownContent } from '@/Components/ui';

export interface LockScreenProps {
  lockScreen: SpaceLockScreen;
  /**
   * The community of the space: the page "About" lists its team, the general way in
   */
  communitySlug: string;
}

// The sizes of the image: the readable width of a page at most (StoredImage::SIZES_SINGLE)
const IMAGE_SIZES = '(min-width: 48rem) 48rem, 100vw';

/**
 * The lock screen of a space (#1421, ADR 0082, design 6.2): what a member without access reads about a space that its
 * managers show locked, and the ways in. Only what the managers wrote for it, and the locked shape of the space: never
 * its description, a count, a member or an item. An empty lock screen still says what to do (design 3.12). One column at
 * every width: the image takes the full width, the ways in stack.
 */
export function LockScreen({ lockScreen, communitySlug }: LockScreenProps) {
  const { space } = lockScreen;
  const emoji = space.emoji || SPACE_TYPE_LABELS[space.type].emoji;
  const aboutHref = route(COMMUNITY_ABOUT_URL, { communitySlug });

  return (
    <article aria-labelledby="lock-screen-title" className="flex flex-col gap-5">
      <header className="flex flex-col gap-2 border-b border-border pb-4">
        <h1 id="lock-screen-title" className="text-2xl font-extrabold break-words">
          {lockScreen.title}
        </h1>
        {lockScreen.title !== space.name && (
          <p className="flex items-center gap-2 text-muted">
            <span aria-hidden="true">{emoji}</span>
            <span className="min-w-0 break-words">{space.name}</span>
          </p>
        )}
        <p className="flex items-center gap-2 text-sm font-semibold">
          <FaLock aria-hidden="true" className="shrink-0" />
          Locked: you do not have access to this space.
        </p>
      </header>

      {lockScreen.image && (
        <img
          src={lockScreen.image.url}
          alt={lockScreen.image.alt}
          width={lockScreen.image.width}
          height={lockScreen.image.height}
          {...(lockScreen.image.srcset ? { srcSet: lockScreen.image.srcset, sizes: IMAGE_SIZES } : {})}
          className="h-auto w-full rounded-xl border border-border"
        />
      )}

      {lockScreen.body_html !== '' ? <MarkdownContent html={lockScreen.body_html} /> : <p>This space is open to some members only.</p>}

      {lockScreen.ways_in.length > 0 ? (
        <section aria-labelledby="lock-screen-ways-in" className="flex flex-col gap-3">
          <h2 id="lock-screen-ways-in" className="text-lg font-bold">
            Ways in
          </h2>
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
          <span className="min-w-0 break-words">{name}</span>
          <FaArrowUpRightFromSquare aria-hidden="true" className="shrink-0 text-sm" /> <span className="sr-only">(opens in a new tab)</span>
        </a>
      ) : (
        <span className="font-bold break-words">{name}</span>
      )}
      {text !== '' && <p className="text-muted break-words">{text}</p>}
    </li>
  );
}

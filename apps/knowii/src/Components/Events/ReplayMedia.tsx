import type { PageVideo } from '@knowii/common';
import { safeHttpUrl } from '@knowii/common';
import { FaArrowUpRightFromSquare } from 'react-icons/fa6';
import { VideoPlayer } from '@/Components/Video/VideoPlayer';
import { EVENT_WORDS } from './event-words';

/**
 * What a person watches: the click-to-load player of a lesson, or a plain link that opens in a new tab
 */
export function ReplayMedia({ url, video, title }: { url: string | null; video: PageVideo | null; title: string }) {
  if (video !== null) {
    return <VideoPlayer video={video} title={title} />;
  }
  const href = safeHttpUrl(url);
  return href === null ? null : (
    <p>
      <a
        href={href}
        target="_blank"
        rel="noopener noreferrer"
        className="touch-target inline-flex items-center gap-2 font-bold text-secondary-text underline underline-offset-2 hover:no-underline focus-visible:outline-2 focus-visible:outline-primary"
      >
        <FaArrowUpRightFromSquare aria-hidden="true" />
        {EVENT_WORDS.watchReplay} <span className="sr-only">({EVENT_WORDS.opensInNewTab})</span>
      </a>
    </p>
  );
}

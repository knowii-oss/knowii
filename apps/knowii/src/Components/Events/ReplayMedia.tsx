import type { EventReplay } from '@knowii/common';
import { HttpStatus, knowiiApiClient, safeHttpUrl, useTypedPage } from '@knowii/common';
import { FaArrowUpRightFromSquare } from 'react-icons/fa6';
import { FilmPlayer } from '@/Components/Video/FilmPlayer';
import { VideoPlayer } from '@/Components/Video/VideoPlayer';
import { EVENT_WORDS } from './event-words';

export interface ReplayMediaProps {
  /**
   * The community, the space and the event
   */
  ids: readonly [string, string, string];
  /**
   * What the members read, or what the people who run the event read (`team`)
   */
  media: Pick<EventReplay, 'url' | 'video' | 'film'>;
  title: string;
  /**
   * The replay is another one now: the page asks for the event again
   */
  onChanged: () => void;
}

/**
 * What a person watches: the player of a stored film, the click-to-load player of a lesson, or a plain link that opens in a new tab
 */
export function ReplayMedia({ ids, media: { url, video, film }, title, onChanged }: ReplayMediaProps) {
  if (film !== null) {
    return <StoredFilm key={film.url} ids={ids} film={film} title={title} onChanged={onChanged} />;
  }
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

function StoredFilm({
  ids,
  film,
  title,
  onChanged,
}: Pick<ReplayMediaProps, 'ids' | 'title' | 'onChanged'> & { film: NonNullable<EventReplay['film']> }) {
  const account = useTypedPage().props.auth.user?.cuid ?? '';
  // The address of the film names it: the place in another film is another one
  const name = new URL(film.url, window.location.origin).searchParams.get('film') ?? '';
  // A film can end because it was taken back, deleted or closed to this person: the page then shows the replay of now
  const isStillThere = async (): Promise<boolean> => {
    const now = await knowiiApiClient.communities.events.replay.get(...ids);
    const isGone = now.ok
      ? ![now.data.film, now.data.team?.film, now.data.team?.next?.film].some((one) => one?.url === film.url)
      : now.status === HttpStatus.FORBIDDEN || now.status === HttpStatus.NOT_FOUND;
    if (isGone) {
      onChanged();
    }
    return !isGone;
  };
  return <FilmPlayer account={account} film={name} url={film.url} durationMs={film.duration_ms} title={title} onTryAgain={isStillThere} />;
}

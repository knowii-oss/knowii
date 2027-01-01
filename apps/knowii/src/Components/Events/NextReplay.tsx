import { useId, useRef } from 'react';
import type { EventReplay } from '@knowii/common';
import { formatShortStart, toDate } from '@knowii/common';
import { Button, textLinkClasses, useAccountTimeZone } from '@/Components/ui';
import { clock } from '@/Components/Video/film-words';
import { EVENT_WORDS } from './event-words';
import { filmInWords, lastWholeDay, missingInWords, playFilmFrom, sizeInWords } from './replay-film';
import { ReplayMedia } from './ReplayMedia';
import type { PersonInReplay } from './ReplayPeople';
import { ReplayPeople } from './ReplayPeople';

const WORDS = EVENT_WORDS.nextReplay;

type Next = NonNullable<NonNullable<EventReplay['team']>['next']>;
type Act = 'make' | 'stop' | 'publish' | 'delete';

export interface NextReplayProps {
  ids: readonly [string, string, string];
  title: string;
  next: Next;
  isPublished: boolean;
  notYet: string | null;
  busy: string | null;
  onAct: (act: Act, next: Next) => void;
  onAskOut: (person: PersonInReplay) => void;
  onChanged: () => void;
}

/** What goes with the replay of now and is not in the newer one, for the people who decide */
export function onlyInThisReplay(next: Next, zone: string | null): string[] {
  const parts = next.left_out.map((at) => formatShortStart(at, zone));
  return [
    ...(parts.length === 0 ? [] : [WORDS.leftOut(new Intl.ListFormat('en').format(parts))]),
    ...(next.deleted_people === 0 ? [] : [WORDS.deletedPeople(next.deleted_people)]),
  ];
}

const whyNone = (reason: Next['reason']): string =>
  ({ empty: WORDS.failedEmpty, expired: WORDS.failedExpired, taken_out: WORDS.failedTakenOut })[reason as string] ?? WORDS.failedBroken;

/** A newer replay of the event (#1941), under the replay of now. EventReplay asks the questions and sends what the person decides */
export function NextReplay({ ids, title, next, isPublished, notYet, busy, onAct, onAskOut, onChanged }: NextReplayProps) {
  const zone = useAccountTimeZone();
  const block = useRef<HTMLDivElement>(null);
  const name = useId();
  const { state } = next;
  const isReady = state === 'ready';
  const isOnItsWay = state === 'waiting' || state === 'making';
  const until = next.recording_until === null ? null : lastWholeDay(toDate(next.recording_until), zone);
  const missing = missingInWords(next.missing_ms, next.film?.duration_ms ?? null);
  const members = isPublished ? WORDS.membersKeep : WORDS.membersWait;
  const progress = filmInWords({ ...next, is_recorded: false, is_made_again: false, can_try_again: false }, until);
  const offer = state === null ? `${WORDS.offer} ${members}` : isReady ? members : `${whyNone(next.reason)} ${WORDS.stays}`;
  const says = isOnItsWay ? `${progress} ${members}` : offer;
  const button = (act: Act, words: string) => (
    <Button
      variant={act === 'make' || act === 'publish' ? 'primary' : 'secondary'}
      className="h-11 md:h-10"
      loading={busy === `${act}-next`}
      onClick={() => onAct(act, next)}
    >
      {words}
    </Button>
  );
  return (
    <div ref={block} role="group" aria-labelledby={name} className="flex flex-col gap-3 rounded-xl border border-border-strong bg-well p-3">
      {/* There since before the film is asked for: a screen reader says the words that come in it */}
      <p role="status" className="sr-only">
        {isReady ? WORDS.ready : state === 'failed' ? WORDS.failed : null}
      </p>
      <h4 id={name} className="text-sm font-extrabold">
        {state === null ? WORDS.isMissing(next.parts.filter((part) => part.is_new).length) : isOnItsWay ? WORDS.making : WORDS[state]}
      </h4>
      <p className="text-sm">{says}</p>
      {next.film !== null && (
        <div className="flex flex-col gap-2">
          <ReplayMedia ids={ids} media={{ url: null, video: null, film: next.film }} title={WORDS.film(title)} onChanged={onChanged} />
          <p className="text-xs text-muted">{EVENT_WORDS.replayFilm(sizeInWords(next.film))}</p>
          {missing !== null && <p className="text-sm">{missing}</p>}
        </div>
      )}
      {(state === null || isReady) && (
        <div className="text-sm">
          <p>{WORDS.parts}</p>
          <ol className="list-decimal pl-5">
            {next.parts.map(({ started_at: at, from_ms: from, is_new: isNew }) => {
              const day = formatShortStart(at, zone);
              return (
                <li key={toDate(at).getTime()} className="py-0.5">
                  {day}
                  {isNew && ` (${WORDS.isNew})`}
                  {isReady && from === null && `, ${WORDS.nothingOf}`}
                  {isReady && from !== null && (
                    <button
                      type="button"
                      className={`${textLinkClasses} touch-target ml-2 cursor-pointer`}
                      onClick={() => playFilmFrom(Math.floor(from / 1000), block.current ?? undefined)}
                    >
                      {EVENT_WORDS.replayRequests.play(clock(Math.floor(from / 1000)))}
                      <span className="sr-only">: {day}</span>
                    </button>
                  )}
                </li>
              );
            })}
          </ol>
          {onlyInThisReplay(next, zone).map((words) => (
            <p key={words} className="mt-3">
              {words}
            </p>
          ))}
        </div>
      )}
      {isReady && <ReplayPeople people={next.people} inFilm={WORDS.people} onAsk={onAskOut} />}
      {isReady && notYet !== null && <p className="text-sm">{notYet}</p>}
      <div className="flex flex-wrap gap-2">
        {next.can_be_made && button('make', state === null ? WORDS.make : EVENT_WORDS.replayTryAgain)}
        {isReady && notYet === null && button('publish', WORDS.publish)}
        {isReady && button('delete', WORDS.delete)}
        {state !== null && !isReady && button('stop', isOnItsWay ? WORDS.stop : WORDS.keep)}
      </div>
    </div>
  );
}

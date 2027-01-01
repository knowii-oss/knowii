import type { EventReplay } from '@knowii/common';
import { isolate, useTypedPage } from '@knowii/common';
import { Button, Collapsible } from '@/Components/ui';
import { EVENT_WORDS } from './event-words';
import { NAMES_IN_A_LINE, peopleInWords } from './replay-film';

const WORDS = EVENT_WORDS.replayOut;

/**
 * Somebody who is in the film and has an account
 */
export interface PersonInReplay {
  cuid: string;
  name: string;
}

/**
 * Who is in the film (#1941), for the people who run the event: one line, also with 60 people, and a list that opens in place for the person
 * who asked to be taken out.
 */
export function ReplayPeople({
  people,
  inFilm,
  onAsk,
}: {
  people: NonNullable<EventReplay['team']>['people'];
  inFilm?: (names: string) => string;
  onAsk: (person: PersonInReplay) => void;
}) {
  const own = useTypedPage().props.auth.user?.cuid;
  const names = peopleInWords(people, inFilm);
  if (people === null || names === null) {
    return null;
  }
  const known = people.flatMap(({ cuid, name, is_out: isOut }) => (cuid === null || name === null ? [] : [{ cuid, name, isOut }]));
  return (
    <div className="flex flex-col gap-2">
      <p className="text-sm wrap-anywhere">{names}</p>
      {known.length > 0 && (
        <Collapsible
          title={<span className="text-sm">{people.length > NAMES_IN_A_LINE ? WORDS.longList(people.length) : WORDS.list}</span>}
        >
          <ul className="flex max-h-96 flex-col divide-y divide-border overflow-y-auto pr-1">
            {known.map(({ cuid, name, isOut }) => (
              <li key={cuid} className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 py-2">
                <span dir="auto" className="min-w-0 text-sm font-bold wrap-anywhere">
                  {name}
                </span>
                {isOut ? (
                  <span className="text-sm text-muted">{WORDS.isOut}</span>
                ) : cuid === own ? (
                  <span className="text-sm text-muted">{WORDS.you}</span>
                ) : (
                  <Button variant="secondary" size="sm" className="touch-target" onClick={() => onAsk({ cuid, name })}>
                    {WORDS.takeOut}
                    <span className="sr-only">: {isolate(name)}</span>
                  </Button>
                )}
              </li>
            ))}
          </ul>
        </Collapsible>
      )}
    </div>
  );
}

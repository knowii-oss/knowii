import type { ComponentType, ReactNode } from 'react';
import { useEffect, useId, useRef, useState } from 'react';
import { FaHand } from 'react-icons/fa6';
import { Button, cn } from '@/Components/ui';
import type { ConnectedPerson } from './connection';
import type { Aloud } from './room-aloud';
import { SAYS_EVERY_MS, useCalmly } from './room-aloud';
import { TALL } from './Recording';
import { ROOM_WORDS } from './room-words';
import { useFocusStays } from './use-focus-stays';

export type RaisedHand = ConnectedPerson & { hand: number };

/**
 * The raised hands (#1935), in the order of our server: the first one asked first
 */
export const handsOf = (people: readonly ConnectedPerson[]): RaisedHand[] =>
  people.filter((one): one is RaisedHand => one.hand !== null).toSorted((a, b) => a.hand - b.hand);

/**
 * On a picture. The name below it says it in words, and leaves the right side free in a small one
 */
export const HandSign = ({ isSmall }: { isSmall: boolean }) => (
  <span
    aria-hidden="true"
    className={cn(
      'pointer-events-none absolute top-1.5 flex items-center justify-center rounded-full bg-primary text-background forced-colors:border',
      isSmall ? 'right-1.5 size-7 text-sm' : 'left-1.5 size-10 text-xl',
    )}
  >
    <FaHand />
  </span>
);

/**
 * How many hands are up, on a button that leads to the list. Its name says it in words
 */
export const HandCount = ({ count }: { count: number }) => (
  <span
    aria-hidden="true"
    className="ml-1.5 inline-flex items-center gap-1 rounded-md bg-primary px-1.5 text-background forced-colors:border"
  >
    <FaHand /> {count}
  </span>
);

interface RaisedHandsProps {
  hands: readonly RaisedHand[];
  nameOf: (one: ConnectedPerson) => string;
  /**
   * For the people who moderate the session. Null: this person only reads who asked
   */
  onLower: ((one: RaisedHand) => void) | null;
  /**
   * Down to the newest one that is shown here: a hand that comes at the same moment stays up
   */
  onLowerAll: (until: number) => void;
  /**
   * The id of what gets the focus when the last hand goes down under it
   */
  focusAfter: string;
  /**
   * How many names are shown. The others are in the list of the people
   */
  most?: number;
  className?: string;
}

/**
 * Who asked to speak, in their order, with the way to lower a hand
 */
export function RaisedHands({ hands, nameOf, onLower, onLowerAll, focusAfter, most = hands.length, className }: RaisedHandsProps) {
  const title = useId();
  const section = useFocusStays<HTMLElement>(focusAfter);
  const newest = hands.at(-1);
  return (
    <section ref={section} aria-labelledby={title} className={cn('rounded-xl border-2 border-primary p-3 text-left', className)}>
      <h3 id={title} tabIndex={-1} className="flex items-center gap-2 font-extrabold">
        <FaHand aria-hidden="true" /> {ROOM_WORDS.hands(hands.length)}
      </h3>
      <ol className="mt-1 flex flex-col">
        {hands.slice(0, most).map((one, index) => (
          <HandLine key={one.cuid} focusAfter={title}>
            <span className="min-w-20 flex-1 wrap-anywhere">
              {index + 1}. <span dir="auto">{nameOf(one)}</span>
            </span>
            {onLower && (
              <Button
                variant="secondary"
                size="sm"
                className={TALL}
                aria-label={ROOM_WORDS.lowerOf(nameOf(one))}
                onClick={() => onLower(one)}
              >
                {ROOM_WORDS.lower}
              </Button>
            )}
          </HandLine>
        ))}
      </ol>
      {hands.length > most && <p className="text-sm">{ROOM_WORDS.andMore(hands.length - most)}</p>}
      {onLower && newest !== undefined && hands.length > 1 && <LowerAll focusAfter={title} onClick={() => onLowerAll(newest.hand)} />}
    </section>
  );
}

function HandLine({ focusAfter, children }: { focusAfter: string; children: ReactNode }) {
  return (
    <li ref={useFocusStays<HTMLLIElement>(focusAfter)} className="flex min-h-11 flex-wrap items-center gap-2">
      {children}
    </li>
  );
}

/**
 * The hands go down one after the other, and this button goes away with the last but one
 */
const LowerAll = ({ focusAfter, onClick }: { focusAfter: string; onClick: () => void }) => (
  <Button ref={useFocusStays<HTMLButtonElement>(focusAfter)} variant="ghost" size="sm" className={cn(TALL, 'mt-1')} onClick={onClick}>
    {ROOM_WORDS.lowerAll}
  </Button>
);

/**
 * "Ana raised a hand.", as seldom as the number of new messages: the voices of the session come first. The own hand has words of its own, and
 * who asked before this person came is in the list
 */
export function HandsAloud({ hands, nameOf, aloud }: Pick<RaisedHandsProps, 'hands' | 'nameOf'> & { aloud: Aloud }) {
  const newest = hands.at(-1)?.hand ?? 0;
  const [heard, setHeard] = useState(newest);
  const [said, setSaid] = useState('');
  const fresh = hands.filter((one) => !one.isMe && one.hand > heard);
  useCalmly(fresh.length > 0 && aloud !== 'nothing', aloud === 'each' ? 0 : SAYS_EVERY_MS, () => {
    setSaid(ROOM_WORDS.raised(fresh.map(nameOf)));
    setHeard(newest);
  });
  return (
    <p role="status" className="sr-only">
      {/* A new element: the same person can ask two times */}
      <span key={heard}>{aloud === 'nothing' ? '' : said}</span>
    </p>
  );
}

// More than a "yes" or a cough
const SPEAKS_FOR_MS = 5000;
const PAUSE_MS = 3000;
const ASKS_FOR_MS = 20_000;

interface SpokeWithHandProps {
  me: ConnectedPerson | undefined;
  onLower: () => void;
  Banner: ComponentType<{ tone: 'plain' | 'warning'; children: ReactNode; action?: ReactNode }>;
}

/**
 * A person who had the word forgets the hand. The page asks one time for each hand, in the pause after five seconds of speech, and goes on
 * without an answer. It lowers nothing by itself: a person who only says "I cannot hear you" keeps their place in the line
 */
export function SpokeWithHand({ me, onLower, Banner }: SpokeWithHandProps) {
  const hand = me?.hand ?? null;
  const isSpeaking = me?.speaking === true;
  const [asksFor, setAsksFor] = useState<number | null>(null);
  const spoken = useRef({ hand, ms: 0, isAsked: false });
  useEffect(() => {
    if (spoken.current.hand !== hand) {
      spoken.current = { hand, ms: 0, isAsked: false };
    }
    const now = spoken.current;
    if (hand === null || now.isAsked) {
      return undefined;
    }
    if (isSpeaking) {
      const from = Date.now();
      return () => void (now.ms += Date.now() - from);
    }
    const timer = setTimeout(() => {
      if (now.ms < SPEAKS_FOR_MS) {
        // Only a "yes": the ones of a whole session are no speech together
        now.ms = 0;
        return;
      }
      now.isAsked = true;
      setAsksFor(hand);
    }, PAUSE_MS);
    return () => clearTimeout(timer);
  }, [hand, isSpeaking]);
  useEffect(() => {
    if (asksFor === null) {
      return undefined;
    }
    const timer = setTimeout(() => setAsksFor(null), ASKS_FOR_MS);
    return () => clearTimeout(timer);
  }, [asksFor]);
  return hand !== null && asksFor === hand ? <Question onLower={onLower} Banner={Banner} /> : null;
}

function Question({ onLower, Banner }: Omit<SpokeWithHandProps, 'me'>) {
  return (
    <div ref={useFocusStays<HTMLDivElement>('room-title')}>
      <Banner
        tone="plain"
        action={
          <Button size="sm" variant="secondary" className={TALL} onClick={onLower}>
            {ROOM_WORDS.hand(true)}
          </Button>
        }
      >
        {ROOM_WORDS.spokeWithHand}
      </Banner>
    </div>
  );
}

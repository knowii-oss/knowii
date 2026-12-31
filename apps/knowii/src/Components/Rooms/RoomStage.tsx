import type { CSSProperties, ReactNode, RefObject } from 'react';
import { useEffect, useRef, useState } from 'react';
import type { Author } from '@knowii/common';
import { cn } from '@/Components/ui';
import type { ConnectedPerson, RoomConnection } from './connection';
import { PersonPicture } from './PersonPicture';
import { ROOM_WORDS } from './room-words';
import { HandCount, handsOf } from './RoomHands';
import { SharedScreen } from './SharedScreen';
import type { RoomChoices } from './view';
import { PICTURE_GAP, SpeakerChoice, fitOf, shownOf } from './view';

interface Size {
  width: number;
  height: number;
}

function useSize(): [RefObject<HTMLDivElement | null>, Size] {
  const element = useRef<HTMLDivElement>(null);
  const [size, setSize] = useState<Size>({ width: 0, height: 0 });
  useEffect(() => {
    // Also a phone that turns, and a keyboard that opens
    const observer = new ResizeObserver(([entry]) => {
      if (entry) {
        setSize({ width: entry.contentRect.width, height: entry.contentRect.height });
      }
    });
    if (element.current) {
      observer.observe(element.current);
    }
    return () => observer.disconnect();
  }, []);
  return [element, size];
}

export function useSpeaker(people: readonly ConnectedPerson[]): string | null {
  const [choice] = useState(() => new SpeakerChoice());
  const [speaker, setSpeaker] = useState<string | null>(null);
  useEffect(() => {
    // Two seconds of speech change it, also when nothing else happens
    const look = () => setSpeaker(choice.now(people, performance.now()));
    look();
    const timer = setInterval(look, 250);
    return () => clearInterval(timer);
  }, [choice, people]);
  return speaker;
}

// The small pictures: beside the large one on a wide screen, under it on a high one
const BESIDE_WIDTH = 200;
const BESIDE_HEIGHT = 112;
const UNDER_HEIGHT = 92;
const MORE_HEIGHT = 44 + PICTURE_GAP;
// Beside a shared screen: a kept picture is wide enough to read hands and lips
const BESIDE_KEPT = 0.3;
const SCREEN_SHAPE = 16 / 10;

export interface RoomStageProps {
  connection: RoomConnection;
  people: readonly ConnectedPerson[];
  authors: ReadonlyMap<string, Author>;
  choices: RoomChoices;
  isPhone: boolean;
  onPin: (cuid: string | null) => void;
  onShowPeople: () => void;
  /**
   * The own shared screen: a card in its place, with the way out of it
   */
  hasSound: boolean;
  onStopScreen: () => void;
  /**
   * Why the shared screen of somebody else does not come. Null: it comes
   */
  stoppedWords: string | null;
  /**
   * The recording: it stands in the full view of a shared screen too
   */
  mark: ReactNode;
  /**
   * The chat is under the pictures of an upright phone: only what is large shows, and nothing while the keyboard of the phone is open
   */
  isLow?: boolean;
  /**
   * In the card of the own shared screen: what this person must not miss
   */
  aside?: ReactNode;
}

/**
 * The pictures of a live room (#1933, rooms design 6): one view that chooses for the person. `view.ts` says who is large
 */
export function RoomStage({
  connection,
  people,
  authors,
  choices,
  isPhone,
  onPin,
  onShowPeople,
  hasSound,
  onStopScreen,
  stoppedWords,
  mark,
  isLow = false,
  aside,
}: RoomStageProps) {
  const [area, { width, height }] = useSize();
  const speaker = useSpeaker(people);
  const shown = shownOf(people, speaker, choices, isPhone);

  const picture = (cuid: string, size: 'normal' | 'small', style?: CSSProperties, className?: string) => {
    const person = people.find((one) => one.cuid === cuid);
    const isPinned = choices.pinned === cuid;
    return (
      person && (
        <PersonPicture
          key={cuid}
          {...{ connection, person, size, isPinned }}
          author={authors.get(cuid) ?? null}
          onPin={people.length < 2 ? null : () => onPin(isPinned ? null : cuid)}
          {...(style ? { style } : {})}
          {...(className ? { className } : {})}
        />
      )
    );
  };
  // The people whose picture is not here can have a hand up too
  const hidden = handsOf(people).filter(({ cuid }) => cuid !== shown.large && !shown.small.includes(cuid)).length;
  // It opens the list of the people, which names each of them at once
  const more = (className: string) =>
    shown.more > 0 && (
      <button
        type="button"
        onClick={onShowPeople}
        aria-label={`${ROOM_WORDS.andMoreList(shown.more)}${hidden > 0 ? `, ${ROOM_WORDS.hands(hidden)}` : ''}`}
        className={cn('cursor-pointer rounded-xl text-center text-sm font-bold', className)}
      >
        {ROOM_WORDS.andMore(shown.more)}
        {hidden > 0 && <HandCount count={hidden} />}
      </button>
    );

  let content: ReactNode;
  if (isLow && shown.screen !== undefined) {
    content = (
      <SharedScreen
        {...{ connection, hasSound, stoppedWords, mark }}
        key={shown.screen}
        cuid={shown.screen}
        name={authors.get(shown.screen)?.name ?? ROOM_WORDS.someone}
        isMe={people.find((one) => one.cuid === shown.screen)?.isMe === true}
        onStop={onStopScreen}
        style={{ width, height }}
      />
    );
  } else if (isLow && shown.large !== null) {
    const fit = fitOf(width, height, 1);
    content = (
      <ul aria-label={ROOM_WORDS.peopleTitle} className="flex size-full items-center justify-center">
        {picture(shown.large, 'normal', { width: fit.width, height: fit.height })}
      </ul>
    );
  } else if (shown.kind === 'screen' && shown.screen !== undefined) {
    const sharer = shown.screen;
    // At 400 % zoom the faces go under the screen: beside it, they would take more than half of the width
    const isBeside = width > height * 1.15 && width >= 480;
    const isKept = choices.pinned !== null && shown.small[0] === choices.pinned;
    const beside = isKept ? Math.max(BESIDE_WIDTH, Math.min(420, width * BESIDE_KEPT)) : BESIDE_WIDTH;
    const screenSize = isBeside
      ? { width: width - beside - PICTURE_GAP, height }
      : { width, height: Math.min(width / SCREEN_SHAPE, height - UNDER_HEIGHT - PICTURE_GAP) };
    const [first, ...rest] = shown.small;
    const rows = shown.small.length + (shown.more > 0 ? 1 : 0);
    const firstHeight = isKept ? Math.min((beside * 3) / 4, height * 0.6) : BESIDE_HEIGHT;
    const rowHeight = Math.min(BESIDE_HEIGHT, (height - firstHeight - PICTURE_GAP * (rows - 1)) / Math.max(1, rows - 1));
    // Two in a row under a kept picture
    const half = (beside - PICTURE_GAP) / 2;
    const besideKept = isKept ? { width: half, height: Math.min((half * 9) / 16, (height - firstHeight - 2 * PICTURE_GAP) / 2) } : null;
    const restHeight = height - screenSize.height - PICTURE_GAP;
    // A high window has room for faces under the screen: two in a row, or the kept one alone with the others under it
    const under = isKept
      ? { width, height: Math.max(UNDER_HEIGHT, restHeight - (rest.length > 0 ? UNDER_HEIGHT + PICTURE_GAP : 0)) }
      : fitOf(width, restHeight, rows);
    content = (
      <div className={cn('flex size-full items-center gap-[8px]', !isBeside && 'flex-col')}>
        <SharedScreen
          {...{ connection, hasSound, stoppedWords, mark }}
          key={sharer}
          cuid={sharer}
          name={authors.get(sharer)?.name ?? ROOM_WORDS.someone}
          isMe={people.find((one) => one.cuid === sharer)?.isMe === true}
          onStop={onStopScreen}
          aside={aside}
          style={screenSize}
        />
        <ul
          aria-label={ROOM_WORDS.peopleTitle}
          className={cn(
            'flex shrink-0 gap-[8px]',
            isBeside ? (isKept ? 'max-h-full flex-wrap content-center' : 'max-h-full flex-col justify-center') : 'flex-wrap justify-center',
          )}
          style={isBeside ? { width: beside } : { width }}
        >
          {first !== undefined &&
            picture(
              first,
              isKept ? 'normal' : 'small',
              isBeside ? { height: firstHeight, ...(isKept ? { width: beside } : {}) } : { width: under.width, height: under.height },
            )}
          {rest.map((cuid) =>
            picture(
              cuid,
              'small',
              isBeside
                ? (besideKept ?? { height: rowHeight })
                : isKept
                  ? { height: UNDER_HEIGHT, flex: '1 1 0' }
                  : { width: under.width, height: under.height },
            ),
          )}
          {shown.more > 0 && (
            <li
              className="flex"
              style={
                isBeside
                  ? (besideKept ?? { height: rowHeight })
                  : isKept
                    ? { height: UNDER_HEIGHT, flex: '1 1 0' }
                    : { width: under.width, height: under.height }
              }
            >
              {more('grow bg-overlay/10 p-1 hover:bg-overlay/20')}
            </li>
          )}
        </ul>
      </div>
    );
  } else if (shown.large !== null) {
    const isBeside = width > height * 1.15;
    const large = isBeside
      ? fitOf(width - BESIDE_WIDTH - PICTURE_GAP, height, 1)
      : fitOf(width, Math.min(height - UNDER_HEIGHT - PICTURE_GAP, width * 1.25), 1);
    const rows = shown.small.length + (shown.more > 0 ? 1 : 0);
    const rowHeight = Math.min(BESIDE_HEIGHT, (height - PICTURE_GAP * (rows - 1)) / rows);
    content = (
      <ul
        aria-label={ROOM_WORDS.peopleTitle}
        className={cn('flex size-full items-center justify-center gap-[8px]', !isBeside && 'flex-col')}
      >
        {picture(shown.large, 'normal', { width: large.width, height: large.height }, 'shrink-0')}
        <li className={cn('shrink-0', !isBeside && 'w-full')}>
          <ul
            className={cn('grid gap-[8px]', isBeside ? 'content-center' : 'auto-cols-fr grid-flow-col')}
            style={isBeside ? { width: BESIDE_WIDTH, gridAutoRows: rowHeight } : { height: UNDER_HEIGHT }}
          >
            {shown.small.map((cuid) => picture(cuid, 'small'))}
            {shown.more > 0 && <li className="flex">{more('grow bg-overlay/10 p-1 hover:bg-overlay/20')}</li>}
          </ul>
        </li>
      </ul>
    );
  } else {
    const hasMoreInGrid = shown.more > 0 && !isPhone;
    const hasMoreBelow = shown.more > 0 && isPhone;
    const fit = fitOf(width, height - (hasMoreBelow ? MORE_HEIGHT : 0), shown.small.length + (hasMoreInGrid ? 1 : 0));
    const size = { width: fit.width, height: fit.height };
    content = (
      <div className="flex size-full flex-col items-center justify-center gap-[8px]">
        <ul
          aria-label={ROOM_WORDS.peopleTitle}
          className="flex flex-wrap items-center justify-center gap-[8px]"
          style={{ maxWidth: fit.columns * (fit.width + PICTURE_GAP) }}
        >
          {shown.small.map((cuid) => picture(cuid, fit.width < 220 && !isPhone ? 'small' : 'normal', size))}
          {hasMoreInGrid && (
            <li className="flex" style={size}>
              {more('grow bg-overlay/10 p-1 hover:bg-overlay/20')}
            </li>
          )}
        </ul>
        {hasMoreBelow && more('min-h-11 px-4 underline underline-offset-2')}
      </div>
    );
  }
  return (
    <div
      ref={area}
      className={cn(
        'overflow-hidden',
        isLow ? 'h-46 shrink-0 [@media(height<30rem)]:hidden [@media(height>=56rem)]:h-[36dvh]' : 'min-h-56 grow basis-0',
      )}
    >
      {width > 0 && content}
    </div>
  );
}

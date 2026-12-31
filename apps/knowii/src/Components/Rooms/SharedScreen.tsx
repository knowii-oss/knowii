import type { CSSProperties, ReactNode } from 'react';
import { useEffect, useRef, useState } from 'react';
import { Dialog, DialogPanel, DialogTitle } from '@headlessui/react';
import { FaDisplay, FaExpand, FaMagnifyingGlassMinus, FaMagnifyingGlassPlus, FaXmark } from 'react-icons/fa6';
import { Button } from '@/Components/ui';
import type { RoomConnection } from './connection';
import { ROOM_WORDS } from './room-words';
import { useFocusStays } from './use-focus-stays';

function ScreenPicture({
  connection,
  cuid,
  className,
  style,
}: {
  connection: RoomConnection;
  cuid: string;
  className: string;
  style?: CSSProperties;
}) {
  const element = useRef<HTMLVideoElement>(null);
  useEffect(() => (element.current ? connection.show(cuid, 'screen', element.current) : undefined), [connection, cuid]);
  return <video ref={element} autoPlay playsInline muted aria-hidden="true" className={className} style={style} />;
}

export interface SharedScreenProps {
  connection: RoomConnection;
  cuid: string;
  name: string;
  isMe: boolean;
  /**
   * Why its picture does not come. Null: it comes
   */
  stoppedWords: string | null;
  hasSound: boolean;
  onStop: () => void;
  mark: ReactNode;
  aside?: ReactNode;
  style: CSSProperties;
}

/**
 * The shared screen, whole and never cut (R2b, rooms design 6.5). The person who shares sees a card in its place
 */
export function SharedScreen({ connection, cuid, name, isMe, stoppedWords, hasSound, onStop, mark, aside, style }: SharedScreenProps) {
  // A press on "Stop sharing", or the end of the screen, takes the buttons away
  const section = useFocusStays<HTMLElement>('room-title');
  return (
    <section
      ref={section}
      aria-label={isMe ? ROOM_WORDS.youShare : ROOM_WORDS.shares(name)}
      style={style}
      className="relative isolate flex shrink-0 items-center justify-center overflow-hidden rounded-xl bg-well outline-1 -outline-offset-1 outline-border"
    >
      {isMe ? (
        // At 400 % zoom the card is lower than its words: it scrolls, from its first word on
        <div className="flex max-h-full flex-col items-center gap-2 overflow-y-auto p-3 text-center">
          <FaDisplay aria-hidden="true" className="size-8 text-success max-sm:hidden" />
          <p className="font-extrabold sm:text-lg">{ROOM_WORDS.youShare}</p>
          <p className="max-w-md text-sm">
            {ROOM_WORDS.youShareWhat} {hasSound && ROOM_WORDS.youShareSound}
          </p>
          <Button size="sm" className="max-sm:h-11" onClick={onStop}>
            {ROOM_WORDS.share(true)}
          </Button>
          {aside}
        </div>
      ) : stoppedWords !== null ? (
        <div className="flex max-h-full flex-col items-center gap-2 overflow-y-auto p-3 text-center">
          <FaDisplay aria-hidden="true" className="size-8 text-muted max-sm:hidden" />
          <p className="font-extrabold sm:text-lg">{ROOM_WORDS.shares(name)}</p>
          <p className="max-w-md text-sm">{stoppedWords}</p>
        </div>
      ) : (
        <ShownScreen {...{ connection, cuid, name, mark }} />
      )}
    </section>
  );
}

/**
 * The screen of somebody else while it comes. When it stops for the sound, its large view goes with it and does not open again by itself
 */
function ShownScreen({ connection, cuid, name, mark }: Pick<SharedScreenProps, 'connection' | 'cuid' | 'name' | 'mark'>) {
  const [isLarge, setIsLarge] = useState(false);
  const here = useFocusStays<HTMLDivElement>('room-title');
  return (
    <div ref={here} className="contents">
      <ScreenPicture connection={connection} cuid={cuid} className="absolute inset-0 -z-10 size-full object-contain" />
      <p className="absolute bottom-1.5 left-1.5 max-w-[calc(100%-0.75rem)] truncate rounded-md bg-background/85 px-2 py-0.5 text-sm font-bold">
        {ROOM_WORDS.shares(name)}
      </p>
      <button
        type="button"
        onClick={() => setIsLarge(true)}
        aria-label={ROOM_WORDS.enlargeScreen(name)}
        className="absolute top-1.5 right-1.5 flex min-h-11 min-w-11 cursor-pointer items-center justify-center gap-2 rounded-lg bg-background/85 px-3 text-sm font-bold hover:bg-background"
      >
        <FaExpand aria-hidden="true" />
        <span className="max-sm:hidden">{ROOM_WORDS.enlarge}</span>
      </button>
      <LargeScreen {...{ connection, cuid, name, mark }} open={isLarge} onClose={() => setIsLarge(false)} />
    </div>
  );
}

const SIZES = [100, 150, 200, 300] as const;

/**
 * Only the screen, as large as the person wants it. The voices go on: they belong to the connection
 */
function LargeScreen({
  connection,
  cuid,
  name,
  mark,
  open,
  onClose,
}: {
  connection: RoomConnection;
  cuid: string;
  name: string;
  mark: ReactNode;
  open: boolean;
  onClose: () => void;
}) {
  const [step, setStep] = useState(0);
  const size = SIZES[step] ?? 100;
  const control =
    'flex size-11 shrink-0 cursor-pointer items-center justify-center rounded-lg text-lg hover:bg-overlay/15 disabled:cursor-default disabled:opacity-40';
  return (
    <Dialog open={open} onClose={onClose} data-room-view="" className="relative z-50">
      <DialogPanel className="fixed inset-0 flex h-dvh flex-col bg-background text-primary">
        <div className="flex flex-wrap items-center gap-1 px-2 py-1">
          <DialogTitle className="min-w-0 flex-1 truncate text-sm font-bold">{ROOM_WORDS.screenOf(name)}</DialogTitle>
          {mark}
          <button type="button" className={control} aria-label={ROOM_WORDS.smaller} disabled={step === 0} onClick={() => setStep(step - 1)}>
            <FaMagnifyingGlassMinus aria-hidden="true" />
          </button>
          <span role="status" className="w-14 text-center text-sm font-bold">
            {ROOM_WORDS.asLarge(size)}
          </span>
          <button
            type="button"
            className={control}
            aria-label={ROOM_WORDS.larger}
            disabled={step === SIZES.length - 1}
            onClick={() => setStep(step + 1)}
          >
            <FaMagnifyingGlassPlus aria-hidden="true" />
          </button>
          <button type="button" data-autofocus className={control} aria-label={ROOM_WORDS.backToRoom} onClick={onClose}>
            <FaXmark aria-hidden="true" />
          </button>
        </div>
        {/* A finger or the arrow keys move it */}
        <div tabIndex={0} role="group" aria-label={ROOM_WORDS.screenOf(name)} className="min-h-0 grow overflow-auto bg-well">
          <div className="flex min-h-full w-max min-w-full items-center justify-center">
            <ScreenPicture
              connection={connection}
              cuid={cuid}
              className="block h-auto max-w-none"
              // The whole screen first, then a part of it
              style={{ width: `calc(min(100vw, (100dvh - 3.25rem) * 16 / 9) * ${size / 100})` }}
            />
          </div>
        </div>
      </DialogPanel>
    </Dialog>
  );
}

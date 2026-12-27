import type { MouseEvent, ReactNode } from 'react';
import { Link } from '@inertiajs/react';
import type { NavigationSpaceGroup, ProgramStep } from '@knowii/common';
import { HttpStatus } from '@knowii/common';
import { FaArrowRight, FaArrowUpRightFromSquare } from 'react-icons/fa6';
import { buttonClasses, cn, Spinner } from '@/Components/ui';
import { PROGRAM_WORDS } from './program-words';

export const quietLink =
  'touch-target gap-2 rounded text-muted underline-offset-2 hover:text-primary hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary';

/**
 * The name of the space of a step, when the person changes space to get there
 */
export function spaceNameOf(groups: readonly NavigationSpaceGroup[], step: ProgramStep, from: ProgramStep): string | null {
  const cuid = spaceOf(step);
  // A space and a course have their own name as the title, unless the managers wrote another one
  if (cuid === null || cuid === spaceOf(from)) {
    return null;
  }
  const name = groups.flatMap((group) => group.spaces ?? []).find((space) => space.cuid === cuid)?.name ?? null;
  return name === step.title ? null : name;
}

const spaceOf = ({ target }: ProgramStep): string | null =>
  !target || target.type === 'link' ? null : 'space' in target ? (target.space.cuid ?? null) : target.cuid;

/**
 * The one large action: what it does to this step, where it goes, how long that takes and in which other space
 */
export function NextButton({
  label,
  title,
  about,
  isOutside,
  quiet = false,
  href,
  space,
  waits,
  onPress,
  onRefused,
  onOpenOutside,
}: {
  label: string;
  title: string | null;
  about: string;
  isOutside: boolean;
  /**
   * Another button of the page is the main one
   */
  quiet?: boolean;
  href: string;
  space: string | null;
  waits: boolean;
  onPress: (event: MouseEvent, href: string) => void;
  /**
   * The server refuses the next page: it closed while this one was open. Without it, the answer of the server shows
   */
  onRefused?: () => void;
  /**
   * For a web address: it opens in another tab, from the link itself
   */
  onOpenOutside?: () => void;
}) {
  const className = cn(
    buttonClasses(quiet ? { variant: 'secondary' } : {}),
    'h-auto min-h-16 w-full justify-between gap-4 rounded-xl px-5 py-3 text-left whitespace-normal @md:w-auto @md:max-w-xl @md:min-w-96 @md:self-start',
  );
  const words = (end: ReactNode) => (
    <>
      <span className="flex min-w-0 flex-col leading-snug">
        <span className="text-sm">{label}</span>{' '}
        <span dir="auto" className="text-lg leading-snug wrap-break-word">
          {title}
        </span>{' '}
        <span className="text-sm font-normal wrap-break-word">
          {about}
          {space !== null && <>, {PROGRAM_WORDS.inSpace(space)}</>}
          {isOutside && `, ${PROGRAM_WORDS.inNewTab}`}
        </span>
      </span>
      <span className="shrink-0 text-xl">{end}</span>
    </>
  );
  // A press of the middle button is not a click: the browser opens the address in another tab
  if (isOutside) {
    return (
      <a
        href={href}
        target="_blank"
        rel="noopener noreferrer"
        data-next-step=""
        className={className}
        onClick={onOpenOutside}
        onAuxClick={(event) => event.button === 1 && onOpenOutside?.()}
      >
        {words(<FaArrowUpRightFromSquare aria-hidden="true" className="size-4" />)}
      </a>
    );
  }
  return (
    <Link
      href={href}
      rel="next"
      data-next-step=""
      className={className}
      aria-busy={waits || undefined}
      {...(onRefused && {
        onHttpException: ({ status }: { status: number }) => {
          if (status !== HttpStatus.FORBIDDEN && status !== HttpStatus.NOT_FOUND) {
            return undefined;
          }
          onRefused();
          return false;
        },
      })}
      onClick={(event) => onPress(event, href)}
      onAuxClick={(event) => event.button === 1 && onPress(event, href)}
    >
      {words(waits ? <Spinner size="sm" label="Loading" /> : <FaArrowRight aria-hidden="true" />)}
    </Link>
  );
}

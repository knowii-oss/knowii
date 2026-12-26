import { Link } from '@inertiajs/react';
import { PROGRAM_WORDS } from './program-words';

export interface InProgram {
  title: string;
  slug: string;
  /**
   * The number of the page in the whole path. Null for an optional step, and for one that nobody can do now
   */
  step: number | null;
}

/**
 * One quiet line on a page that the person opened from somewhere else: it is a step of a program that they follow (#1866,
 * design 6.3). The link opens the same page with the program beside it
 *
 * @param href This page, with the program in its address
 */
export function InProgramLine({ inProgram, href }: { inProgram: InProgram; href: string }) {
  return (
    <p className="flex flex-wrap gap-x-1 text-sm text-muted">
      {/* A long title is cut, so the line never takes more than two lines */}
      <span className="max-w-full truncate">
        {PROGRAM_WORDS.stepIn(inProgram.step)} <span dir="auto">{inProgram.title}</span>.
      </span>{' '}
      <Link
        href={href}
        // The target is 44 px high, and the line keeps the height of its text
        className="relative rounded text-secondary-text underline underline-offset-2 after:absolute after:-inset-x-1 after:-inset-y-3 after:content-[''] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
      >
        {PROGRAM_WORDS.goOnThere}
      </Link>
    </p>
  );
}

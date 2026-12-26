import { Link } from '@inertiajs/react';
import type { Community, NavigationSpaceGroup, Page } from '@knowii/common';
import { PAGE_URL } from '@knowii/common';
import { FaArrowLeft, FaCheck, FaCircleCheck } from 'react-icons/fa6';
import { Button, cn, useAccountTimeZone } from '@/Components/ui';
import { aboutOf, stepHref, wayOn } from './program-steps';
import { PROGRAM_WORDS } from './program-words';
import { EndAction, EndWords, NextButton, quietLink, spaceNameOf } from './StepEnd';
import type { ProgramBeside } from './use-program-beside';
import { useMarks } from './use-marks';

export interface LessonEndProps {
  community: Pick<Community, 'slug'>;
  spaceGroups: readonly NavigationSpaceGroup[];
  beside: ProgramBeside;
  course: NonNullable<ProgramBeside['course']>;
  /**
   * The lesson of this page is done
   */
  done: boolean;
  /**
   * Marks the lesson. False: it did not work, and the person has the message
   */
  onMark: (done: boolean) => Promise<boolean>;
}

/**
 * The end of a lesson in a course that is one step of the program (#1865, design 6.3): the next lesson of the course, and after
 * the last one the next step. The lessons make the step done: it has no mark of its own
 */
export function LessonEnd({ community, spaceGroups, beside: { program, step }, course, done: stored, onMark }: LessonEndProps) {
  const zone = useAccountTimeZone();
  const { wanted, goingOn, ask, goOn } = useMarks((_lesson, wish) => onMark(wish));
  const { lessons } = course;
  const at = lessons.findIndex((lesson) => lesson.cuid === course.current);
  const { target } = step;
  const lesson = lessons[at];
  if (target?.type !== 'course' || lesson === undefined) {
    return null;
  }
  const done = wanted[lesson.cuid] ?? stored;
  const hrefOf = (other: Page) =>
    route(PAGE_URL, { communitySlug: community.slug, spaceSlug: target.slug, pageSlug: other.slug, program: program.slug });
  const lessonsLeft = lessons.filter((other) => other !== lesson && !course.completed.includes(other.cuid));
  const after = lessons[at + 1];
  const nextLesson = after ?? lessonsLeft[0];
  const way = wayOn(program, step);
  const nextStep = way.next ?? way.left[0];
  const isBack = nextLesson ? after === undefined : way.next === null;
  const previous = lessons[at - 1];
  const marks = goingOn?.marks ?? !done;
  const label = isBack ? (marks ? PROGRAM_WORDS.doneBack : PROGRAM_WORDS.goBack) : marks ? PROGRAM_WORDS.doneNext : PROGRAM_WORDS.nextLabel;
  // Nothing is left to open. The words of the end wait for the answer of the server
  const isAtTheEnd = !nextLesson && !nextStep;
  const isEnded = isAtTheEnd && step.done;

  return (
    <section aria-label={PROGRAM_WORDS.goOn} className="@container mt-4 flex flex-col gap-4 border-t border-border pt-6">
      <div role="status" className="empty:sr-only">
        {isEnded && <EndWords community={community} program={program} />}
      </div>
      {nextLesson && isBack && (
        <p>
          <span className="font-bold">{PROGRAM_WORDS.lastLesson}</span> {PROGRAM_WORDS.lessonsLeft(lessonsLeft.length)}
        </p>
      )}
      {!nextLesson && nextStep && isBack && (
        <p>
          <span className="font-bold">{way.passed.length > 0 ? PROGRAM_WORDS.lastOpenStep : PROGRAM_WORDS.lastStep}</span>{' '}
          {PROGRAM_WORDS.stepsLeft(way.left.length)}
        </p>
      )}
      {nextLesson ? (
        <NextButton
          label={label}
          title={nextLesson.title}
          about={PROGRAM_WORDS.lessonAt(lessons.indexOf(nextLesson) + 1, lessons.length)}
          isOutside={false}
          href={hrefOf(nextLesson)}
          space={null}
          waits={goingOn !== null}
          onPress={(event, href) => goOn(event, href, done ? null : lesson.cuid)}
        />
      ) : (
        nextStep && (
          <NextButton
            label={label}
            title={nextStep.title}
            about={aboutOf(nextStep, { zone })}
            isOutside={nextStep.type === 'link'}
            href={stepHref(community, nextStep, program) ?? ''}
            space={spaceNameOf(spaceGroups, nextStep, step)}
            waits={goingOn !== null}
            onPress={(event, href) => goOn(event, href, done ? null : lesson.cuid)}
            onOpenOutside={() => !done && ask(lesson.cuid, true)}
          />
        )
      )}
      {isEnded && <EndAction community={community} program={program} />}
      {isAtTheEnd && !isEnded && <p className="font-bold">{PROGRAM_WORDS.lastLesson}</p>}
      <div className="flex flex-wrap items-center gap-y-1">
        <div className="mr-6 flex items-center">
          <p role="status" className={cn(done && 'mr-2 flex items-center gap-2 font-bold')}>
            {done && (
              <>
                <FaCircleCheck aria-hidden="true" className="shrink-0 text-success" />
                {PROGRAM_WORDS.isDone(PROGRAM_WORDS.thisLesson(at + 1))}
              </>
            )}
          </p>
          <Button
            variant={done ? 'ghost' : isAtTheEnd ? 'primary' : 'secondary'}
            size={done ? 'sm' : 'md'}
            className="max-md:h-11"
            aria-busy={lesson.cuid in wanted || undefined}
            // The second click of a double click is not an undo
            onClick={(event) => event.detail <= 1 && ask(lesson.cuid, !done)}
          >
            {!done && <FaCheck aria-hidden="true" />}
            {done ? PROGRAM_WORDS.undo : PROGRAM_WORDS.markAsDone}
          </Button>
        </div>
        {previous && (
          <Link href={hrefOf(previous)} rel="prev" className={cn(quietLink, 'min-w-0 md:min-h-10')}>
            <FaArrowLeft aria-hidden="true" className="size-3 shrink-0" />
            <span className="min-w-0 wrap-break-word">
              {PROGRAM_WORDS.previous}
              <span className="sr-only @md:not-sr-only">
                : <span dir="auto">{previous.title}</span>
              </span>
            </span>
          </Link>
        )}
      </div>
    </section>
  );
}

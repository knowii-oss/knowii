import type { MouseEvent } from 'react';
import { Link } from '@inertiajs/react';
import type { ApiResult, Community, NavigationSpaceGroup, Page } from '@knowii/common';
import { PAGE_URL } from '@knowii/common';
import { FaArrowLeft, FaCheck, FaCircleCheck } from 'react-icons/fa6';
import { Button, cn, useAccountTimeZone } from '@/Components/ui';
import { aboutOf, isOver, stepHref, wayOut, withStepDone } from './program-steps';
import { PROGRAM_WORDS } from './program-words';
import { EndAction, EndWords, lastWords, NextButton, onlyLeftWords, Passed, quietLink, QuietNext, spaceNameOf } from './StepEnd';
import type { ProgramBeside } from './use-program-beside';
import { useMarks } from './use-marks';
import { useProgramEnd } from './use-program-end';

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
   * Marks the lesson. The end gives the message when it did not work
   */
  onMark: (done: boolean) => Promise<ApiResult<unknown>>;
  /**
   * What the person still has to do in the quiz of this lesson. Null: nothing, or there is no quiz
   */
  quiz?: keyof typeof PROGRAM_WORDS.quiz | null;
}

/**
 * The end of a lesson in a course that is one step of the program (#1865, design 6.3): the next lesson of the course, and after
 * the last one the next step. The lessons make the step done: it has no mark of its own. The last lesson that is left ends the
 * program as every other last step does, when the page has read the program after it
 */
export function LessonEnd({
  community,
  spaceGroups,
  beside: { program, step, follow },
  course,
  done: stored,
  onMark,
  quiz = null,
}: LessonEndProps) {
  const zone = useAccountTimeZone();
  const { isFinished, isOnlyLeft, settle } = useProgramEnd(program);
  const { lessons } = course;
  const at = lessons.findIndex((lesson) => lesson.cuid === course.current);
  const lessonsLeft = lessons.filter((other, index) => index !== at && !course.completed.includes(other.cuid));
  const { wanted, goingOn, ask, goOn } = useMarks(async (_lesson, wish) => {
    const worked = await follow.markLesson(PROGRAM_WORDS.thisLesson(at + 1), wish, () => onMark(wish));
    // The answer is about the lesson: the last one makes the step done. When it is the last mark, the end has no large way on
    if (worked && wish && lessonsLeft.length === 0) {
      settle(program, withStepDone(program, step));
    }
    return worked;
  });
  const { target } = step;
  const lesson = lessons[at];
  if (target?.type !== 'course' || lesson === undefined) {
    return null;
  }
  const done = wanted[lesson.cuid] ?? stored;
  const hrefOf = (other: Page) =>
    route(PAGE_URL, { communitySlug: community.slug, spaceSlug: target.slug, pageSlug: other.slug, program: program.slug });
  const after = lessons[at + 1];
  const nextLesson = after ?? lessonsLeft[0];
  const way = wayOut(program, step);
  const nextStep = way.goesOn;
  const isBack = nextLesson ? after === undefined : way.next === null;
  const previous = lessons[at - 1];
  // Also after a mark by hand: the quiz stays the first thing to do in this lesson
  const quizWords = quiz === null ? null : PROGRAM_WORDS.quiz[quiz];
  const marksHere = quizWords === null && !done;
  const goLabel = isBack ? PROGRAM_WORDS.goBack : PROGRAM_WORDS.nextLabel;
  const label =
    (goingOn?.marks ?? marksHere)
      ? isBack
        ? PROGRAM_WORDS.doneBack
        : PROGRAM_WORDS.doneNext
      : quizWords === null
        ? goLabel
        : `${quizWords} ${goLabel}`;
  const press = (event: MouseEvent, href: string) => goOn(event, href, marksHere ? lesson.cuid : null);
  // The words of the end wait for the program that the server gives after the last lesson
  const isEnded = isFinished || (!nextLesson && isOver(program, step));
  const isOnlyLesson = !isEnded && isOnlyLeft(step) && lessonsLeft.length === 0;
  // No large way on: it ends here, or this lesson is the only thing that is left
  const isAtTheEnd = isEnded || isOnlyLesson || (!nextLesson && !nextStep);
  const quietNext = nextLesson
    ? { title: nextLesson.title, isOutside: false, href: hrefOf(nextLesson) }
    : way.next && { title: way.next.title, isOutside: way.next.type === 'link', href: stepHref(community, way.next, program) ?? '' };

  return (
    <section aria-label={PROGRAM_WORDS.goOn} className="@container mt-4 flex flex-col gap-4 border-t border-border pt-6">
      <div role="status" className="empty:sr-only">
        {isEnded && <EndWords community={community} program={program} />}
      </div>
      {!isAtTheEnd && nextLesson && isBack && (
        <p>
          <span className="font-bold">{PROGRAM_WORDS.lastLesson}</span> {PROGRAM_WORDS.lessonsLeft(lessonsLeft.length)}
        </p>
      )}
      {!isAtTheEnd && !nextLesson && nextStep && isBack && (
        <p>
          <span className="font-bold">{lastWords(program, way)}</span> {PROGRAM_WORDS.stepsLeft(way.left.length)}
        </p>
      )}
      {isAtTheEnd ? null : nextLesson ? (
        <NextButton
          label={label}
          title={nextLesson.title}
          about={PROGRAM_WORDS.lessonAt(lessons.indexOf(nextLesson) + 1, lessons.length)}
          isOutside={false}
          quiet={quizWords !== null}
          href={hrefOf(nextLesson)}
          space={null}
          waits={goingOn !== null}
          onPress={press}
        />
      ) : (
        nextStep && (
          <NextButton
            label={label}
            title={nextStep.title}
            about={aboutOf(nextStep, { zone })}
            isOutside={nextStep.type === 'link'}
            quiet={quizWords !== null}
            href={stepHref(community, nextStep, program) ?? ''}
            space={spaceNameOf(spaceGroups, nextStep, step)}
            waits={goingOn !== null}
            onPress={press}
            onOpenOutside={() => marksHere && ask(lesson.cuid, true)}
          />
        )
      )}
      {isEnded && <EndAction community={community} program={program} />}
      {isAtTheEnd && !isEnded && !done && (
        <p>
          <span className="font-bold">{quietNext ? onlyLeftWords(program) : PROGRAM_WORDS.lastLesson}</span>
          {quizWords !== null && ` ${quizWords}`}
        </p>
      )}
      {isAtTheEnd && quietNext && <QuietNext {...quietNext} />}
      {(!nextLesson || isOnlyLesson) && !isEnded && <Passed community={community} program={program} steps={way.passed} />}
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
            variant={done ? 'ghost' : isAtTheEnd && !isEnded && quizWords === null ? 'primary' : 'secondary'}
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

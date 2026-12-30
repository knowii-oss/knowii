import type { FormEventHandler, ReactNode, Ref } from 'react';
import { useEffect, useId, useRef, useState } from 'react';
import { FaCircleCheck, FaCircleXmark, FaListCheck, FaRotateRight } from 'react-icons/fa6';
import type { LessonQuiz as LessonQuizData, QuizAttempt, QuizQuestion, QuizResult, QuizReview } from '@knowii/common';
import { HttpStatus, knowiiApiClient, quizOutcome } from '@knowii/common';
import type { BadgeProps } from '@/Components/ui';
import { Badge, Button, Card, CardBody, CardHeader, Checkbox, cn, InputError, MarkdownContent, Radio } from '@/Components/ui';

interface Props {
  communityCuid: string;
  spaceCuid: string;
  pageCuid: string;
  /**
   * The quiz of the lesson as this reader may see it, with their result
   */
  quiz: LessonQuizData;
  /**
   * Members of the community answer; a reader who is not a member only reads the questions
   */
  canAnswer: boolean;
  /**
   * The server graded an attempt: the page updates the progress of the member (a pass marks the lesson as done)
   */
  onAnswered?: (attempt: QuizAttempt) => void;
  /**
   * The server refused the answers: the questions can be other ones now, also when no live message came
   */
  onRefused?: () => void;
  /**
   * The member has answers that are not sent, or has none any more. The page passes a function that stays the same
   */
  onStarted?: (started: boolean) => void;
  /**
   * The lesson has other questions now, or no quiz any more, and the member keeps this one with the answers
   */
  outdated?: 'changed' | 'removed' | null;
  /**
   * The member leaves the old questions and their answers
   */
  onLeaveOutdated?: () => void;
  /**
   * One line under the result: what a passed quiz ended
   */
  afterResult?: ReactNode;
  /**
   * Buttons of the managers of the course, in the header of the card
   */
  actions?: ReactNode;
}

const OUTDATED_WORDS = {
  changed: { note: 'The quiz changed. Your answers are for the old questions.', leave: 'Show the new questions' },
  removed: { note: 'The quiz was removed. Your answers cannot be checked any more.', leave: 'Close the quiz' },
};

const plural = (count: number, noun: string) => `${count} ${noun}${count === 1 ? '' : 's'}`;

/**
 * The quiz of a lesson (#1335, ADR 0038): a form with one group of choices per question. The server grades the
 * answers, and only then the member sees which choices were correct, with the explanations. They can try again at
 * once. Passing marks the lesson as done; the quiz never blocks the next lesson. When the questions change under started
 * answers, the answers stay with a note, and the member chooses when the new questions come.
 */
export function LessonQuiz({
  communityCuid,
  spaceCuid,
  pageCuid,
  quiz: lessonQuiz,
  canAnswer,
  onAnswered,
  onRefused,
  onStarted,
  outdated = null,
  onLeaveOutdated,
  afterResult,
  actions,
}: Props) {
  const headingId = useId();
  const formId = useId();
  const { quiz } = lessonQuiz;
  const [result, setResult] = useState<QuizResult | null>(lessonQuiz.result);
  const [answers, setAnswers] = useState<Record<string, string[]>>({});
  const [retrying, setRetrying] = useState(false);
  const [busy, setBusy] = useState(false);
  // `question`: the one without an answer, which shows the error itself. Without it, the server refused the attempt
  const [error, setError] = useState<{ message: string; question?: string | undefined } | undefined>(undefined);
  // Where the focus goes after the view changes: the button that the member pressed is gone
  const pendingFocus = useRef<'summary' | 'form' | null>(null);
  const summary = useRef<HTMLDivElement>(null);
  const form = useRef<HTMLFormElement>(null);
  const leaveButton = useRef<HTMLButtonElement>(null);
  const outdatedId = useId();
  const started = Object.values(answers).some((chosen) => chosen.length > 0);

  useEffect(() => {
    onStarted?.(started);
    return () => onStarted?.(false);
  }, [started, onStarted]);

  const showResult = result !== null && !retrying;

  // After the view changed (a new result, a new attempt, back to the result)
  useEffect(() => {
    if (pendingFocus.current === 'summary') {
      summary.current?.focus();
    } else if (pendingFocus.current === 'form') {
      form.current?.querySelector<HTMLInputElement>('input:not([disabled])')?.focus();
    }
    pendingFocus.current = null;
  }, [result, retrying]);

  const choose = (question: QuizQuestion, choiceCuid: string, checked: boolean) => {
    setError(undefined);
    setAnswers((current) => {
      const chosen = current[question.cuid] ?? [];
      const next =
        question.kind === 'single' ? [choiceCuid] : checked ? [...chosen, choiceCuid] : chosen.filter((cuid) => cuid !== choiceCuid);
      return { ...current, [question.cuid]: next };
    });
  };

  const submit: FormEventHandler = async (event) => {
    event.preventDefault();
    if (busy) {
      return;
    }
    // The server knows the new questions only: the way on is the button of the note
    if (outdated) {
      leaveButton.current?.focus();
      return;
    }
    const missing = quiz.questions.findIndex((question) => (answers[question.cuid] ?? []).length === 0);
    if (missing !== -1) {
      const question = quiz.questions[missing]?.cuid ?? '';
      setError({ message: `Answer every question: question ${missing + 1} has no answer.`, question });
      form.current?.querySelector<HTMLInputElement>(`[data-question="${question}"] input`)?.focus();
      return;
    }

    // The message goes with the next try, and a new one comes: a screen reader says it again
    setError(undefined);
    setBusy(true);
    const response = await knowiiApiClient.communities.quizzes.attempt(
      communityCuid,
      spaceCuid,
      pageCuid,
      quiz.questions.map((question) => ({ question: question.cuid, choices: answers[question.cuid] ?? [] })),
    );
    setBusy(false);
    if (!response.ok) {
      setError({ message: response.message });
      if (response.status === HttpStatus.BAD_REQUEST || response.status === HttpStatus.NOT_FOUND) {
        onRefused?.();
      }
      return;
    }
    setResult(response.data.result);
    setRetrying(false);
    setAnswers({});
    pendingFocus.current = 'summary';
    onAnswered?.(response.data);
  };

  const tryAgain = () => {
    setError(undefined);
    setRetrying(true);
    pendingFocus.current = 'form';
  };

  // Beside the questions, and beside the last result while answers wait under it
  const outdatedNote = canAnswer && (
    <div className={outdated ? 'flex flex-col items-start gap-3 rounded-lg border border-border-strong bg-well p-4' : 'contents'}>
      {/* In the page before its words, else a screen reader does not say them */}
      <p id={outdatedId} role="status" className={outdated ? 'font-bold' : 'sr-only'}>
        {outdated && OUTDATED_WORDS[outdated].note}
      </p>
      {outdated && (
        <Button ref={leaveButton} variant="secondary" className="touch-target" aria-describedby={outdatedId} onClick={onLeaveOutdated}>
          {OUTDATED_WORDS[outdated].leave}
        </Button>
      )}
    </div>
  );

  return (
    <Card as="section" aria-labelledby={headingId}>
      <CardHeader title={<span id={headingId}>Quiz</span>} icon={<FaListCheck aria-hidden="true" />} actions={actions} />
      <CardBody className="flex flex-col gap-4">
        <p className="text-sm text-muted">
          {plural(quiz.questions.length, 'question')}
          {quiz.pass_mark === 0 ? ' · A self-check: there is no pass mark.' : ` · You need ${quiz.pass_mark}% to pass.`}
          {canAnswer && ' You can try as often as you want.'}
        </p>

        {result !== null && <ResultSummary ref={summary} result={result} passMark={quiz.pass_mark} />}
        {showResult && afterResult}

        {showResult ? (
          <>
            <ol className="flex flex-col gap-4">
              {quiz.questions.map((question, index) => (
                <li key={question.cuid}>
                  <ReviewedQuestion
                    question={question}
                    number={index + 1}
                    review={result.review.find((item) => item.question === question.cuid)}
                  />
                </li>
              ))}
            </ol>
            {started && outdatedNote}
            <div>
              <Button variant="secondary" className="touch-target" onClick={tryAgain}>
                <FaRotateRight aria-hidden="true" />
                Try again
              </Button>
            </div>
          </>
        ) : (
          <form ref={form} onSubmit={(event) => void submit(event)} noValidate className="flex flex-col gap-4">
            <ol className="flex flex-col gap-4">
              {quiz.questions.map((question, index) => {
                const promptId = `${formId}-${question.cuid}`;
                const chosen = answers[question.cuid] ?? [];
                const missing = error?.question === question.cuid;
                const errorId = `${promptId}-error`;
                return (
                  <li key={question.cuid}>
                    <fieldset
                      data-question={question.cuid}
                      aria-labelledby={promptId}
                      data-invalid={missing || undefined}
                      aria-describedby={missing ? errorId : undefined}
                      disabled={!canAnswer}
                      className={cn(
                        'flex min-w-0 flex-col gap-2 rounded-lg border bg-well p-4',
                        missing ? 'border-danger-text' : 'border-border',
                      )}
                    >
                      <div id={promptId}>
                        <p className="text-xs font-extrabold tracking-wide text-muted uppercase">
                          Question {index + 1} of {quiz.questions.length}
                        </p>
                        <MarkdownContent html={question.prompt_html} className="break-words" />
                      </div>
                      {question.kind === 'multiple' && <p className="text-sm text-muted">Choose every correct answer.</p>}
                      {question.choices.map((choice) => (
                        <label
                          key={choice.cuid}
                          className={cn(
                            'flex min-h-11 items-center gap-3 rounded-lg border border-border px-3 py-2',
                            canAnswer ? 'cursor-pointer hover:bg-overlay/10' : 'opacity-80',
                          )}
                        >
                          {question.kind === 'single' ? (
                            <Radio
                              name={promptId}
                              value={choice.cuid}
                              checked={chosen.includes(choice.cuid)}
                              onChange={() => choose(question, choice.cuid, true)}
                            />
                          ) : (
                            <Checkbox
                              value={choice.cuid}
                              checked={chosen.includes(choice.cuid)}
                              onChange={(event) => choose(question, choice.cuid, event.target.checked)}
                            />
                          )}
                          <span dir="auto" className="min-w-0 break-words">
                            {choice.label}
                          </span>
                        </label>
                      ))}
                      <InputError id={errorId} message={missing ? error.message : undefined} />
                    </fieldset>
                  </li>
                );
              })}
            </ol>
            <InputError message={error?.question === undefined ? error?.message : undefined} />
            {outdatedNote}
            {canAnswer ? (
              <div className="flex flex-wrap gap-2">
                {/* A busy button keeps the focus (#1564) */}
                <Button type="submit" className="touch-target" loading={busy}>
                  Check my answers
                </Button>
                {result !== null && (
                  <Button
                    variant="ghost"
                    className="touch-target"
                    onClick={() => {
                      setRetrying(false);
                      pendingFocus.current = 'summary';
                    }}
                  >
                    Back to my last result
                  </Button>
                )}
              </div>
            ) : (
              <p className="text-sm text-muted">Members of the community can answer this quiz.</p>
            )}
          </form>
        )}
      </CardBody>
    </Card>
  );
}

/**
 * The score of the last attempt, in words and not only in color, then the best score and the number of attempts
 */
function ResultSummary({ result, passMark, ref }: { result: QuizResult; passMark: number; ref: Ref<HTMLDivElement> }) {
  const outcome = quizOutcome(passMark, result.last_score);
  return (
    <div
      ref={ref}
      role="status"
      tabIndex={-1}
      className="flex flex-col gap-1 rounded-lg border border-border bg-well p-4 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
    >
      <p className="flex items-center gap-2 font-bold">
        {outcome === 'passed' && <FaCircleCheck aria-hidden="true" className="shrink-0 text-success" />}
        {outcome === 'failed' && <FaCircleXmark aria-hidden="true" className="shrink-0 text-danger-text" />}
        {outcome === 'passed' && `You passed with ${result.last_score}%.`}
        {outcome === 'failed' && `${result.last_score}%: not passed yet. You need ${passMark}%.`}
        {outcome === 'self-check' && `Your score: ${result.last_score}%.`}
      </p>
      <p className="text-sm text-muted">
        Best score: {result.best_score}% · {plural(result.attempts, 'attempt')}
        {outcome === 'failed' && result.passed && ' · You passed this quiz before.'}
      </p>
    </div>
  );
}

/**
 * What the server says about a question and about a choice (#1602)
 */
const RESULT_BADGES = {
  correct: { variant: 'success', icon: <FaCircleCheck />, children: 'Correct' },
  notCorrect: { variant: 'danger', icon: <FaCircleXmark />, children: 'Not correct' },
  correctAnswer: { variant: 'success', icon: <FaCircleCheck />, children: 'Correct answer' },
} satisfies Record<string, BadgeProps>;

/**
 * A question after an attempt: what the member chose, which choices were correct, and the explanation
 */
function ReviewedQuestion({ question, number, review }: { question: QuizQuestion; number: number; review: QuizReview | undefined }) {
  const selected = new Set(review?.selected ?? []);
  const correct = new Set(review?.correct_choices ?? []);
  return (
    <div className="flex flex-col gap-2 rounded-lg border border-border bg-well p-4">
      <p className="flex flex-wrap items-center gap-2">
        <span className="text-xs font-extrabold tracking-wide text-muted uppercase">Question {number}</span>
        <Badge {...(review?.correct ? RESULT_BADGES.correct : RESULT_BADGES.notCorrect)} />
      </p>
      <MarkdownContent html={question.prompt_html} className="break-words" />
      <ul className="flex flex-col gap-2">
        {question.choices.map((choice) => (
          <li
            key={choice.cuid}
            className={cn(
              // The room at the sides does not grow with the text, so a word has its place on a phone with text at 200 %
              'flex flex-wrap items-center gap-x-3 gap-y-1 rounded-lg border px-[12px] py-2',
              correct.has(choice.cuid) ? 'border-success' : 'border-border',
            )}
          >
            <span dir="auto" className="min-w-0 grow break-words">
              {choice.label}
            </span>
            {/* One group: on a phone the two labels go under the choice together */}
            <span className="flex max-w-full flex-wrap items-center gap-x-3 gap-y-1 empty:hidden">
              {selected.has(choice.cuid) && <Badge>Your answer</Badge>}
              {correct.has(choice.cuid) && <Badge {...RESULT_BADGES.correctAnswer} />}
            </span>
          </li>
        ))}
      </ul>
      {review?.explanation_html && (
        <div className="border-l-2 border-border-strong pl-3 text-sm">
          <MarkdownContent html={review.explanation_html} className="break-words" />
        </div>
      )}
    </div>
  );
}

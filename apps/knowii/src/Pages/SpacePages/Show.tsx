import type { MouseEvent } from 'react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import type {
  Community,
  CourseProgress,
  LessonQuiz as LessonQuizData,
  Page,
  PageNeighbour,
  Program,
  QuizResult,
  Space,
  SpaceContentPayload,
  NavigationSpaceGroup,
} from '@knowii/common';
import {
  COMMUNITY_URL,
  knowiiApiClient,
  PAGE_URL,
  SPACE_TYPE_LABELS,
  SPACE_URL,
  useAppData,
  useSocket,
  useTypedPage,
} from '@knowii/common';
import { FaArrowLeft, FaArrowRight, FaCheck, FaCircleCheck, FaListCheck, FaPen } from 'react-icons/fa6';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import CommunityIcon from '@/Components/Communities/CommunityIcon';
import { EndLink, StepEnd } from '@/Components/Programs/StepEnd';
import { isTried, openLeft } from '@/Components/Programs/program-steps';
import { LessonEnd } from '@/Components/Programs/LessonEnd';
import { programCrumb } from '@/Components/Programs/program-crumb';
import type { InProgram } from '@/Components/Programs/InProgramLine';
import { InProgramLine } from '@/Components/Programs/InProgramLine';
import { ProgramOutline } from '@/Components/Programs/ProgramOutline';
import { PROGRAM_WORDS } from '@/Components/Programs/program-words';
import { useProgramBeside } from '@/Components/Programs/use-program-beside';
import { CommunityShell } from '@/Components/Spaces/CommunityShell';
import { readersOf } from '@/Components/Spaces/readers';
import { answersOfReload, leaveGonePage } from '@/Components/Spaces/refused-reload';
import { VideoPlayer } from '@/Components/Video/VideoPlayer';
import { CourseOutline, OUTLINE_COLUMN_QUERY } from '@/Components/SpacePages/CourseOutline';
import { CourseMaterials } from '@/Components/SpacePages/CourseMaterials';
import { FREE_PREVIEW_WORDS } from '@/Components/SpacePages/free-preview-words';
import type { LessonCommentsData } from '@/Components/LessonComments/LessonComments';
import { LessonComments } from '@/Components/LessonComments/LessonComments';
import { LESSON_COMMENTS_WORDS, lessonKind } from '@/Components/LessonComments/lesson-comments-words';
import { LessonMenu } from '@/Components/SpacePages/LessonMenu';
import { LessonQuiz } from '@/Components/SpacePages/LessonQuiz';
import { PageEditor } from '@/Components/SpacePages/PageEditor';
import { QuizEditor } from '@/Components/SpacePages/QuizEditor';
import type { BreadcrumbItem } from '@/Components/ui';
import { Badge, Button, cn, ConfirmDialog, MarkdownContent, RelativeTime, useMediaQuery, sentence } from '@/Components/ui';

interface Props {
  // WARNING: aligned with PageController.php
  community: Community;
  space: Space;
  spaceGroups: NavigationSpaceGroup[];
  page: Page;
  previous: PageNeighbour | null;
  next: PageNeighbour | null;
  position: { current: number; total: number };
  // Course spaces (#1188): the section of the lesson, when the course has sections
  section: string | null;
  // Course spaces (#1592): the outline of the course, the list that the course page shows; null in a page space
  pages: Page[] | null;
  // Lessons (#1304): whether the member marked this lesson as done, and their progress; null for a reader who is not a member
  progress: { done: boolean; course: CourseProgress } | null;
  // Lessons (#1335): the quiz as this reader may see it (managers get the correct choices), with their result; null without a quiz
  quiz: LessonQuizData | null;
  // The comments of the lesson or of the page (#1440); null when the reader has nothing to see there
  comments: LessonCommentsData | null;
  // The program that the reader follows from step to step (#1866), when the address has it; null without one
  program: Program | null;
  // The program that the reader follows and that has this page as a step, when the address has no program
  inProgram: InProgram | null;
  // `canManageFreePreview`: who makes the page a free preview (#1881). `canModerateComments`: who deletes the comments of others
  permissions: { canManagePages: boolean; canManageFreePreview: boolean; canComment: boolean; canModerateComments: boolean };
}

// The props that hold the mark "Free preview" (#1881)
const MARKED_PROPS = ['page', 'pages'];
const NO_PROPS: string[] = [];
// The switch, the quiz and the right to comment change together (#1440)
const COMMENTS_PROPS = ['comments', 'permissions'];
// The questions of a quiz: new questions have new identifiers, and a new pass mark keeps them
const questionsOf = (quiz: LessonQuizData | null) => quiz?.quiz.questions.map((question) => question.cuid).join() ?? null;
// What follows the space beside the space itself. The switch of the comments of the whole space changes with it (#1440)
const MANAGER_TREE_PROPS = [...MARKED_PROPS, ...COMMENTS_PROPS];
// The quiz of a lesson too: a change of it can be a live message that did not come
const LESSON_TREE_PROPS = [...COMMENTS_PROPS, 'quiz'];
const MANAGER_LESSON_TREE_PROPS = [...MANAGER_TREE_PROPS, 'quiz'];

/**
 * A page of a page space (#1179), or a lesson of a course space with its video (#1188): the text, then links to the
 * previous and the next one, so members read them in order. In a course, members mark the lesson as done, and going
 * to the next lesson marks it too (#1304). A lesson can end with a quiz (#1335): passing it marks the lesson as done.
 * The outline of the course (#1592) is a column beside the lesson on a wide screen, and a disclosure under its header on a
 * smaller one. The comments (#1440) come last. For a person who came from a program, the program takes the place of the course
 * and of the space (#1866).
 */
export default function SpacePage(props: Props) {
  const { community, space, page, previous, next, position } = props;
  const { showToast } = useAppData();
  const currentUser = useTypedPage().props.auth.user;
  const isCourse = space.type === 'course';
  const noun = isCourse ? 'Lesson' : 'Page';
  // The page as it was at the press on "Edit". Under the open editor the page follows the other managers, because the mark "Free
  // preview" says who reads the text; the words in the form do not
  const [edited, setEdited] = useState<Page | null>(null);
  // "Edit" again before the page comes with the saved words: the form starts from them, not from the ones of before
  const [saved, setSaved] = useState(page);
  const newest = saved.cuid === page.cuid && new Date(saved.updated_at) > new Date(page.updated_at) ? saved : page;
  const [editingQuiz, setEditingQuiz] = useState(false);
  const [confirmDelete, setConfirmDelete] = useState(false);
  const [progress, setProgress] = useState(props.progress);
  const [progressSource, setProgressSource] = useState(props.progress);
  const [savingProgress, setSavingProgress] = useState(false);
  // The comments that the reader writes in now. When they go off, a member reads no comments of a lesson that has none, and new
  // questions of the quiz close them: the words that are not sent stay on the screen
  const [writingIn, setWritingIn] = useState<LessonCommentsData | null>(null);
  const isQuizFirstAgain = writingIn !== null && props.comments?.state === 'after_quiz';
  const comments = isQuizFirstAgain ? writingIn : (props.comments ?? writingIn);
  // The lesson whose comments the first answer of the reader opens: the focus stays on the result, and a screen reader hears it
  const [openedOn, setOpenedOn] = useState<string | null>(null);
  const addQuizButton = useRef<HTMLButtonElement>(null);
  const editQuizButton = useRef<HTMLButtonElement>(null);
  const quizChanged = useRef(false);
  const quizCard = useRef<HTMLDivElement>(null);
  const title = useRef<HTMLHeadingElement>(null);
  const focusInQuiz = useRef(false);
  // The quiz follows the lesson, unless the reader has started to answer: then the questions and the answers stay
  const [quizStarted, setQuizStarted] = useState(false);
  // The manager saved or deleted the quiz here, and knows of the change: the next quiz shows at once. Answers to the same questions stay
  const [isOwnChange, setIsOwnChange] = useState(false);
  const [followed, setFollowed] = useState({ page: page.cuid, quiz: props.quiz });
  const isQuizOutdated =
    quizStarted && !isOwnChange && followed.page === page.cuid && questionsOf(followed.quiz) !== questionsOf(props.quiz);
  if (!isQuizOutdated && (followed.page !== page.cuid || followed.quiz !== props.quiz)) {
    setFollowed({ page: page.cuid, quiz: props.quiz });
    setIsOwnChange(false);
  }
  const shownQuiz = isQuizOutdated ? followed.quiz : props.quiz;
  // New questions start the quiz again: its card is a new one
  const cardKey = questionsOf(shownQuiz);
  // A saved quiz has another key
  const quizKey = props.quiz ? `${props.quiz.quiz.cuid}:${String(props.quiz.quiz.updated_at)}` : null;
  // The answer of the last attempt on this page, newer than the props
  const [answered, setAnswered] = useState<{ key: string | null; result: QuizResult | null; hadToDo: boolean } | null>(null);
  const quizResult = answered?.key === quizKey ? answered?.result : props.quiz?.result;
  const quizToDo = !props.quiz || quizResult?.passed ? null : quizResult ? 'not passed' : 'not done';

  // After a save or a delete, the button that opened the editor is gone: "Add a quiz" becomes "Edit the quiz" (and
  // back), and a saved quiz gets a new card. The focus goes to the button that replaced it, unless the manager
  // already went somewhere else
  useEffect(() => {
    if (!quizChanged.current) {
      return;
    }
    quizChanged.current = false;
    if (document.activeElement === null || document.activeElement === document.body) {
      (quizKey === null ? addQuizButton : editQuizButton).current?.focus();
    }
  }, [quizKey]);

  // The focus was in a card that is gone: it goes to the new one, else to the title of the lesson, never to nothing
  useEffect(() => {
    if (focusInQuiz.current && (document.activeElement === null || document.activeElement === document.body)) {
      (quizCard.current ?? title.current)?.focus({ preventScroll: true });
    }
    focusInQuiz.current = quizCard.current?.contains(document.activeElement) ?? false;
  }, [cardKey]);

  // New props (another lesson, a reload) replace the progress
  if (progressSource !== props.progress) {
    setProgressSource(props.progress);
    setProgress(props.progress);
  }

  // When the step is the whole course (#1865), its lessons are under it in the outline
  const beside = useProgramBeside(
    community,
    props.program,
    { type: 'page', cuid: page.cuid, course: isCourse ? space.cuid : undefined },
    props.pages && progress
      ? { lessons: props.pages.filter((item) => item.kind !== 'section'), completed: progress.course.completed_lessons, current: page.cuid }
      : undefined,
  );
  const spaceHref = route(SPACE_URL, { communitySlug: community.slug, spaceSlug: space.slug });
  // A reload brings the steps of the program again, when it is beside the page
  const programProp = beside ? ['program'] : [];
  const outlineLayout = useMediaQuery(OUTLINE_COLUMN_QUERY) ? 'column' : 'disclosure';
  const pageHref = (neighbour: PageNeighbour) =>
    route(PAGE_URL, { communitySlug: community.slug, spaceSlug: space.slug, pageSlug: neighbour.slug });

  // Live updates: another manager changed or deleted this page, or moved the pages
  const channel = useMemo(
    () => ({ type: 'space' as const, communityCuid: community.cuid, spaceCuid: space.cuid }),
    [community.cuid, space.cuid],
  );
  useSocket({
    channel,
    // A visitor gets a static page: no connection (#1387)
    enabled: !!currentUser,
    event: ['space.page.created', 'space.page.updated', 'space.page.deleted', 'space.pages.reordered'],
    callback: (event, payload) => {
      const data = payload as SpaceContentPayload;
      // The own delete of the reader leaves the page already: its event does not come back to this page. A refused reload leaves it
      // too: the first one that knows wins (`leaveGonePage`)
      if (event === 'space.page.deleted' && data.page_cuid === page.cuid) {
        leaveGonePage({ href: spaceHref, words: 'This page was deleted', showToast });
        return;
      }
      if (!editingQuiz) {
        router.reload({
          only: [
            'page',
            'previous',
            'next',
            'position',
            'section',
            'pages',
            'progress',
            'quiz',
            'space',
            ...COMMENTS_PROPS,
            ...programProp,
          ],
          ...answersOfReload(community.slug, showToast),
        });
      }
    },
  });

  // The page is gone, and the space loads: the question stays busy
  const [deleted, setDeleted] = useState(false);
  const deletePage = async () => {
    const result = await knowiiApiClient.communities.pages.delete(community.cuid, space.cuid, page.cuid);
    if (!result.ok) {
      return result.message;
    }
    setDeleted(true);
    showToast({ severity: 'success', summary: `${noun} deleted` });
    router.visit(spaceHref, { onFinish: () => setDeleted(false) });
    return undefined;
  };

  // Beside a program, the end of the lesson says why a mark did not work
  const sendDone = async (done: boolean) => {
    setSavingProgress(true);
    const result = done
      ? await knowiiApiClient.communities.pages.complete(community.cuid, space.cuid, page.cuid)
      : await knowiiApiClient.communities.pages.reopen(community.cuid, space.cuid, page.cuid);
    setSavingProgress(false);
    if (result.ok) {
      setProgress({ done, course: result.data });
    }
    return result;
  };
  const setDone = async (done: boolean) => {
    const result = await sendDone(done);
    if (!result.ok) {
      showToast({ severity: 'error', summary: result.message });
    }
  };

  // Going to the next lesson marks this one as done (#1304); a click that opens a new tab only marks it
  const goToNext = (event: MouseEvent, href: string) => {
    if (!progress || progress.done) {
      return;
    }
    if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0) {
      void setDone(true);
      return;
    }
    event.preventDefault();
    void setDone(true).then(() => router.visit(href));
  };

  const breadcrumbItems: BreadcrumbItem[] = [
    {
      label: community.name,
      href: route(COMMUNITY_URL, { communitySlug: community.slug }),
      icon: <CommunityIcon visibility={community.visibility} />,
    },
    beside
      ? programCrumb(community, beside.program)
      : { label: space.name, href: spaceHref, icon: <span aria-hidden="true">{space.emoji || SPACE_TYPE_LABELS[space.type].emoji}</span> },
    { label: page.title },
  ];

  const programOutline = beside && (
    <ProgramOutline community={community} program={beside.program} step={beside.step} layout={outlineLayout} course={beside.course} />
  );
  const outline = !beside && props.pages && (
    <CourseOutline pages={props.pages} currentCuid={page.cuid} progress={progress?.course ?? null} href={pageHref} layout={outlineLayout} />
  );

  const memberTreeProps = isCourse ? LESSON_TREE_PROPS : COMMENTS_PROPS;
  const managerTreeProps = isCourse ? MANAGER_LESSON_TREE_PROPS : MANAGER_TREE_PROPS;

  const pathOutline = programOutline || outline;
  const underHeader = outlineLayout === 'disclosure' ? pathOutline : null;

  return (
    <AppLayout
      browserPageTitle={`${page.title} - ${space.name} - ${community.name}`}
      breadcrumbItems={breadcrumbItems}
      breadcrumbHome={breadcrumbHome()}
      titleInContent
    >
      <CommunityShell
        community={community}
        spaceGroups={props.spaceGroups}
        activeSpaceCuid={space.cuid}
        contentWidth={pathOutline ? 'wide' : 'readable'}
        // The comments, and the mark "Free preview", which the people who manage the pages see. As at a change of the page: not
        // under the open editor of the quiz
        treeProps={editingQuiz ? NO_PROPS : props.permissions.canManagePages ? managerTreeProps : memberTreeProps}
      >
        {/* The outline comes in the lesson or after it in the code too: the keyboard follows what the eye sees. The lesson
            keeps its place, so a window that changes its width keeps the answers of a quiz */}
        <div className={cn('flex', outlineLayout === 'column' ? 'flex-row items-start gap-8' : 'flex-col gap-4')}>
          <div className="readable-width flex min-w-0 flex-col gap-8">
            <article className="flex min-w-0 flex-col gap-4">
              <header className="flex flex-col gap-2">
                <p className="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-muted">
                  {/* For the people who manage the pages: the server gives the mark to them only */}
                  {page.free_preview === true && <Badge variant="info">{FREE_PREVIEW_WORDS.label}</Badge>}
                  <span>
                    {beside ? (
                      beside.course ? (
                        sentence`Lesson of ${space.name}`
                      ) : (
                        PROGRAM_WORDS.aboutStep(beside.step.type, beside.step.minutes)
                      )
                    ) : (
                      <>
                        {noun} {position.current} of {position.total}
                        {props.section ? ` · ${props.section}` : ''}
                        {progress && ` · ${progress.course.completed} of ${progress.course.total} done`}
                      </>
                    )}
                  </span>
                </p>
                <h1
                  ref={title}
                  tabIndex={-1}
                  dir="auto"
                  className="rounded text-2xl leading-7 font-extrabold tracking-tight wrap-anywhere outline-none focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary max-md:order-first sm:text-3xl sm:leading-9"
                >
                  {page.title}
                </h1>
                <p className="text-xs wrap-anywhere text-muted">
                  Updated <RelativeTime date={page.updated_at} />
                  {page.author && (
                    <>
                      {' '}
                      by <span dir="auto">{page.author.name}</span>
                    </>
                  )}
                </p>
                {props.permissions.canManagePages && (
                  <div className="flex flex-wrap gap-2">
                    <Button variant="secondary" size="sm" className="touch-target" onClick={() => setEdited(newest)}>
                      <FaPen aria-hidden="true" />
                      Edit
                    </Button>
                    {isCourse && !props.quiz && (
                      <Button
                        ref={addQuizButton}
                        variant="secondary"
                        size="sm"
                        className="touch-target"
                        onClick={() => setEditingQuiz(true)}
                      >
                        <FaListCheck aria-hidden="true" />
                        Add a quiz
                      </Button>
                    )}
                    <LessonMenu
                      key={page.cuid}
                      community={community}
                      space={space}
                      page={page}
                      canManageFreePreview={props.permissions.canManageFreePreview}
                      onDelete={() => setConfirmDelete(true)}
                      onChanged={() => router.reload({ only: ['page', 'pages', ...COMMENTS_PROPS] })}
                    />
                  </div>
                )}
                {!beside && props.inProgram && (
                  <InProgramLine
                    inProgram={props.inProgram}
                    href={route(PAGE_URL, {
                      communitySlug: community.slug,
                      spaceSlug: space.slug,
                      pageSlug: page.slug,
                      program: props.inProgram.slug,
                    })}
                  />
                )}
              </header>
              {/* The place under the header, for the path that the page is a part of: the title stays the first thing on a
                phone (#1873) */}
              {underHeader}

              {page.video && <VideoPlayer video={page.video} title={page.title} />}

              <MarkdownContent html={page.body_html ?? ''} className="break-words" />

              {/* The files and links of the lesson (#1336): hidden from members while there is none */}
              {isCourse && (
                <CourseMaterials
                  key={page.cuid}
                  communityCuid={community.cuid}
                  spaceCuid={space.cuid}
                  targets={[{ pageCuid: page.cuid }]}
                  canManage={props.permissions.canManagePages}
                />
              )}

              {/* The quiz of the lesson (#1335): a new quiz or new questions start it again */}
              {isCourse && shownQuiz && (
                // "Go to the quiz" of the comments brings the focus here
                <div
                  ref={quizCard}
                  tabIndex={-1}
                  onFocus={() => {
                    focusInQuiz.current = true;
                  }}
                  onBlur={(event) => {
                    // When the window loses the focus, the element stays the active one of the page
                    focusInQuiz.current =
                      event.currentTarget.contains(event.relatedTarget) || event.currentTarget.contains(document.activeElement);
                  }}
                  className="scroll-mt-24 rounded-xl outline-none focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
                >
                  <LessonQuiz
                    key={cardKey}
                    communityCuid={community.cuid}
                    spaceCuid={space.cuid}
                    pageCuid={page.cuid}
                    quiz={shownQuiz}
                    canAnswer={progress !== null || beside !== null}
                    onRefused={() => router.reload({ only: ['quiz', ...COMMENTS_PROPS], ...answersOfReload(community.slug, showToast) })}
                    onStarted={setQuizStarted}
                    outdated={isQuizOutdated ? (props.quiz ? 'changed' : 'removed') : null}
                    onLeaveOutdated={() => {
                      focusInQuiz.current = true;
                      setQuizStarted(false);
                    }}
                    onAnswered={(attempt) => {
                      setAnswered((before) => ({
                        key: quizKey,
                        result: attempt.result,
                        hadToDo: before?.hadToDo === true || (beside !== null && openLeft(beside.program).length > 0),
                      }));
                      beside?.follow.refresh();
                      // The first answer opens the comments (#1440)
                      if (props.comments?.state === 'after_quiz') {
                        setOpenedOn(page.cuid);
                        router.reload({ only: COMMENTS_PROPS });
                      }
                      if (progress) {
                        setProgress({ done: attempt.progress.completed_lessons.includes(page.cuid), course: attempt.progress });
                      }
                    }}
                    // The end of the program is under the answers, out of the window
                    afterResult={
                      beside &&
                      answered?.hadToDo &&
                      quizToDo === null &&
                      !isTried(beside.program) &&
                      openLeft(beside.program).length === 0 && <EndLink program={beside.program} />
                    }
                    actions={
                      props.permissions.canManagePages &&
                      props.quiz && (
                        <Button
                          ref={editQuizButton}
                          variant="secondary"
                          size="sm"
                          className="touch-target"
                          onClick={() => setEditingQuiz(true)}
                        >
                          <FaPen aria-hidden="true" />
                          Edit the quiz
                        </Button>
                      )
                    }
                  />
                </div>
              )}

              {beside?.course ? (
                <LessonEnd
                  community={community}
                  spaceGroups={props.spaceGroups}
                  beside={beside}
                  course={beside.course}
                  done={progress?.done ?? false}
                  quiz={quizToDo}
                  onMark={sendDone}
                />
              ) : (
                beside && <StepEnd community={community} spaceGroups={props.spaceGroups} beside={beside} quiz={quizToDo} />
              )}
              {!beside && progress && (
                // One button that keeps its place and its focus when the lesson changes state (#1304)
                <div className="flex flex-wrap items-center">
                  <p role="status" className={progress.done ? 'mr-3 flex items-center gap-2 font-bold' : ''}>
                    {progress.done && (
                      <>
                        <FaCircleCheck aria-hidden="true" className="text-success" />
                        Lesson done
                      </>
                    )}
                  </p>
                  <Button
                    variant={progress.done ? 'ghost' : 'primary'}
                    size={progress.done ? 'sm' : 'md'}
                    className="touch-target"
                    aria-busy={savingProgress || undefined}
                    onClick={() => {
                      if (!savingProgress) {
                        void setDone(!progress.done);
                      }
                    }}
                  >
                    {!progress.done && <FaCheck aria-hidden="true" />}
                    {progress.done ? 'Mark as not done' : 'Mark as done'}
                  </Button>
                </div>
              )}

              {!beside && (
                <nav
                  aria-label={isCourse ? 'Lessons of the course' : 'Pages of the space'}
                  className="mt-6 grid gap-3 border-t border-border pt-4 @md:grid-cols-2"
                >
                  {previous ? (
                    <Link
                      href={pageHref(previous)}
                      rel="prev"
                      className="touch-target flex flex-col items-start gap-1 rounded-lg border border-border p-3 hover:bg-overlay/10"
                    >
                      <span className="flex items-center gap-1 text-xs text-muted">
                        <FaArrowLeft aria-hidden="true" />
                        Previous
                      </span>
                      <span dir="auto" className="font-bold">
                        {previous.title}
                      </span>
                    </Link>
                  ) : (
                    <span />
                  )}
                  {next && (
                    <Link
                      href={pageHref(next)}
                      onClick={(event) => goToNext(event, pageHref(next))}
                      rel="next"
                      className="touch-target flex flex-col items-end gap-1 rounded-lg border border-border p-3 text-right hover:bg-overlay/10"
                    >
                      <span className="flex items-center gap-1 text-xs text-muted">
                        Next
                        <FaArrowRight aria-hidden="true" />
                      </span>
                      <span dir="auto" className="font-bold">
                        {next.title}
                      </span>
                    </Link>
                  )}
                </nav>
              )}
            </article>
            {/* After the end of the lesson, and after the end of the step in a program (#1440). Open and closed by the quiz are
              two cards: the first answer brings the comments */}
            {/* In the page before its words, else a screen reader does not say them */}
            {comments && (
              <p role="status" className="sr-only">
                {openedOn === page.cuid && props.comments?.state === 'open' ? LESSON_COMMENTS_WORDS.nowOpen(lessonKind(space)) : ''}
              </p>
            )}
            {comments && (
              <LessonComments
                key={`${page.cuid}-${comments.state}`}
                community={community}
                space={space}
                page={page}
                comments={comments}
                hasGradedQuiz={(props.quiz?.quiz.pass_mark ?? 0) > 0}
                onDraft={(hasDraft) => setWritingIn(hasDraft ? { ...comments, off_by: 'lesson' } : null)}
                // The number of "Lesson comments" in the navigation of the team
                onCommented={() => {
                  if (community.lesson_comments_waiting !== undefined) {
                    router.reload({ only: ['community'] });
                  }
                }}
                isQuizFirstAgain={isQuizFirstAgain}
                permissions={props.permissions}
                onGoToQuiz={() => {
                  quizCard.current?.scrollIntoView({ block: 'start' });
                  quizCard.current?.focus({ preventScroll: true });
                }}
                onChanged={() => router.reload({ only: ['page', 'pages', ...COMMENTS_PROPS] })}
              />
            )}
          </div>
          {outlineLayout === 'column' && pathOutline}
        </div>
      </CommunityShell>

      {/* The right can go while the person writes: the form stays with the words until they close it */}
      {(props.permissions.canManagePages || edited !== null) && (
        <PageEditor
          open={edited !== null}
          communityCuid={community.cuid}
          spaceCuid={space.cuid}
          spaceName={space.name}
          // Only the people who manage the pages get the mark "Free preview": without the right, who reads is not known
          readers={
            props.permissions.canManagePages
              ? readersOf(community, space, { free: page.free_preview ? (isCourse ? 'lesson' : 'page') : null })
              : null
          }
          page={edited ?? page}
          mode={isCourse ? 'lesson' : 'page'}
          onClose={() => setEdited(null)}
          onSaved={(now) => {
            setSaved(now);
            router.reload({ only: ['page', 'previous', 'next', 'position', 'section', 'pages', ...programProp] });
          }}
        />
      )}

      {props.permissions.canManagePages && isCourse && (
        <QuizEditor
          open={editingQuiz}
          communityCuid={community.cuid}
          spaceCuid={space.cuid}
          pageCuid={page.cuid}
          quiz={props.quiz?.quiz ?? null}
          onClose={() => setEditingQuiz(false)}
          onChanged={() => {
            quizChanged.current = true;
            setIsOwnChange(true);
            router.reload({ only: ['page', 'pages', 'quiz', ...COMMENTS_PROPS] });
          }}
        />
      )}

      <ConfirmDialog
        open={confirmDelete}
        onClose={() => setConfirmDelete(false)}
        title={sentence`Delete "${page.title}"?`}
        description={
          isCourse
            ? 'The lesson, its materials, its quiz, its comments and the progress of the members in it are deleted.'
            : 'The page and its comments are deleted.'
        }
        cannotBeUndone
        confirmLabel="Delete"
        onConfirm={deletePage}
        busy={deleted}
      />
    </AppLayout>
  );
}

import type { Comment, Community, Page, Pagination, Space } from '@knowii/common';
import { knowiiApiClient, useAppData, useTypedPage } from '@knowii/common';
import { useEffect, useRef, useState } from 'react';
import { FaListCheck } from 'react-icons/fa6';
import { CommentSection } from '@/Components/Comments/CommentSection';
import { readersOf } from '@/Components/Spaces/readers';
import { Button } from '@/Components/ui';
import { LESSON_COMMENTS_WORDS, lessonKind } from './lesson-comments-words';

/**
 * The comments of the lesson as this reader finds them. WARNING: aligned with PageController.php and LessonComments.php
 */
export interface LessonCommentsData {
  // `after_quiz`: the quiz of the lesson gives a grade, and the member did not answer it yet. Only the number comes with it
  state: 'open' | 'after_quiz';
  // Nobody adds a comment: the switch of the space, or the one of this lesson
  off_by: 'space' | 'lesson' | null;
  count: number;
  items: Comment[];
  pagination: Pagination | null;
}

interface LessonCommentsProps {
  community: Community;
  space: Space;
  page: Page;
  comments: LessonCommentsData;
  /**
   * The quiz of the lesson has a pass mark over 0: a member reads the comments after an answer. WARNING: aligned with
   * LessonCommentAccess.php
   */
  hasGradedQuiz: boolean;
  // WARNING: aligned with PageController.php
  permissions: { canManagePages: boolean; canComment: boolean; canModerateComments: boolean };
  onGoToQuiz: () => void;
  /**
   * The quiz comes first again, a manager gave it new questions, and the reader has words that are not sent: they stay
   */
  isQuizFirstAgain?: boolean;
  /**
   * The switch of the lesson changed
   */
  onChanged: () => void;
  /**
   * Whether the reader wrote words that are not sent
   */
  onDraft?: ((hasDraft: boolean) => void) | undefined;
  /**
   * After the reader sent a comment or a reply
   */
  onCommented?: (() => void) | undefined;
}

const TITLE_ID = 'comments-title';

/**
 * The comments of a lesson or a page (#1440, ADR 0097): the section of the posts, the resources and the events, with the two
 * things that only a lesson has, a quiz that comes first and a switch
 */
export function LessonComments({
  community,
  space,
  page,
  comments,
  hasGradedQuiz,
  permissions,
  onGoToQuiz,
  isQuizFirstAgain = false,
  onChanged,
  onDraft,
  onCommented,
}: LessonCommentsProps) {
  const { showToast } = useAppData();
  const user = useTypedPage().props.auth.user;
  const [saving, setSaving] = useState(false);
  const kind = lessonKind(space);
  const { off_by: offBy, count } = comments;

  // The button "Turn the comments on" goes away with the note that holds it: the focus goes to the title
  const turnedOn = useRef(false);
  useEffect(() => {
    if (turnedOn.current && offBy === null) {
      turnedOn.current = false;
      if (document.activeElement === null || document.activeElement === document.body) {
        document.getElementById(TITLE_ID)?.focus();
      }
    }
  }, [offBy]);

  const goToQuiz = (
    <Button variant="secondary" className="touch-target" onClick={onGoToQuiz}>
      {LESSON_COMMENTS_WORDS.goToQuiz}
    </Button>
  );
  const quizFirst = (
    <p className="flex items-start gap-2 text-muted">
      <FaListCheck aria-hidden="true" className="mt-1 shrink-0" />
      {LESSON_COMMENTS_WORDS.afterQuiz}
    </p>
  );
  if (comments.state === 'after_quiz') {
    return (
      <section aria-labelledby={TITLE_ID} className="flex flex-col gap-3 border-t border-border pt-6">
        <h2 id={TITLE_ID} className="text-lg font-extrabold">
          {count === 0 ? 'Comments' : count === 1 ? '1 comment' : `${count} comments`}
        </h2>
        {quizFirst}
        <div>{goToQuiz}</div>
      </section>
    );
  }

  const turnOn = async () => {
    if (saving) {
      return;
    }
    setSaving(true);
    const result = await knowiiApiClient.communities.pages.setCommentsClosed(community.cuid, space.cuid, page.cuid, false);
    setSaving(false);
    if (!result.ok) {
      showToast({ severity: 'error', summary: result.message });
      return;
    }
    turnedOn.current = true;
    onChanged();
  };

  const note = () => {
    if (!permissions.canManagePages) {
      return LESSON_COMMENTS_WORDS.offForMembers(kind);
    }
    return offBy === 'space' ? LESSON_COMMENTS_WORDS.offInSpace(space.name, count) : LESSON_COMMENTS_WORDS.offForTeam(kind, count);
  };

  return (
    <CommentSection
      community={community}
      subject={{ communityCuid: community.cuid, spaceCuid: space.cuid, pageCuid: page.cuid }}
      initialComments={comments.items}
      initialPagination={comments.pagination ?? undefined}
      currentUserCuid={user?.cuid ?? null}
      canComment={permissions.canComment}
      readers={readersOf(community, space, { afterQuiz: hasGradedQuiz })}
      closed={offBy !== null}
      canModerate={permissions.canModerateComments}
      emptyText={LESSON_COMMENTS_WORDS.empty(kind)}
      onDraft={onDraft}
      onCommented={() => onCommented?.()}
      closedNote={
        <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 rounded-lg border border-border bg-well p-3 text-sm">
          {isQuizFirstAgain ? quizFirst : <p>{note()}</p>}
          {isQuizFirstAgain && goToQuiz}
          {!isQuizFirstAgain && permissions.canManagePages && offBy === 'lesson' && (
            <Button variant="secondary" size="sm" className="touch-target" loading={saving} onClick={() => void turnOn()}>
              {LESSON_COMMENTS_WORDS.turnOn}
            </Button>
          )}
        </div>
      }
    />
  );
}

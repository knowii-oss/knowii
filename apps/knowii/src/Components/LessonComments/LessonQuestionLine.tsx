import { useEffect, useRef, useState } from 'react';
import { Link } from '@inertiajs/react';
import type { Community, LessonQuestion } from '@knowii/common';
import { knowiiApiClient, PAGE_URL, useAppData } from '@knowii/common';
import { FaCheck, FaCircleCheck, FaReply } from 'react-icons/fa6';
import { CommentForm } from '@/Components/Comments/CommentForm';
import { GONE_WORDS } from '@/Components/Comments/gone-words';
import { MemberIdentity, UNDER_NAME } from '@/Components/Members/MemberIdentity';
import { commentHash } from '@/Components/Notifications/notification-link';
import { Button, Card, cn, MarkdownContent, RelativeTime, sentence, useFocusAfterRender } from '@/Components/ui';
import { textsOf } from '@/typed-texts';
import type { LineEnd, ListedQuestion } from './lesson-question-list';
import { LESSON_QUESTIONS_WORDS as WORDS, stateOf } from './lesson-questions-words';

export interface LessonQuestionLineProps {
  community: Community;
  /**
   * The person who answers: the words that they did not send stay for them (#1589)
   */
  currentUserCuid: string;
  line: ListedQuestion;
  /**
   * The heading of the line: `h3` under the title of a group
   */
  heading: 'h2' | 'h3';
  /**
   * Say who answered: in the list of every thread
   */
  showsState: boolean;
  /**
   * The person answers, or says "No answer needed": what the server knew before does not count any more
   */
  onAct: () => void;
  onChange: (change: { end: LineEnd | null; question?: LessonQuestion }) => void;
}

/**
 * A thread of the list of the lesson comments (#1440, ADR 0097): the lesson, who asks, their words, "Reply" in its place and "No
 * answer needed". A thread that got its answer stays in its place as one row. A person who writes an answer keeps the form,
 * also when the thread leaves the list in the meantime.
 */
export function LessonQuestionLine({
  community,
  currentUserCuid,
  line,
  heading: Heading,
  showsState,
  onAct,
  onChange,
}: LessonQuestionLineProps) {
  const { showToast } = useAppData();
  const focusAfterRender = useFocusAfterRender();
  const card = useRef<HTMLDivElement>(null);
  const [saving, setSaving] = useState(false);
  const { question, end } = line;
  // The server refused an answer: the comment is gone. In the list of every thread, a line leaves only with its comment
  const [isRefused, setIsRefused] = useState(false);
  const isDeleted = isRefused || (showsState && end === 'gone');
  const { comment, page, space, last_words: lastWords } = question;
  // The same text as the one of the comments under the lesson
  const texts = textsOf(currentUserCuid, {
    communityCuid: community.cuid,
    communitySlug: community.slug,
    cuid: page.cuid,
    spaceCuid: space.cuid,
  });
  // `back`: the page opened with words that were not sent, and the form does not take the focus
  const [replying, setReplying] = useState<'pressed' | 'back' | null>(() =>
    question.can_reply && texts.reply(comment.cuid)?.changed() ? 'back' : null,
  );
  const kept = texts.reply(comment.cuid);
  useEffect(
    () =>
      kept?.subscribe(() => {
        // The refusal of an answer that the person sent before they left the page and came back
        if (question.can_reply && kept.changed()) {
          setReplying((open) => open ?? 'back');
        }
      }),
    [kept, question.can_reply],
  );
  const name = comment.author?.name ?? WORDS.deletedMember;
  const inCard = (query: string) => () => card.current?.querySelector<HTMLElement>(query) ?? null;

  const settle = async (settled: boolean) => {
    if (saving) {
      return;
    }
    setSaving(true);
    onAct();
    const result = settled
      ? await knowiiApiClient.communities.lessonComments.settle(community.cuid, comment.cuid, lastWords?.cuid ?? comment.cuid)
      : await knowiiApiClient.communities.lessonComments.unsettle(community.cuid, comment.cuid);
    setSaving(false);
    if (!result.ok) {
      showToast({ severity: 'error', summary: result.message });
      return;
    }
    const now = result.data;
    if (settled && now.waiting) {
      // A comment came that the person did not see
      showToast({ severity: 'info', summary: WORDS.newWords(name) });
      onChange({ end: null, question: now });
      return;
    }
    onChange({ end: settled ? 'settled' : now.waiting || showsState ? null : 'gone', question: now });
    focusAfterRender(inCard(settled ? '[data-undo]' : now.waiting ? '[data-settle]' : showsState ? '[data-reply]' : '[data-end]'));
  };

  const reply = async (body: string) => {
    onAct();
    const result = await knowiiApiClient.communities.comments.create(
      { communityCuid: community.cuid, spaceCuid: space.cuid, pageCuid: page.cuid },
      { body, parent_cuid: isDeleted ? null : comment.cuid },
      texts.reply(comment.cuid)?.key ?? { value: '' },
    );
    if (!result.ok) {
      setIsRefused(isRefused || result.errors['parent_cuid'] !== undefined);
      return result.errors['body']?.[0] ?? result.message;
    }
    setReplying(null);
    if (isDeleted) {
      showToast({ severity: 'success', summary: 'Comment posted' });
    }
    onChange({ end: isDeleted ? 'gone' : 'answered' });
    focusAfterRender(inCard('[data-end]'));
    return null;
  };

  const place = (
    <div className="flex min-w-0 flex-col text-sm wrap-anywhere md:flex-row md:flex-wrap md:gap-x-2">
      <Heading className="font-bold">
        <Link
          href={`${route(PAGE_URL, { communitySlug: community.slug, spaceSlug: space.slug, pageSlug: page.slug })}#${commentHash(comment.cuid)}`}
          data-question={comment.cuid}
          className="touch-target rounded underline-offset-2 hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
        >
          <span dir="auto">{page.title}</span>
        </Link>
      </Heading>
      <p dir="auto" className="text-muted max-md:-mt-2">
        {space.name}
      </p>
    </div>
  );

  if (end !== null && !replying) {
    return (
      <div ref={card}>
        <Card as="article" className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 p-4">
          <div className="flex min-w-0 flex-col gap-1">
            {place}
            <p
              data-end
              tabIndex={-1}
              className="flex items-center gap-2 rounded text-sm outline-none focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
            >
              <FaCircleCheck aria-hidden="true" className={cn('shrink-0', end === 'gone' ? 'text-muted' : 'text-success')} />
              <span>
                <span className="font-bold">{WORDS.ends[end]}</span> {sentence`Comment by ${name}.`}
              </span>
            </p>
          </div>
          {end === 'settled' && (
            <Button
              data-undo
              variant="ghost"
              size="sm"
              className="touch-target"
              aria-label={WORDS.undoFor(name)}
              loading={saving}
              onClick={() => void settle(false)}
            >
              {WORDS.undo}
            </Button>
          )}
        </Card>
      </div>
    );
  }

  const state = showsState ? stateOf(question) : null;
  return (
    <div ref={card}>
      <Card as="article" className="flex flex-col gap-2 p-4">
        {place}
        <MemberIdentity author={comment.author} communitySlug={community.slug}>
          <RelativeTime date={comment.created_at} />
          {question.replies_count > 0 && WORDS.replies(question.replies_count)}
          {state}
        </MemberIdentity>
        <div className={cn('flex flex-col gap-3', UNDER_NAME)}>
          <MarkdownContent html={comment.body_html} className="text-sm" />
          {lastWords && (
            <div className="flex flex-col gap-1 border-s-2 border-border-strong ps-3 text-sm">
              <p className="text-muted">{WORDS.wroteAgain(name)}</p>
              <MarkdownContent html={lastWords.body_html} className="text-sm" />
            </div>
          )}
          {replying && end !== null && (
            <p role="status" className="text-sm text-muted">
              {WORDS.ends[end]}
            </p>
          )}
          {replying ? (
            <CommentForm
              communityCuid={community.cuid}
              // The list does not know the pass mark of each quiz, and the pass mark decides who reads
              readers={null}
              label={`Reply to ${name}`}
              shownLabel={sentence`Reply to ${name}`}
              submitLabel={isDeleted ? GONE_WORDS.send : WORDS.reply}
              {...(isDeleted && { goneNote: `${GONE_WORDS.answered} ${GONE_WORDS.sendOrCopy}`, canCopy: true })}
              text={texts.reply(comment.cuid) ?? undefined}
              autoFocus={replying === 'pressed'}
              onSubmit={(values) => reply(values.body)}
              onCancel={() => {
                texts.endReply(comment.cuid, texts.reply(comment.cuid));
                setReplying(null);
                focusAfterRender(inCard(end === null ? '[data-reply]' : '[data-end]'));
              }}
            />
          ) : (
            (question.can_reply || question.settled) && (
              <div className="flex flex-wrap items-center gap-2">
                {question.can_reply && (
                  <Button
                    data-reply
                    variant={question.waiting ? 'secondary' : 'ghost'}
                    size="sm"
                    // Without a background, the words start at the edge of the text
                    className={cn('touch-target', !question.waiting && '-ms-3')}
                    aria-label={`Reply to ${name}`}
                    onClick={() => {
                      texts.startReply(comment.cuid, '');
                      setReplying('pressed');
                    }}
                  >
                    <FaReply aria-hidden="true" />
                    {WORDS.reply}
                  </Button>
                )}
                {question.waiting && (
                  <Button
                    data-settle
                    variant="ghost"
                    size="sm"
                    className="touch-target"
                    aria-label={`${WORDS.settle}: ${name}`}
                    loading={saving}
                    onClick={() => void settle(true)}
                  >
                    <FaCheck aria-hidden="true" />
                    {WORDS.settle}
                  </Button>
                )}
                {question.settled && (
                  <Button
                    data-undo
                    variant="ghost"
                    size="sm"
                    className={cn('touch-target', !question.can_reply && '-ms-3')}
                    aria-label={WORDS.undoFor(name)}
                    loading={saving}
                    onClick={() => void settle(false)}
                  >
                    {WORDS.undo}
                  </Button>
                )}
              </div>
            )
          )}
        </div>
      </Card>
    </div>
  );
}

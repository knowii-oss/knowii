import type { ReactNode } from 'react';
import { useRef } from 'react';
import type { Comment, CommentSubject, Community, ReactionSummary } from '@knowii/common';
import { FaLink, FaPen, FaRegFaceSmile, FaReply } from 'react-icons/fa6';
import { ContentMenu } from '@/Components/Content/ContentMenu';
import { MemberIdentity, UNDER_NAME } from '@/Components/Members/MemberIdentity';
import type { ReactionBarHandle } from '@/Components/Reactions/ReactionBar';
import { ReactionBar } from '@/Components/Reactions/ReactionBar';
import { useIsVisitor } from '@/Components/Reader/Reader';
import { RemovalNote } from '@/Components/Reports/RemovalNote';
import { Button, cn, ErrorBoundary, MarkdownContent, RelativeTime } from '@/Components/ui';

export interface CommentItemProps {
  /**
   * The anchor of the comment in the page (`#comment-{cuid}`)
   */
  id: string;
  comment: Comment;
  community: Pick<Community, 'name' | 'slug'>;
  subject: CommentSubject;
  isAuthor: boolean;
  canComment: boolean;
  /**
   * The author, or a moderator who ranks above the author (#1394). For a marker: a moderator
   */
  canDelete: boolean;
  /**
   * The button that closes the thread is beside the menu: the menu leaves it its room
   */
  hasToggle?: boolean;
  /**
   * The form that is in the place of the text while the author edits the comment
   */
  editForm: ReactNode;
  /**
   * The comment is not on the server any more, and the page keeps its place while the member writes about it: nothing to do with it
   */
  isGone?: boolean;
  onReply: () => void;
  onCopyLink: () => void;
  onEdit: () => void;
  onDelete: () => void;
  onReacted: (reactions: ReactionSummary) => void;
}

/**
 * One comment or one reply (#1584): who wrote it and when, with the menu of its actions, then the text, then one row with
 * "Reply" and the reactions. The marker of a deleted comment has no author and no reactions.
 */
export function CommentItem(props: CommentItemProps) {
  const { comment, isAuthor, canComment, editForm, isGone = false } = props;
  const isVisitor = useIsVisitor();
  const reactionBar = useRef<ReactionBarHandle>(null);
  const authorName = comment.author ? comment.author.name : 'Deleted member';
  // The marker of a deleted comment that still has replies of other people (#1344, #1565)
  const isMarker = comment.deleted_at !== null;
  const isEditing = Boolean(editForm);

  const reply = canComment && !isGone && (
    <Button
      size="sm"
      variant="ghost"
      className="-ms-3 max-md:h-11 large-text:-ms-1.5"
      aria-label={isMarker ? 'Reply in the thread of the deleted comment' : `Reply to ${authorName}`}
      data-opens="reply"
      onClick={props.onReply}
    >
      <FaReply aria-hidden="true" className="text-muted" />
      Reply
    </Button>
  );

  return (
    <article
      id={props.id}
      // The target of a link to the comment gets the focus (#1205), and its outline stays until the focus leaves (#1484)
      tabIndex={-1}
      aria-label={isMarker ? 'Deleted comment' : `Comment by ${authorName}`}
      className="group/item -mx-2 flex scroll-mt-24 flex-col rounded-lg px-2 py-1 transition-colors duration-700 outline-none focus:outline-2 focus:outline-solid focus:outline-primary motion-reduce:transition-none data-[highlighted=true]:bg-secondary/10"
    >
      {/* With large text on a phone, the name has the whole line, below the buttons */}
      <div className="flex min-h-11 items-center justify-between gap-2 pb-0.5 large-text:flex-wrap-reverse large-text:justify-end md:min-h-8">
        {isMarker ? (
          <p className={cn('text-sm text-muted italic', UNDER_NAME)}>This comment was deleted.</p>
        ) : (
          <MemberIdentity author={comment.author} communitySlug={props.community.slug} className="large-text:w-full">
            <RelativeTime date={comment.created_at} />
            {comment.edited_at && 'edited'}
          </MemberIdentity>
        )}
        <ContentMenu
          className={cn('max-md:-me-2', props.hasToggle && 'ms-11 md:ms-8')}
          label={isMarker ? 'More actions for the deleted comment' : `More actions for the comment by ${authorName}`}
          actions={[
            !isGone && { label: 'Copy the link', icon: <FaLink />, onSelect: props.onCopyLink },
            // A visitor sees the counts only (#1387)
            !isMarker &&
              !isEditing &&
              !isVisitor &&
              (comment.reactions?.length ?? 0) > 0 && {
                label: 'See who reacted',
                icon: <FaRegFaceSmile />,
                onSelect: () => reactionBar.current?.showWhoReacted(),
              },
            !isMarker && !isEditing && isAuthor && { label: 'Edit', icon: <FaPen />, onSelect: props.onEdit },
          ]}
          report={isMarker ? undefined : { kind: 'comment', cuid: comment.cuid, author: comment.author }}
          onDelete={props.canDelete && !isGone ? props.onDelete : undefined}
        />
      </div>
      <div data-slot="under-name" className={cn('flex flex-col', UNDER_NAME)}>
        {isMarker && comment.removal_case_cuid !== undefined && (
          <RemovalNote communityName={props.community.name} caseCuid={comment.removal_case_cuid} />
        )}
        {/* Before the marker: a comment that is deleted while its author edits it keeps the form, with its words */}
        {isEditing ? (
          editForm
        ) : isMarker ? (
          reply && <div className="flex">{reply}</div>
        ) : (
          <ErrorBoundary variant="block" label={`the comment by ${authorName}`}>
            <MarkdownContent html={comment.body_html} className="text-sm" />
            <ReactionBar
              ref={reactionBar}
              target={{ ...props.subject, commentCuid: comment.cuid }}
              initialReactions={comment.reactions}
              canReact={canComment}
              onChanged={props.onReacted}
              itemLabel={`the comment by ${authorName}`}
            >
              {reply || undefined}
            </ReactionBar>
          </ErrorBoundary>
        )}
      </div>
    </article>
  );
}

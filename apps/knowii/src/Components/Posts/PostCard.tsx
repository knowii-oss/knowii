import { useRef } from 'react';
import { Link } from '@inertiajs/react';
import type { Post, ReactionSummary } from '@knowii/common';
import { FaRegFaceSmile, FaThumbtack } from 'react-icons/fa6';
import { Card, RelativeTime } from '@/Components/ui';
import { MemberIdentity } from '@/Components/Members/MemberIdentity';
import { ContentMenu } from '@/Components/Content/ContentMenu';
import type { ReactionBarHandle } from '@/Components/Reactions/ReactionBar';
import { ReactionBar } from '@/Components/Reactions/ReactionBar';
import { useIsVisitor } from '@/Components/Reader/Reader';

export interface PostCardProps {
  post: Post;
  href: string;
  communityCuid: string;
  communitySlug: string;
  canReact: boolean;
  /**
   * The member reacted, or took a reaction back
   */
  onReacted?: ((reactions: ReactionSummary) => void) | undefined;
}

const countOf = (count: number, one: string, more: string) => `${count} ${count === 1 ? one : more}`;

/**
 * "3 comments · 4 pictures · 1 video". The media only when there are some
 */
function countsOf(post: Post): string {
  return [
    countOf(post.comments_count, 'comment', 'comments'),
    post.images_count > 0 && countOf(post.images_count, 'picture', 'pictures'),
    post.videos_count > 0 && countOf(post.videos_count, 'video', 'videos'),
  ]
    .filter(Boolean)
    .join(' · ');
}

/**
 * A post in the list of a space (#1593): title, author, date, the beginning of the text as plain text, a small picture, the
 * reactions and the counts. A pinned post has the same card, with its marker.
 *
 * Accessibility: the title is the only heading, so the headings of the page are the titles of the posts. The links are the
 * title, then the name of the author for a reader who can open the member page (MemberIdentity).
 * The picture is decorative: the counts say how many pictures and videos the post has.
 */
export function PostCard({ post, href, communityCuid, communitySlug, canReact, onReacted }: PostCardProps) {
  const headingId = `post-${post.cuid}-title`;
  const counts = countsOf(post);
  const isVisitor = useIsVisitor();
  const reactionBar = useRef<ReactionBarHandle>(null);

  return (
    <Card as="article" aria-labelledby={headingId} className="group/item flex flex-col gap-2 p-4">
      <header className="flex flex-col gap-2">
        {post.is_pinned && (
          <p className="flex items-center gap-1 text-xs font-bold text-secondary-text">
            <FaThumbtack aria-hidden="true" />
            Pinned
          </p>
        )}
        <div className="flex items-start justify-between gap-2">
          <h2 dir="auto" id={headingId} className="min-w-0 text-lg font-extrabold wrap-anywhere">
            <Link
              href={href}
              preserveState={true}
              className="rounded hover:underline focus-visible:outline-2 focus-visible:outline-primary"
            >
              {post.title}
            </Link>
          </h2>
          {post.deleted_at === null && (
            <ContentMenu
              className="max-md:-me-2 max-md:-mt-2"
              label={`More actions for ${post.title}`}
              actions={[
                !isVisitor &&
                  (post.reactions?.length ?? 0) > 0 && {
                    label: 'See who reacted',
                    icon: <FaRegFaceSmile />,
                    onSelect: () => reactionBar.current?.showWhoReacted(),
                  },
              ]}
              report={{ kind: 'post', cuid: post.cuid, author: post.author }}
            />
          )}
        </div>
        <MemberIdentity author={post.author} communitySlug={communitySlug}>
          <RelativeTime date={post.created_at} />
          {post.edited_at && 'edited'}
        </MemberIdentity>
      </header>
      {(post.excerpt || post.thumbnail_url) && (
        <div data-slot="post-preview" className="flex items-start gap-3">
          {post.excerpt && (
            <p dir="auto" className="line-clamp-3 min-w-0 grow text-sm wrap-anywhere">
              {post.excerpt}
            </p>
          )}
          {post.thumbnail_url && (
            <img
              src={post.thumbnail_url}
              alt=""
              loading="lazy"
              // The size is fixed, so the list does not move when the picture loads
              className="size-16 shrink-0 rounded-md bg-overlay/10 object-cover sm:h-20 sm:w-30"
            />
          )}
        </div>
      )}
      {/* The reactions come first: the emoji picker opens under its button, and needs the room on its right */}
      <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 max-md:-my-2">
        <ReactionBar
          ref={reactionBar}
          target={{ communityCuid, spaceCuid: post.space_cuid, postCuid: post.cuid }}
          initialReactions={post.reactions}
          canReact={canReact}
          onChanged={onReacted}
          itemLabel={post.title}
        />
        {counts && <p className="text-xs text-muted">{counts}</p>}
      </div>
    </Card>
  );
}

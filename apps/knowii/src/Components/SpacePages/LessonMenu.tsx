import { useRef, useState } from 'react';
import type { Community, CommunityVisibility, Page, Space } from '@knowii/common';
import { HttpStatus, knowiiApiClient, PAGE_URL, useAppData, useFeature } from '@knowii/common';
import { FaComment, FaCommentSlash, FaEllipsis, FaLink, FaLock, FaTrash, FaUnlock } from 'react-icons/fa6';
import { useCopyInviteLink } from '@/Components/InviteLinks/use-copy-invite-link';
import { LESSON_COMMENTS_WORDS, lessonKind } from '@/Components/LessonComments/lesson-comments-words';
import {
  Button,
  buttonClasses,
  cn,
  ConfirmDialog,
  DropdownMenu,
  DropdownMenuItem,
  dropdownMenuItemClasses,
  DropdownMenuSeparator,
} from '@/Components/ui';
import { FREE_PREVIEW_WORDS } from './free-preview-words';

// The communities that have free previews. WARNING: aligned with PagePolicy::canHoldPreviews
const SHARED_COMMUNITIES: readonly CommunityVisibility[] = ['private', 'public'];

/**
 * What the last press changed: the mark "Free preview", or the comments, and whether it is on now
 */
interface Change {
  what: 'free preview' | 'comments';
  on: boolean;
}

interface LessonMenuProps {
  community: Pick<Community, 'cuid' | 'slug' | 'name' | 'visibility'>;
  space: Space;
  page: Page;
  /**
   * A person who manages the spaces and reads this one (`PagePolicy::manageFreePreview`)
   */
  canManageFreePreview: boolean;
  onDelete: () => void;
  /**
   * The mark or the comments changed: the page and the list of the course show it
   */
  onChanged: () => void;
}

/**
 * "More" of a lesson or a page, for the people who manage the pages: the free preview (#1881, design 9.6), the
 * comments (#1440), then the delete. What the last press did stays in a line under the buttons, with "Copy the link" and "Undo", so the next Tab reaches them.
 *
 * Only a space for access groups has free previews: in any other one, every member opens each page already. While the comments
 * of the whole space are off, the entry of the comments is not there: the form of the space turns them on.
 */
export function LessonMenu({ community, space, page, canManageFreePreview, onDelete, onChanged }: LessonMenuProps) {
  const { showToast } = useAppData();
  const hasPrograms = useFeature('programs');
  const copy = useCopyInviteLink();
  const menu = useRef<HTMLSpanElement>(null);
  const [asking, setAsking] = useState(false);
  const [saving, setSaving] = useState(false);
  // What the last press did: null before it
  const [changed, setChanged] = useState<Change | null>(null);
  const kind = lessonKind(space);
  const hasCommentsSwitch = space.comments_enabled === true;
  const areCommentsOn = page.comments_closed !== true;
  // The note under the lesson and another manager change the comments too: the line says what is true now
  const [seenCommentsOn, setSeenCommentsOn] = useState(areCommentsOn);
  if (seenCommentsOn !== areCommentsOn) {
    setSeenCommentsOn(areCommentsOn);
    if (changed?.what === 'comments' && changed.on !== areCommentsOn) {
      setChanged({ what: 'comments', on: areCommentsOn });
    }
  }
  const isFree = page.free_preview === true;
  const canChange = canManageFreePreview && space.visibility === 'groups' && SHARED_COMMUNITIES.includes(community.visibility);

  // The words of a refusal, or nothing
  const writePreview = async (wanted: boolean): Promise<string | undefined> => {
    const result = await knowiiApiClient.communities.pages.setFreePreview(community.cuid, space.cuid, page.cuid, wanted);
    if (!result.ok) {
      // A rule of the free previews has its own text: the limit, or a space that is open to every member now
      return result.status === HttpStatus.UNPROCESSABLE_ENTITY ? result.message : FREE_PREVIEW_WORDS.didNotChange;
    }
    setChanged({ what: 'free preview', on: wanted });
    onChanged();
    return undefined;
  };
  const writeComments = async (wanted: boolean): Promise<string | undefined> => {
    const result = await knowiiApiClient.communities.pages.setCommentsClosed(community.cuid, space.cuid, page.cuid, !wanted);
    if (!result.ok) {
      return LESSON_COMMENTS_WORDS.didNotChange;
    }
    setChanged({ what: 'comments', on: wanted });
    onChanged();
    return undefined;
  };
  const writeNow = async ({ what, on }: Change) => {
    if (saving) {
      return;
    }
    setSaving(true);
    const refusal = await (what === 'comments' ? writeComments(on) : writePreview(on));
    setSaving(false);
    if (refusal !== undefined) {
      showToast({ severity: 'error', summary: refusal });
    }
  };
  const lineOf = ({ what, on }: Change) => {
    if (what === 'comments') {
      return on ? LESSON_COMMENTS_WORDS.on(kind) : LESSON_COMMENTS_WORDS.off(kind);
    }
    return on ? FREE_PREVIEW_WORDS.isFree(kind) : FREE_PREVIEW_WORDS.notFree(kind);
  };
  // Without the program of the address: each member who gets the link opens the lesson
  const copyLink = () => void copy(route(PAGE_URL, { communitySlug: community.slug, spaceSlug: space.slug, pageSlug: page.slug }));

  return (
    <>
      <span ref={menu} className="flex">
        <DropdownMenu
          label={FREE_PREVIEW_WORDS.more(page.title)}
          trigger={
            <>
              <FaEllipsis aria-hidden="true" />
              More
            </>
          }
          triggerClassName={cn(buttonClasses({ variant: 'ghost', size: 'sm' }), 'touch-target rounded-lg')}
        >
          {canChange && (
            <DropdownMenuItem>
              <button
                type="button"
                className={dropdownMenuItemClasses}
                onClick={() => (isFree ? void writeNow({ what: 'free preview', on: false }) : setAsking(true))}
              >
                {isFree ? <FaLock aria-hidden="true" className="text-muted" /> : <FaUnlock aria-hidden="true" className="text-muted" />}
                {isFree ? FREE_PREVIEW_WORDS.takeAway : FREE_PREVIEW_WORDS.make}
              </button>
            </DropdownMenuItem>
          )}
          {isFree && (
            <DropdownMenuItem>
              <button type="button" className={dropdownMenuItemClasses} onClick={copyLink}>
                <FaLink aria-hidden="true" className="text-muted" />
                {FREE_PREVIEW_WORDS.copyLink}
              </button>
            </DropdownMenuItem>
          )}
          {hasCommentsSwitch && (
            <DropdownMenuItem>
              <button
                type="button"
                className={dropdownMenuItemClasses}
                onClick={() => void writeNow({ what: 'comments', on: !areCommentsOn })}
              >
                {areCommentsOn ? (
                  <FaCommentSlash aria-hidden="true" className="text-muted" />
                ) : (
                  <FaComment aria-hidden="true" className="text-muted" />
                )}
                {areCommentsOn ? LESSON_COMMENTS_WORDS.turnOff : LESSON_COMMENTS_WORDS.turnOn}
              </button>
            </DropdownMenuItem>
          )}
          {(canChange || isFree || hasCommentsSwitch) && <DropdownMenuSeparator className="mx-1 my-1 h-px bg-border" />}
          <DropdownMenuItem>
            <button type="button" className={dropdownMenuItemClasses} onClick={onDelete}>
              <FaTrash aria-hidden="true" className="text-muted" />
              Delete
            </button>
          </DropdownMenuItem>
        </DropdownMenu>
      </span>

      {/* A line of its own under the buttons. The region is there before its words, so that a screen reader speaks them */}
      <div className={changed === null ? 'sr-only' : 'flex w-full flex-wrap items-center gap-x-4 text-sm'}>
        <p role="status" className="font-bold">
          {changed !== null && lineOf(changed)}
        </p>
        {changed !== null && (
          // The text of the first button starts at the edge of the page when the line wraps
          <span className="-ml-3 flex flex-wrap items-center">
            {changed.what === 'free preview' && changed.on && (
              <Button variant="ghost" size="sm" className="touch-target" onClick={copyLink}>
                <FaLink aria-hidden="true" />
                {FREE_PREVIEW_WORDS.copyLink}
              </Button>
            )}
            {/* One button that keeps the focus in the two directions */}
            <Button
              variant="ghost"
              size="sm"
              className="touch-target"
              aria-busy={saving || undefined}
              onClick={() => void writeNow({ what: changed.what, on: !changed.on })}
            >
              {FREE_PREVIEW_WORDS.undo}
            </Button>
          </span>
        )}
      </div>

      <ConfirmDialog
        open={asking}
        onClose={() => setAsking(false)}
        // The entry of the menu that opened it is gone
        onAfterClose={() => menu.current?.querySelector('button')?.focus()}
        title={FREE_PREVIEW_WORDS.question(kind)}
        description={
          <>
            {FREE_PREVIEW_WORDS.who(kind, community.name, space.name, hasPrograms)}
            {space.show_locked !== true && <> {FREE_PREVIEW_WORDS.hidden(kind, hasPrograms)}</>}
          </>
        }
        confirmLabel={FREE_PREVIEW_WORDS.confirm}
        confirmVariant="primary"
        onConfirm={async () => {
          const refusal = await writePreview(true);
          if (refusal === undefined) {
            setAsking(false);
          }
          return refusal;
        }}
      />
    </>
  );
}

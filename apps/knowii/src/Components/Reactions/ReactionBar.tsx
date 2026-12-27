import type { ReactNode, Ref } from 'react';
import { useCallback, useImperativeHandle, useMemo, useRef, useState } from 'react';
import type { ReactionSummary, ReactionTarget, WhoReacted } from '@knowii/common';
import { knowiiApiClient, MAX_REACTION_EMOJI_PER_ITEM, QUICK_REACTIONS, reactionEmojiSchema, useAppData } from '@knowii/common';
import { FaRegFaceSmile } from 'react-icons/fa6';
import { LOST_CONNECTION } from '@/Components/LostConnection';
import { useIsVisitor } from '@/Components/Reader/Reader';
import { cn, Dialog, Spinner } from '@/Components/ui';
import type { EmojiPickerCloseReason, EmojiPickerProps } from '@/Components/Emoji/EmojiPicker';
import { EmojiPicker } from '@/Components/Emoji/EmojiPicker';

export interface ReactionBarHandle {
  /**
   * Opens the list of who reacted: "See who reacted" is in the menu of the item (ContentMenu)
   */
  showWhoReacted: () => void;
}

export interface ReactionBarProps {
  ref?: Ref<ReactionBarHandle>;
  target: ReactionTarget;
  /**
   * The summary from the server. Entries without an emoji are ignored.
   */
  initialReactions: { emoji: string; count: number; reacted: boolean }[] | undefined;
  canReact: boolean;
  /**
   * The member changed their reactions: the summary of the server after it. For a page that keeps the item, because the
   * live update of an own change does not come back to its page
   */
  onChanged?: ((reactions: ReactionSummary) => void) | undefined;
  /**
   * Short name of the item for screen readers ("this post", "the comment by Ada")
   */
  itemLabel: string;
  /**
   * What comes first in the row: "Reply"
   */
  children?: ReactNode;
  /**
   * For tests: loads the emoji data of the picker
   */
  loadEmojiData?: EmojiPickerProps['loadData'];
}

const plural = (count: number) => (count === 1 ? '1 reaction' : `${count} reactions`);

function toSummary(input: ReactionBarProps['initialReactions']): ReactionSummary {
  return (input ?? []).flatMap((entry) => {
    const emoji = reactionEmojiSchema.safeParse(entry.emoji);
    return emoji.success ? [{ emoji: emoji.data, count: entry.count, reacted: entry.reacted }] : [];
  });
}

/**
 * The row under a post, a comment or a message (#1584): "Reply", the button that opens the emoji picker (#1204), then one toggle
 * button per emoji in use (aria-pressed). Updates at once, and goes back if the server refuses. The list of who reacted opens
 * from the menu of the item.
 *
 * With a mouse, the quick reactions that nobody used yet show after them while the pointer is on the item (`group/item` on
 * its element). They are a shortcut: the keyboard, a finger and a screen reader find the same ones first in the picker.
 */
export function ReactionBar({ ref, target, initialReactions, canReact, onChanged, itemLabel, children, loadEmojiData }: ReactionBarProps) {
  const { showToast } = useAppData();
  const isVisitor = useIsVisitor();
  const [reactions, setReactions] = useState<ReactionSummary>(() => toSummary(initialReactions));
  // Live updates (#1180): a new summary from the server (the item loaded again) replaces the shown one
  const [source, setSource] = useState(initialReactions);
  if (source !== initialReactions) {
    setSource(initialReactions);
    setReactions(toSummary(initialReactions));
  }
  const [whoReacted, setWhoReacted] = useState<{ open: boolean; data: WhoReacted | null }>({ open: false, data: null });

  const [pickerOpen, setPickerOpen] = useState(false);
  const pickerTrigger = useRef<HTMLButtonElement>(null);
  const quick = QUICK_REACTIONS.filter(({ emoji }) => !reactions.some((reaction) => reaction.emoji === emoji));
  const reacted = useMemo(() => new Set(reactions.filter((reaction) => reaction.reacted).map((reaction) => reaction.emoji)), [reactions]);

  const toggle = async (emoji: string) => {
    const previous = reactions;
    const current = reactions.find((reaction) => reaction.emoji === emoji);
    if (!current && reactions.length >= MAX_REACTION_EMOJI_PER_ITEM) {
      showToast({
        severity: 'warn',
        summary: `This item already has ${MAX_REACTION_EMOJI_PER_ITEM} different reactions. Add yours to one of them.`,
      });
      return;
    }
    // A new emoji comes last, like on the server
    const optimistic: ReactionSummary = current
      ? reactions
          .map((reaction) =>
            reaction.emoji === emoji
              ? { ...reaction, reacted: !reaction.reacted, count: reaction.count + (reaction.reacted ? -1 : 1) }
              : reaction,
          )
          .filter((reaction) => reaction.count > 0)
      : [...reactions, { emoji, count: 1, reacted: true }];
    setReactions(optimistic);

    const result = await knowiiApiClient.communities.reactions.toggle(target, emoji);
    if (result.ok) {
      setReactions(result.data);
      onChanged?.(result.data);
    } else {
      setReactions(previous);
      showToast({ severity: 'error', ...(result.status === 0 ? LOST_CONNECTION : { summary: result.message }) });
    }
  };

  const closePicker = useCallback((reason?: EmojiPickerCloseReason) => {
    setPickerOpen(false);
    // The focus left the picker with Tab or Shift+Tab: it stays where the member put it (#1567)
    if (reason !== 'focus') {
      pickerTrigger.current?.focus();
    }
  }, []);

  const pick = (emoji: string) => {
    closePicker();
    void toggle(emoji);
  };

  const openWhoReacted = async () => {
    setWhoReacted({ open: true, data: null });
    const result = await knowiiApiClient.communities.reactions.whoReacted(target);
    if (result.ok) {
      setWhoReacted({ open: true, data: result.data });
    } else {
      setWhoReacted({ open: false, data: null });
      showToast({ severity: 'error', summary: result.message });
    }
  };

  useImperativeHandle(ref, () => ({ showWhoReacted: () => void openWhoReacted() }));

  if (reactions.length === 0 && !canReact) {
    return children ?? null;
  }

  // A visitor sees the counts only (#1387): no button, no picker, and no list of who reacted
  if (isVisitor) {
    return (
      <ul className="flex flex-wrap items-center gap-1.5" aria-label={`Reactions to ${itemLabel}`}>
        {reactions.map((reaction) => (
          <li
            key={reaction.emoji}
            aria-label={`${reaction.emoji}: ${plural(reaction.count)}`}
            className="flex h-7 items-center gap-1 rounded-full border border-border px-2 text-sm"
          >
            <span aria-hidden="true">{reaction.emoji}</span>
            <span aria-hidden="true">{reaction.count}</span>
          </li>
        ))}
      </ul>
    );
  }

  return (
    <div className="group/reactions flex flex-wrap items-center gap-x-1 max-md:min-h-11">
      {children}
      <div
        role="group"
        aria-label={`Reactions to ${itemLabel}`}
        // Without a button before it, the icon starts where the text starts
        className={cn('flex flex-wrap items-center gap-1.5', !children && canReact && '-ms-2 max-md:-ms-3.5')}
      >
        {canReact && (
          <div className="relative">
            <button
              ref={pickerTrigger}
              type="button"
              aria-label={`Add a reaction to ${itemLabel}`}
              title="Add a reaction"
              aria-haspopup="dialog"
              aria-expanded={pickerOpen}
              onClick={() => (pickerOpen ? closePicker() : setPickerOpen(true))}
              className="flex size-8 cursor-pointer items-center justify-center rounded-lg text-muted hover:bg-overlay/10 hover:text-primary focus-visible:outline-2 focus-visible:outline-primary max-md:size-11"
            >
              <FaRegFaceSmile aria-hidden="true" className="size-4" />
            </button>
            {pickerOpen && (
              <EmojiPicker
                onPick={pick}
                onClose={closePicker}
                opener={pickerTrigger}
                reacted={reacted}
                {...(loadEmojiData ? { loadData: loadEmojiData } : {})}
              />
            )}
          </div>
        )}
        {reactions.map((reaction) => (
          <button
            key={reaction.emoji}
            type="button"
            aria-pressed={reaction.reacted}
            // Screen readers read the name of the emoji
            aria-label={`${reaction.emoji}: ${plural(reaction.count)}${reaction.reacted ? ', including yours' : ''}`}
            disabled={!canReact}
            onClick={() => toggle(reaction.emoji)}
            className={cn(
              'relative flex h-7 cursor-pointer items-center gap-1 rounded-full border px-2 text-sm transition-colors',
              // On a phone, the target is as high as the other ones of the row
              'max-md:before:absolute max-md:before:inset-x-0 max-md:before:-inset-y-[9px] max-md:before:content-[""]',
              'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary disabled:cursor-default',
              reaction.reacted ? 'border-secondary-text bg-secondary/15 font-bold' : 'border-border hover:bg-overlay/10',
            )}
          >
            <span aria-hidden="true">{reaction.emoji}</span>
            <span aria-hidden="true">{reaction.count}</span>
          </button>
        ))}
        {canReact && !pickerOpen && quick.length > 0 && (
          // They take the room that is left on the row, and never a new row: the ones without room are cut
          <span
            aria-hidden="true"
            data-slot="quick-reactions"
            className="hidden h-7 min-w-0 flex-1 flex-wrap overflow-hidden opacity-0 transition-opacity group-hover/item:opacity-100 group-hover/reactions:opacity-100 motion-reduce:transition-none pointer-fine:md:flex"
          >
            {quick.map(({ emoji, name }) => (
              <button
                key={emoji}
                type="button"
                tabIndex={-1}
                title={name}
                // The focus stays where it is: the button goes away with its reaction
                onMouseDown={(event) => event.preventDefault()}
                onClick={() => void toggle(emoji)}
                className="flex size-7 shrink-0 cursor-pointer items-center justify-center rounded-lg text-sm hover:bg-overlay/10"
              >
                {emoji}
              </button>
            ))}
          </span>
        )}
      </div>

      <Dialog open={whoReacted.open} onClose={() => setWhoReacted({ open: false, data: null })} size="sm" title="Reactions" autoFocusClose>
        {whoReacted.data === null ? (
          <Spinner label="Loading the reactions" />
        ) : (
          <ul className="flex flex-col gap-3">
            {whoReacted.data.map((entry) => (
              <li key={entry.emoji}>
                <p className="font-bold">
                  <span className="text-lg">{entry.emoji}</span> ({entry.members.length})
                </p>
                <p className="text-sm wrap-anywhere text-muted">{entry.members.map((member) => member.name).join(', ')}</p>
              </li>
            ))}
          </ul>
        )}
      </Dialog>
    </div>
  );
}

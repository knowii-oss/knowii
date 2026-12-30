import { useEffect, useRef, useState } from 'react';
import type { PlanNotice, Space, SpaceGroup } from '@knowii/common';
import { knowiiApiClient, moveItem, PERSONAL_SPACE_READERS, SPACE_TYPE_LABELS, SPACE_VISIBILITY_LABELS, useAppData } from '@knowii/common';
import { FaArrowDown, FaArrowUp, FaPen, FaPlus, FaTrash } from 'react-icons/fa6';
import {
  Badge,
  Button,
  Card,
  CardBody,
  CardHeader,
  cn,
  ConfirmDialog,
  EmptyState,
  focusTargetClasses,
  neighbourOf,
  useFocusAfterEmptyBox,
  useFocusAfterRemoval,
  sentence,
} from '@/Components/ui';
import type { ConfirmDialogProps } from '@/Components/ui';
import { FIRST_STEPS_WORDS } from '@/Components/Communities/first-steps-words';
import { PlanRefusal } from '@/Components/Communities/PlanRefusal';
import { FirstSpaceDialog } from './FirstSpaceDialog';
import { SpaceDialog } from './SpaceDialog';
import { SpaceGroupDialog } from './SpaceGroupDialog';

export interface SpaceTreeEditorProps {
  communityCuid: string;
  spaceGroups: SpaceGroup[];
  /**
   * Called after each change, to reload the tree from the server
   */
  onChanged: () => void;
  /**
   * The address of the page of a space: the first space opens (#1575), and the toast after the create of another one links to it
   * (#1576)
   */
  spaceHref: (space: Space) => string;
  /**
   * The address of the lock screen editor of a space, for the link of the space form (#1421, design 6.3)
   */
  lockScreenHref?: ((space: Space) => string) | undefined;
  /**
   * A personal community: its spaces are never public
   */
  personalCommunity?: boolean | undefined;
  /**
   * The plan of the community gives no more spaces (#1910): the words stand in place of "Add a space"
   */
  closed?: PlanNotice | undefined;
}

type PendingDeletion = { kind: 'group'; spaceGroup: SpaceGroup } | { kind: 'space'; space: Space };

/**
 * The question before the delete of a space group. A group with spaces keeps them: the words say what to do first.
 */
function groupQuestion(group: SpaceGroup): Pick<ConfirmDialogProps, 'title' | 'description' | 'cannotBeUndone'> {
  const count = (group.spaces ?? []).length;
  const title = sentence`Delete ${group.name}?`;
  if (count > 0) {
    return { title, description: count === 1 ? 'Move or delete its space first.' : `Move or delete its ${count} spaces first.` };
  }
  return { title, description: `The group "${group.name}" is deleted.`, cannotBeUndone: true };
}

function spaceQuestion(space: Space | undefined): Pick<ConfirmDialogProps, 'title' | 'description' | 'cannotBeUndone'> {
  return {
    title: sentence`Delete ${space?.name ?? ''}?`,
    // A replay can be the only copy of a film (#1937)
    description:
      space?.type === 'events' ? 'The space, its events and their replays are deleted.' : 'The space and all its content are deleted.',
    cannotBeUndone: true,
  };
}

/**
 * Lets community admins build the navigation: space groups and spaces, created, edited, moved and deleted.
 * Reordering uses buttons (keyboard and screen reader friendly), not drag and drop.
 */
export function SpaceTreeEditor({
  communityCuid,
  spaceGroups,
  onChanged,
  spaceHref,
  lockScreenHref,
  personalCommunity,
  closed,
}: SpaceTreeEditorProps) {
  const { showToast } = useAppData();
  const [groupDialog, setGroupDialog] = useState<{ open: boolean; spaceGroup?: SpaceGroup | undefined }>({ open: false });
  const [spaceDialog, setSpaceDialog] = useState<{ open: boolean; space?: Space | undefined; spaceGroupCuid?: string | undefined }>({
    open: false,
  });
  const [addsFirstSpace, setAddsFirstSpace] = useState(false);
  const [pendingDeletion, setPendingDeletion] = useState<PendingDeletion | null>(null);
  const [busy, setBusy] = useState(false);
  // The move button to focus again after the tree reloads: React moves its DOM node, and the browser drops the focus
  const movedButton = useRef<string | null>(null);
  const container = useRef<HTMLElement>(null);
  const focus = useFocusAfterRemoval(() => document.getElementById('space-tree-title'));
  useFocusAfterEmptyBox(container, spaceGroups.length === 0);
  // Another manager took the last space of the plan while the focus was on "Add a space", or gave one back while it was on the notice
  useFocusAfterEmptyBox(container, closed === undefined);
  useFocusAfterEmptyBox(container, closed !== undefined);

  useEffect(() => {
    if (movedButton.current !== null) {
      container.current?.querySelector<HTMLButtonElement>(`[data-move="${movedButton.current}"]`)?.focus();
      movedButton.current = null;
    }
  }, [spaceGroups]);

  const run = async (operation: () => Promise<{ ok: boolean; message: string }>, success: string, moved?: string) => {
    setBusy(true);
    const result = await operation();
    setBusy(false);
    if (result.ok) {
      showToast({ severity: 'success', summary: success });
      if (moved !== undefined) {
        movedButton.current = moved;
      }
      onChanged();
    } else {
      showToast({ severity: 'error', summary: result.message });
    }
    return result.ok;
  };

  // The move buttons stay enabled (aria-disabled, #1564): nothing happens at the ends of a list, and while a change runs
  const canMove = (index: number, direction: -1 | 1, count: number) => !busy && index + direction >= 0 && index + direction < count;

  const moveGroup = (group: SpaceGroup, index: number, direction: -1 | 1) => {
    if (!canMove(index, direction, spaceGroups.length)) {
      return;
    }
    void run(
      () =>
        knowiiApiClient.communities.spaceGroups.reorder(
          communityCuid,
          moveItem(spaceGroups, index, direction).map((item) => item.cuid),
        ),
      'Space groups reordered',
      `group:${group.cuid}:${direction}`,
    );
  };

  const moveSpace = (group: SpaceGroup, space: Space, index: number, direction: -1 | 1) => {
    const spaces = group.spaces ?? [];
    if (!canMove(index, direction, spaces.length)) {
      return;
    }
    void run(
      () =>
        knowiiApiClient.communities.spaces.reorder(
          communityCuid,
          group.cuid,
          moveItem(spaces, index, direction).map((item) => item.cuid),
        ),
      'Spaces reordered',
      `space:${space.cuid}:${direction}`,
    );
  };

  const confirmDeletion = async () => {
    if (!pendingDeletion) {
      return undefined;
    }
    const isGroup = pendingDeletion.kind === 'group';
    const result = isGroup
      ? await knowiiApiClient.communities.spaceGroups.delete(communityCuid, pendingDeletion.spaceGroup.cuid)
      : await knowiiApiClient.communities.spaces.delete(communityCuid, pendingDeletion.space.cuid);
    if (!result.ok) {
      return result.message;
    }
    showToast({ severity: 'success', summary: isGroup ? 'Space group deleted' : 'Space deleted' });
    if (pendingDeletion.kind === 'group') {
      focus.removed(
        neighbourOf(
          spaceGroups.map((group) => group.cuid),
          pendingDeletion.spaceGroup.cuid,
        ),
      );
    } else {
      // The last space of a group: the group gets the focus
      const group = spaceGroups.find((item) => item.spaces?.some((space) => space.cuid === pendingDeletion.space.cuid));
      const cuids = (group?.spaces ?? []).map((space) => space.cuid);
      focus.removed(neighbourOf(cuids, pendingDeletion.space.cuid) ?? group?.cuid);
    }
    setPendingDeletion(null);
    onChanged();
    return undefined;
  };

  // A group with spaces cannot be deleted: the server refuses it, and the dialog says it before
  const blockedBySpaces = pendingDeletion?.kind === 'group' && (pendingDeletion.spaceGroup.spaces ?? []).length > 0;

  return (
    <section
      ref={container}
      aria-labelledby="space-tree-title"
      tabIndex={-1}
      // For the dialog of the first space only: the others have `focus` for the row that goes away
      {...(spaceGroups.length === 0 && { 'data-focus-place': '' })}
      className={cn('flex flex-col gap-4', focusTargetClasses)}
    >
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 id="space-tree-title" tabIndex={-1} className={cn('text-xl font-extrabold', focusTargetClasses)}>
            Spaces
          </h2>
          <p className="text-sm text-muted">Space groups and spaces, in the order of the navigation.</p>
        </div>
        {/* The first space brings its group (#1575): groups are for a community that has several spaces */}
        {spaceGroups.length > 0 && (
          <Button wraps onClick={() => setGroupDialog({ open: true })}>
            <FaPlus aria-hidden="true" />
            Add a space group
          </Button>
        )}
      </div>

      {/* The notice comes and goes while the page is open: this region stays, so that a screen reader says it. Empty, it takes no room */}
      <div role="status" className={cn(closed === undefined && '-mt-4')}>
        {closed !== undefined && <PlanRefusal notice={closed} />}
      </div>

      {spaceGroups.length === 0 && (
        <EmptyState
          icon="🗂️"
          title={FIRST_STEPS_WORDS.noSpace.closedTitle}
          {...(closed === undefined && {
            description: 'Add the first space. You can put spaces in space groups when you have more of them.',
            action: (
              <Button onClick={() => setAddsFirstSpace(true)}>
                <FaPlus aria-hidden="true" />
                {FIRST_STEPS_WORDS.noSpace.button}
              </Button>
            ),
          })}
        />
      )}

      {spaceGroups.map((group, groupIndex) => {
        const spaces = group.spaces ?? [];
        return (
          <Card
            key={group.cuid}
            {...focus.rowProps(group.cuid)}
            // The last space of the plan takes "Add a space" away: the focus goes to the group of the new space
            {...(spaceDialog.open && spaceDialog.spaceGroupCuid === group.cuid && { 'data-focus-place': '' })}
            className={focusTargetClasses}
            aria-label={`Space group ${group.name}`}
          >
            <CardHeader
              title={group.name}
              titleAs="h3"
              actions={
                <div className="flex flex-wrap gap-1">
                  <Button
                    size="sm"
                    variant="ghost"
                    iconOnly
                    data-move={`group:${group.cuid}:-1`}
                    aria-label={`Move ${group.name} up`}
                    // aria-disabled, not disabled: a disabled button loses the focus (#1564)
                    aria-disabled={busy || groupIndex === 0 || undefined}
                    onClick={() => moveGroup(group, groupIndex, -1)}
                  >
                    <FaArrowUp aria-hidden="true" />
                  </Button>
                  <Button
                    size="sm"
                    variant="ghost"
                    iconOnly
                    data-move={`group:${group.cuid}:1`}
                    aria-label={`Move ${group.name} down`}
                    aria-disabled={busy || groupIndex === spaceGroups.length - 1 || undefined}
                    onClick={() => moveGroup(group, groupIndex, 1)}
                  >
                    <FaArrowDown aria-hidden="true" />
                  </Button>
                  <Button
                    size="sm"
                    variant="ghost"
                    iconOnly
                    aria-label={`Rename ${group.name}`}
                    onClick={() => setGroupDialog({ open: true, spaceGroup: group })}
                  >
                    <FaPen aria-hidden="true" />
                  </Button>
                  <Button
                    size="sm"
                    variant="ghost"
                    iconOnly
                    aria-label={`Delete ${group.name}`}
                    onClick={() => setPendingDeletion({ kind: 'group', spaceGroup: group })}
                  >
                    <FaTrash aria-hidden="true" />
                  </Button>
                  {closed === undefined && (
                    <Button size="sm" variant="secondary" wraps onClick={() => setSpaceDialog({ open: true, spaceGroupCuid: group.cuid })}>
                      <FaPlus aria-hidden="true" />
                      Add a space
                    </Button>
                  )}
                </div>
              }
            />
            <CardBody>
              {spaces.length === 0 ? (
                <EmptyState size="inline" title="No spaces to show in this group" />
              ) : (
                <ul className="flex flex-col gap-2" aria-label={`Spaces of ${group.name}`}>
                  {spaces.map((space, spaceIndex) => (
                    <li
                      key={space.cuid}
                      {...focus.rowProps(space.cuid)}
                      className={cn(
                        'flex flex-wrap items-center gap-2 rounded-lg border border-border bg-well px-3 py-2',
                        focusTargetClasses,
                      )}
                    >
                      <span aria-hidden="true" className="w-6 text-center">
                        {space.emoji || SPACE_TYPE_LABELS[space.type].emoji}
                      </span>
                      <span className="min-w-0 grow">
                        <span dir="auto" className="font-bold wrap-anywhere">
                          {space.name}
                        </span>
                        <span className="ml-2 text-xs text-muted">
                          {SPACE_TYPE_LABELS[space.type].name} ·{' '}
                          {personalCommunity ? PERSONAL_SPACE_READERS : SPACE_VISIBILITY_LABELS[space.visibility]}
                          {space.posting_policy === 'moderators' && !personalCommunity ? ' · Team posts' : ''}
                        </span>
                        {/* The members without access see it with a lock (#1421, design 6.3): said in words */}
                        {space.show_locked === true && (
                          <span className="ml-2">
                            <Badge>Shown locked</Badge>
                          </span>
                        )}
                      </span>
                      <span className="flex flex-wrap gap-1">
                        <Button
                          size="sm"
                          variant="ghost"
                          iconOnly
                          data-move={`space:${space.cuid}:-1`}
                          aria-label={`Move ${space.name} up`}
                          aria-disabled={busy || spaceIndex === 0 || undefined}
                          onClick={() => moveSpace(group, space, spaceIndex, -1)}
                        >
                          <FaArrowUp aria-hidden="true" />
                        </Button>
                        <Button
                          size="sm"
                          variant="ghost"
                          iconOnly
                          data-move={`space:${space.cuid}:1`}
                          aria-label={`Move ${space.name} down`}
                          aria-disabled={busy || spaceIndex === spaces.length - 1 || undefined}
                          onClick={() => moveSpace(group, space, spaceIndex, 1)}
                        >
                          <FaArrowDown aria-hidden="true" />
                        </Button>
                        <Button
                          size="sm"
                          variant="ghost"
                          iconOnly
                          aria-label={`Edit ${space.name}`}
                          onClick={() => setSpaceDialog({ open: true, space })}
                        >
                          <FaPen aria-hidden="true" />
                        </Button>
                        <Button
                          size="sm"
                          variant="ghost"
                          iconOnly
                          aria-label={`Delete ${space.name}`}
                          onClick={() => setPendingDeletion({ kind: 'space', space })}
                        >
                          <FaTrash aria-hidden="true" />
                        </Button>
                      </span>
                    </li>
                  ))}
                </ul>
              )}
            </CardBody>
          </Card>
        );
      })}

      <FirstSpaceDialog
        open={addsFirstSpace}
        communityCuid={communityCuid}
        personal={personalCommunity === true}
        spaceHref={spaceHref}
        onClose={() => setAddsFirstSpace(false)}
        onRefusedByPlan={onChanged}
      />

      <SpaceGroupDialog
        open={groupDialog.open}
        communityCuid={communityCuid}
        spaceGroup={groupDialog.spaceGroup}
        onClose={() => setGroupDialog({ open: false })}
        onSaved={onChanged}
      />

      <SpaceDialog
        open={spaceDialog.open}
        communityCuid={communityCuid}
        spaceGroups={spaceGroups}
        space={spaceDialog.space}
        defaultSpaceGroupCuid={spaceDialog.spaceGroupCuid}
        onClose={() => setSpaceDialog({ open: false })}
        onSaved={onChanged}
        onRefusedByPlan={onChanged}
        spaceHref={spaceHref}
        lockScreenHref={lockScreenHref}
        personalCommunity={personalCommunity}
      />

      <ConfirmDialog
        open={pendingDeletion !== null}
        onClose={() => setPendingDeletion(null)}
        onAfterClose={focus.onAfterClose}
        {...(pendingDeletion?.kind === 'group' ? groupQuestion(pendingDeletion.spaceGroup) : spaceQuestion(pendingDeletion?.space))}
        confirmLabel="Delete"
        onConfirm={blockedBySpaces ? undefined : confirmDeletion}
      />
    </section>
  );
}

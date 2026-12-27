import { useId, useState } from 'react';
import type { InvitationAccessGroup, MemberTag } from '@knowii/common';
import { MAX_MEMBER_TAGS_PER_MEMBER } from '@knowii/common';
import { FaLock, FaTags } from 'react-icons/fa6';
import { Badge, Button, Checkbox, Dialog, useFocusOnRefusal } from '@/Components/ui';
import type { AccessLength } from './AccessEnd';
import { AccessLengthField, daysError, NO_END } from './AccessEnd';
import { INVITATION_WORDS } from './invitation-words';

/**
 * The cuids that the picker holds: what the person gets at the join
 */
export interface InvitationGrants {
  accessGroups: string[];
  memberTags: string[];
  /**
   * For how long the person gets the access groups (#1452): one length for all of them
   */
  length: AccessLength;
}

export const NO_INVITATION_GRANTS: InvitationGrants = { accessGroups: [], memberTags: [], length: NO_END };

/**
 * The note next to a group of the picker, and whether its box can be checked
 */
export interface AccessGroupNote {
  text: string;
  canCheck: boolean;
}

export interface InvitationGrantsPickerProps {
  /**
   * The access groups of the community
   */
  accessGroups: readonly InvitationAccessGroup[];
  /**
   * The member tags of the community, of both visibilities
   */
  memberTags: readonly MemberTag[];
  /**
   * The reader may give access groups (`canManageAccessGroupMembers`): the fieldset "Access groups" shows
   */
  canGiveAccessGroups: boolean;
  /**
   * The reader may give member tags (`canAssignMemberTags`): the fieldset "Member tags" shows
   */
  canGiveMemberTags: boolean;
  /**
   * The groups can come for a number of days (#1452): "For how long" shows with a chosen group. An import from a file has none
   */
  canChooseLength: boolean;
  value: InvitationGrants;
  onChange: (value: InvitationGrants) => void;
  /**
   * A note next to a group, or null. `canCheck` false: the group cannot be chosen (an invite link refuses a group that a
   * rule feeds, #1391), its box is off and disabled, and the note says why. `canCheck` true: the box works as the others
   * (a group with a rule that the link already stores can stay or go, #1798), and the note only explains it.
   */
  accessGroupNote?: ((group: InvitationAccessGroup) => AccessGroupNote | null) | undefined;
  /**
   * The words that name what holds the choice, in place of those of an invitation (an invite link, #1391): the text
   * under the title of the dialog, and the text at the limit of the tags
   */
  description?: string | undefined;
  tagLimitText?: ((limit: number) => string) | undefined;
  /**
   * The id of a text that describes the button (a warning under the picker)
   */
  'aria-describedby'?: string | undefined;
  className?: string | undefined;
}

const byName = <T extends { name: string; cuid: string }>(items: readonly T[]): T[] =>
  [...items].sort((a, b) => a.name.toLowerCase().localeCompare(b.name.toLowerCase()) || a.cuid.localeCompare(b.cuid));

/**
 * The access groups and the member tags that a person gets when they join through an invitation (#1390, ADR 0061), and
 * later through an invite link (#1391): a secondary button with the count, and a dialog with one check box per group
 * and per tag, by name. A tag shows its color, and a tag of the managers the hidden words "managers only", as
 * `MemberTagList`. An invitation holds at most 20 tags: the 21st cannot be checked, and a polite status says why.
 * "Done" closes the dialog, and the focus goes back to the button (Dialog).
 *
 * Nothing is shown when the community has no group and no tag that the reader may give.
 */
export function InvitationGrantsPicker({
  accessGroups,
  memberTags,
  canGiveAccessGroups,
  canGiveMemberTags,
  canChooseLength,
  value,
  onChange,
  accessGroupNote,
  description = INVITATION_WORDS.pickerDescription,
  tagLimitText = INVITATION_WORDS.tagLimit,
  'aria-describedby': describedBy,
  className,
}: InvitationGrantsPickerProps) {
  const [open, setOpen] = useState(false);
  const { fields, refused } = useFocusOnRefusal<HTMLFormElement>();
  const [lengthError, setLengthError] = useState<string | null>(null);
  const id = useId();
  const groups = canGiveAccessGroups ? byName(accessGroups) : [];
  const tags = canGiveMemberTags ? byName(memberTags) : [];

  if (groups.length === 0 && tags.length === 0) {
    return null;
  }

  // Only what the reader may give and what still exists counts
  const chosenGroups = value.accessGroups.filter((cuid) => groups.some((group) => group.cuid === cuid));
  const chosenTags = value.memberTags.filter((cuid) => tags.some((tag) => tag.cuid === cuid));
  const count = chosenGroups.length + chosenTags.length;
  const atTagLimit = chosenTags.length >= MAX_MEMBER_TAGS_PER_MEMBER;

  const toggleGroup = (cuid: string, checked: boolean) => {
    onChange({
      accessGroups: checked ? [...chosenGroups, cuid] : chosenGroups.filter((item) => item !== cuid),
      memberTags: chosenTags,
      length: value.length,
    });
  };

  const toggleTag = (cuid: string, checked: boolean) => {
    // The 21st tag: the box stays empty (aria-disabled keeps it in the tab order, so the status explains it)
    if (checked && atTagLimit) {
      return;
    }
    onChange({
      accessGroups: chosenGroups,
      memberTags: checked ? [...chosenTags, cuid] : chosenTags.filter((item) => item !== cuid),
      length: value.length,
    });
  };

  // Closes the dialog, unless the number of days is wrong
  const done = () => {
    const problem = canChooseLength && chosenGroups.length > 0 ? daysError(value.length) : null;
    setLengthError(problem);
    if (problem === null) {
      setOpen(false);
    } else {
      refused();
    }
  };

  return (
    <div className={className}>
      <Button
        variant="secondary"
        aria-haspopup="dialog"
        aria-describedby={describedBy}
        leftIcon={<FaTags aria-hidden="true" />}
        onClick={() => setOpen(true)}
      >
        {count === 0 ? INVITATION_WORDS.pickerButton : INVITATION_WORDS.pickerButtonWithCount(count)}
      </Button>
      <Dialog
        open={open}
        onClose={() => setOpen(false)}
        title={INVITATION_WORDS.pickerTitle}
        description={description}
        footer={<Button onClick={done}>{INVITATION_WORDS.pickerDone}</Button>}
      >
        <div className="flex flex-col gap-6">
          {groups.length > 0 && (
            <fieldset>
              <legend className="mb-2 font-bold">{INVITATION_WORDS.pickerAccessGroups}</legend>
              <ul className="flex flex-col gap-1">
                {groups.map((group) => {
                  const boxId = `${id}-group-${group.cuid}`;
                  const note = accessGroupNote?.(group) ?? null;
                  const canCheck = note === null || note.canCheck;
                  const noteId = `${boxId}-note`;
                  return (
                    <li key={group.cuid}>
                      <label htmlFor={boxId} className="flex min-h-11 cursor-pointer items-center gap-3 rounded-md px-1 hover:bg-overlay/5">
                        <Checkbox
                          id={boxId}
                          checked={canCheck && chosenGroups.includes(group.cuid)}
                          disabled={!canCheck}
                          aria-describedby={note === null ? undefined : noteId}
                          onChange={(event) => toggleGroup(group.cuid, event.target.checked)}
                        />
                        <span dir="auto" className="min-w-0 break-words">
                          {group.name}
                        </span>
                      </label>
                      {note !== null && (
                        <p id={noteId} className="ml-10 text-sm text-muted">
                          {note.text}
                        </p>
                      )}
                    </li>
                  );
                })}
              </ul>
              {canChooseLength && chosenGroups.length > 0 && (
                // Enter does the same as "Done". The dialog can be in the form of an invitation or of a link, which must not go
                <form
                  ref={fields}
                  noValidate
                  className="mt-3 border-t border-border pt-3"
                  onSubmit={(event) => {
                    event.preventDefault();
                    event.stopPropagation();
                    done();
                  }}
                >
                  <AccessLengthField
                    mode="days"
                    length={value.length}
                    onChange={(length) => {
                      onChange({ accessGroups: chosenGroups, memberTags: chosenTags, length });
                      setLengthError(null);
                    }}
                    error={lengthError}
                  />
                </form>
              )}
            </fieldset>
          )}
          {tags.length > 0 && (
            <fieldset>
              <legend className="mb-2 font-bold">{INVITATION_WORDS.pickerMemberTags}</legend>
              <ul className="flex flex-col gap-1">
                {tags.map((tag) => {
                  const boxId = `${id}-tag-${tag.cuid}`;
                  const forManagers = tag.visibility === 'managers';
                  const checked = chosenTags.includes(tag.cuid);
                  const blocked = !checked && atTagLimit;
                  return (
                    <li key={tag.cuid}>
                      <label htmlFor={boxId} className="flex min-h-11 cursor-pointer items-center gap-3 rounded-md px-1 hover:bg-overlay/5">
                        <Checkbox
                          id={boxId}
                          checked={checked}
                          aria-disabled={blocked || undefined}
                          aria-describedby={blocked ? `${id}-tag-limit` : undefined}
                          className={blocked ? 'opacity-60' : undefined}
                          onChange={(event) => toggleTag(tag.cuid, event.target.checked)}
                        />
                        <Badge color={tag.color} icon={forManagers ? <FaLock /> : undefined}>
                          <span dir="auto">{tag.name}</span>
                          {forManagers && <span className="sr-only"> ({INVITATION_WORDS.managersOnly})</span>}
                        </Badge>
                      </label>
                    </li>
                  );
                })}
              </ul>
              <p id={`${id}-tag-limit`} role="status" aria-live="polite" className="mt-2 text-sm text-muted">
                {atTagLimit ? tagLimitText(MAX_MEMBER_TAGS_PER_MEMBER) : ''}
              </p>
            </fieldset>
          )}
        </div>
      </Dialog>
    </div>
  );
}

import type { ReactNode } from 'react';
import { useState } from 'react';
import type { Author } from '@knowii/common';
import type { MemberChoiceProps } from '@/Components/Members/MemberChoice';
import { MemberChoice } from '@/Components/Members/MemberChoice';
import { Button, Dialog, DialogCloseButton } from '@/Components/ui';

export interface MembersDialogProps extends Pick<MemberChoiceProps, 'taken' | 'askTaken'> {
  open: boolean;
  onClose: () => void;
  onGone?: () => void;
  communityCuid: string;
  title: string;
  description: ReactNode;
  label: (count: number) => string;
  /** Who is chosen when it opens */
  start: Author[];
  max: number;
  saveLabel: (count: number) => string;
  /** A text is the reason of a refusal: the window stays open with every name */
  onSave: (people: Author[]) => Promise<string | undefined>;
}

const cuidsOf = (people: Author[]): string =>
  people
    .map(({ cuid }) => cuid)
    .sort()
    .join();

/** Choose members of the community in a window (#2064): new people of a cohort, or its hosts */
export function MembersDialog({
  open,
  onClose,
  onGone,
  title,
  description,
  label,
  start,
  max,
  saveLabel,
  onSave,
  ...choice
}: MembersDialogProps) {
  const [wasOpen, setWasOpen] = useState(open);
  // The ones of the moment when it opened: a live change takes no name away
  const [first, setFirst] = useState(start);
  const [people, setPeople] = useState(start);
  const [error, setError] = useState<string | undefined>(undefined);
  const [busy, setBusy] = useState(false);
  if (open !== wasOpen) {
    setWasOpen(open);
    if (open) {
      setFirst(start);
      setPeople(start);
      setError(undefined);
    }
  }
  const save = async () => {
    setBusy(true);
    setError(undefined);
    setError(await onSave(people));
    setBusy(false);
  };
  return (
    <Dialog
      open={open}
      onClose={onClose}
      onGone={onGone}
      title={title}
      description={description}
      hasUnsavedChanges={cuidsOf(people) !== cuidsOf(first)}
      sending={busy}
      footer={
        <>
          <DialogCloseButton>Cancel</DialogCloseButton>
          <Button loading={busy} disabled={people.length === 0} onClick={() => void save()}>
            {saveLabel(people.length)}
          </Button>
        </>
      }
    >
      <MemberChoice {...choice} label={label(people.length)} value={people} onChange={setPeople} max={max} error={error} />
    </Dialog>
  );
}

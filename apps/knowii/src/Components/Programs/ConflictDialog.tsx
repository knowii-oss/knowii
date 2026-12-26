import type { Community, Program } from '@knowii/common';
import { PROGRAM_URL } from '@knowii/common';
import { Button, Dialog } from '@/Components/ui';
import type { ProgramDraft } from './path-editor';
import { changedParts, differences, mergeMine, nameOf, partNames, yoursOf } from './path-editor';

export interface ConflictDialogProps {
  community: Pick<Community, 'slug'>;
  program: Pick<Program, 'slug'>;
  open: boolean;
  /**
   * The version that this person loaded
   */
  saved: ProgramDraft;
  mine: ProgramDraft;
  /**
   * The version of the server now
   */
  theirs: ProgramDraft;
  /**
   * What the other manager did to the state: it says who sees the next save, so it comes first
   */
  stateText?: string | undefined;
  onClose: () => void;
  onResolve: (replaces: boolean) => void;
}

/**
 * Another manager saved the program first (#1863): what they changed, and what happens to the changes of this person. When the
 * two changed other parts, both stay. When they changed the same part, the page never chooses for the person.
 */
export function ConflictDialog({ community, program, open, saved, mine, theirs, stateText, onClose, onResolve }: ConflictDialogProps) {
  const myParts = changedParts(saved, mine);
  const theirParts = changedParts(saved, theirs);
  const other = new Set(changedParts(mine, theirs));
  const both = myParts.filter((part) => theirParts.includes(part) && other.has(part));
  const lost = mergeMine(saved, mine, theirs).lost;
  const replaces = both.length > 0;
  const lines = differences(saved, theirs);
  // Below the last line of a part
  const yours = (at: number) => {
    const part = lines[at]?.part;
    return part !== undefined && both.includes(part) && lines[at + 1]?.part !== part ? yoursOf(part, saved, mine) : [];
  };
  const button = 'h-11 max-sm:grow sm:h-10';

  return (
    <Dialog
      open={open}
      onClose={onClose}
      size="lg"
      title="Another manager changed this program"
      description={
        myParts.length === 0
          ? 'You changed nothing, so nothing of yours can be lost.'
          : 'Nothing is lost: your changes are still on this page.'
      }
      footer={
        <div className="flex gap-2 max-sm:flex-wrap max-sm:*:px-3">
          <Button variant="secondary" className={button} data-autofocus={replaces ? '' : undefined} onClick={onClose}>
            Go on editing
          </Button>
          <Button
            variant={replaces ? 'danger' : 'primary'}
            className={button}
            data-autofocus={replaces ? undefined : ''}
            onClick={() => onResolve(replaces)}
          >
            {replaces ? 'Replace with mine' : myParts.length === 0 ? 'Show their version' : 'Save mine too'}
          </Button>
        </div>
      }
    >
      {stateText !== undefined && <p className="mb-3 font-bold">{stateText}</p>}
      {lines.length > 0 && (
        <>
          <h3 id="conflict-changes" className="text-base font-bold md:text-base">
            What they changed
          </h3>
          <ul aria-labelledby="conflict-changes" className="mt-2 flex flex-col gap-3">
            {lines.map((line, index) => (
              <li key={line.what} className="rounded-lg border border-border bg-well px-3 py-2">
                <p className="text-sm font-bold">{line.what}</p>
                {line.items.map((item, at) => (
                  <div key={at}>
                    <p dir="auto" className="wrap-break-word whitespace-pre-line">
                      {item.text}
                    </p>
                    {item.before !== undefined && (
                      <p className="mb-1 text-sm wrap-break-word whitespace-pre-line text-muted">
                        Before: <span dir="auto">{item.before}</span>
                      </p>
                    )}
                  </div>
                ))}
                {yours(index).length > 0 && (
                  <div className="mt-1 border-t border-border pt-1">
                    {yours(index).map((text, at) => (
                      <p key={text} className="wrap-break-word whitespace-pre-line">
                        {at === 0 && <span className="font-bold">Yours: </span>}
                        <span dir="auto">{text}</span>
                      </p>
                    ))}
                  </div>
                )}
              </li>
            ))}
          </ul>
        </>
      )}
      <a
        href={route(PROGRAM_URL, { communitySlug: community.slug, programSlug: program.slug })}
        target="_blank"
        rel="noopener noreferrer"
        className="mt-1 inline-flex min-h-11 items-center text-sm text-secondary-text underline underline-offset-2"
      >
        See the new version in a new tab
      </a>
      {replaces ? (
        <>
          <p className="mt-2 font-bold">You both changed {partNames(both)}</p>
          <p className="mt-1">
            &quot;Replace with mine&quot; keeps yours, and theirs is gone.
            {both.includes('steps') && ' The steps that they added go, and the steps that they removed come back.'} The rest of their
            changes stays.
          </p>
          {lost.length > 0 && (
            <p className="mt-1">
              You cannot open the page of a step that they removed, so it does not come back: {lost.map(nameOf).join(', ')}.
            </p>
          )}
        </>
      ) : (
        myParts.length > 0 && (
          <p className="mt-2">
            You changed {partNames(myParts)}. {lines.length > 0 && 'That is another part, so both can stay.'}
          </p>
        )
      )}
    </Dialog>
  );
}

import type { MouseEvent } from 'react';
import type { Community, Program } from '@knowii/common';
import type { EditStep } from './path-editor';
import { counts, nameOf, numbersOf } from './path-editor';
import { hasStages } from './program-steps';
import { ProgramHeader } from './ProgramHeader';
import { ProgramStages } from './ProgramStages';
import { ProgramSteps } from './ProgramSteps';
import { stepsInText } from './program-words';

/**
 * The page of the program for a member who is in no access group (#1881, free-preview.md, 9.1), with the components of that page.
 * A press on a link does nothing: the person stays in the editor
 */
export function WithoutAccess({
  id,
  community,
  program,
  steps,
}: {
  id: string;
  community: Community;
  program: Program;
  steps: EditStep[];
}) {
  const stay = (event: MouseEvent) => {
    if (event.target instanceof Element && event.target.closest('a')) {
      event.preventDefault();
      event.stopPropagation();
    }
  };
  const isForAll = !program.way_in;
  // Nobody told this person what a member gets of these: the server says it for a step that they can open only
  const numbers = numbersOf(steps);
  const unknown = steps.flatMap((step, at) => (step.gone || step.canOpen ? [] : [{ number: numbers[at] ?? null, name: nameOf(step) }]));
  const withNumber = unknown.flatMap(({ number }) => (number === null ? [] : [number]));
  const unknownNames = [
    ...(withNumber.length > 0 ? [stepsInText(withNumber)] : []),
    ...unknown.flatMap(({ number, name }) => (number === null ? [`"${name}"`] : [])),
  ];
  return (
    <div className="readable-width col-start-1 flex min-w-0 flex-col gap-6">
      <p className="rounded-lg border border-border bg-well px-4 py-3 text-sm">
        {steps.some(counts) &&
          (isForAll
            ? 'Every member can start this program. This is its page for a member who is in no access group.'
            : 'This is the page for a member who is in no access group.')}{' '}
        Its buttons and links do nothing here.
        {unknown.length > 0 &&
          ` You cannot open ${new Intl.ListFormat('en').format(unknownNames)}, so we show ${unknown.length === 1 ? 'it' : 'them'} closed here.`}
      </p>
      <article aria-labelledby={`${id}-preview`} onClickCapture={stay} className="flex min-w-0 flex-col gap-10">
        <ProgramHeader community={community} program={program} titleId={`${id}-preview`} titleAs="h2" />
        {hasStages(program) ? (
          <ProgramStages community={community} program={program} />
        ) : (
          program.stages?.[0] && <ProgramSteps community={community} stage={program.stages[0]} program={program} />
        )}
      </article>
    </div>
  );
}

import type { PlanNotice } from '@knowii/common';
import { PlanRefusal } from '@/Components/Communities/PlanRefusal';
import { PageHeading } from '@/Components/ui';
import { PROGRAM_WORDS } from './program-words';

/**
 * The page of a new program when the plan of the community has none (#1910): its title and the notice, in the place of the editor
 */
export function NoNewProgram({ notice }: { notice: PlanNotice }) {
  return (
    <div className="flex flex-col gap-4">
      <PageHeading>{PROGRAM_WORDS.newProgram}</PageHeading>
      <PlanRefusal notice={notice} className="readable-width" />
    </div>
  );
}

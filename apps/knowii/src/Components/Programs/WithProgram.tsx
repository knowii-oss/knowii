import type { ReactNode } from 'react';
import type { Community } from '@knowii/common';
import { OUTLINE_COLUMN_QUERY } from '@/Components/SpacePages/CourseOutline';
import { cn, useMediaQuery } from '@/Components/ui';
import { ProgramOutline } from './ProgramOutline';
import type { ProgramBeside } from './use-program-beside';

export interface WithProgramProps {
  community: Pick<Community, 'slug'>;
  /**
   * Null: the page alone. Its content keeps its place, so nothing starts again when the program goes
   */
  beside: ProgramBeside | null;
  /**
   * Gets the closed bar with the steps for its own place, near the title of the page. Null on a wide screen, where the steps
   * are a column beside the page, and without a program
   */
  children: (bar: ReactNode) => ReactNode;
}

/**
 * The page of an event or of a resource with the program beside it (#1865, design 6.3), as on the page of a lesson
 */
export function WithProgram({ community, beside, children }: WithProgramProps) {
  const layout = useMediaQuery(OUTLINE_COLUMN_QUERY) ? 'column' : 'disclosure';
  const outline = beside && <ProgramOutline community={community} program={beside.program} step={beside.step} layout={layout} />;
  const isColumn = layout === 'column';
  return (
    <div className={cn('flex', isColumn ? 'flex-row items-start gap-8' : 'flex-col')}>
      <div className="readable-width min-w-0">{children(isColumn ? null : outline)}</div>
      {isColumn && outline}
    </div>
  );
}

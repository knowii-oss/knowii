import { useState } from 'react';
import { router } from '@inertiajs/react';
import type { Community, Space } from '@knowii/common';
import { EDIT_PROGRAM_URL, HttpStatus, knowiiApiClient, useAppData } from '@knowii/common';
import { FaRoute } from 'react-icons/fa6';
import { Button } from '@/Components/ui';
import { refusalToast, showRefusal } from './mark-refusal';
import { PROGRAM_WORDS } from './program-words';

/**
 * "Make a program from this course" (#1865, design 6.5): a draft with one stage for each section and one step for each lesson.
 * The editor opens on it, so the person sees what was made before anybody else does
 */
export function ProgramFromCourse({ community, course }: { community: Pick<Community, 'cuid' | 'slug'>; course: Pick<Space, 'cuid'> }) {
  const { showToast } = useAppData();
  const [busy, setBusy] = useState(false);
  const make = async () => {
    setBusy(true);
    const result = await knowiiApiClient.communities.programs.fromCourse(community.cuid, course.cuid);
    if (!result.ok) {
      setBusy(false);
      if (result.status === HttpStatus.FORBIDDEN && result.isRule === true) {
        // The plan of the community changed after the page loaded: the page follows, and the button goes
        router.reload({ only: ['closed_gates'], onHttpException: () => false, onNetworkError: () => false });
      }
      void showRefusal(showToast, result, refusalToast(result, PROGRAM_WORDS.notMade));
      return;
    }
    router.visit(route(EDIT_PROGRAM_URL, { communitySlug: community.slug, programSlug: result.data.slug, made: 'from-course' }), {
      onFinish: () => setBusy(false),
    });
  };
  return (
    <div className="mt-4 flex flex-wrap items-center gap-x-4 gap-y-1">
      <Button variant="secondary" className="h-auto min-h-10 max-w-full py-2 whitespace-normal" loading={busy} onClick={() => void make()}>
        <FaRoute aria-hidden="true" className="shrink-0" />
        {PROGRAM_WORDS.fromCourse}
      </Button>
      <p className="min-w-0 grow basis-60 text-sm text-muted">{PROGRAM_WORDS.fromCourseHelp}</p>
    </div>
  );
}

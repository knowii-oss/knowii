import { router } from '@inertiajs/react';
import type { Cohort, Community } from '@knowii/common';
import { useAppData } from '@knowii/common';
import { answersOfReload } from '@/Components/Spaces/refused-reload';
import { useIsHere } from './use-is-here';

/** After an act: the cohort of the answer is on the page at once, and an act without one loads it again. The lists follow the cohort */
export function useCohortActs(community: Pick<Community, 'slug'>) {
  const { showToast } = useAppData();
  const isHere = useIsHere();
  const say = (summary: string) => showToast({ severity: 'success', summary });
  return {
    show: (now: Cohort, words: string) => {
      // The page of another cohort can be open when the answer comes
      if (isHere()) {
        router.replaceProp('cohort', now);
      }
      say(words);
    },
    load: () => router.reload({ only: ['cohort'], ...answersOfReload(community.slug, showToast) }),
    say,
  };
}

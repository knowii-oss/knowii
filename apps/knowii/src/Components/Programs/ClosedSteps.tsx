import type { ReactNode } from 'react';
import { useEffect, useEffectEvent, useId, useRef, useState } from 'react';
import type { Cohort, CohortCheck, Community, NavigationSpaceGroup, Program } from '@knowii/common';
import { knowiiApiClient } from '@knowii/common';
import { FaCircleCheck } from 'react-icons/fa6';
import { Button, Callout, Checkbox, focusTargetClasses, InputError, LoadError, Skeleton, useFocusAfterRender } from '@/Components/ui';
import { COHORT_HOST_WORDS } from './cohort-host-words';

/** The answer of the server about the steps. `hasFailed`: it did not come, and the page does not know */
export interface StepsCheck {
  check: CohortCheck | null;
  hasFailed: boolean;
  isLoading: boolean;
  load: () => void;
  show: (check: CohortCheck) => void;
}

/**
 * Asks the server which steps the people of a cohort cannot open (#2064), and asks again when the cohort or the spaces of the page come again
 * after a live change. Without a cohort: for one that is not made yet
 */
export function useStepsCheck(
  communityCuid: string,
  programCuid: string,
  cohort: Cohort | null,
  spaceGroups: NavigationSpaceGroup[],
): StepsCheck {
  const [check, setCheck] = useState<CohortCheck | null>(null);
  const [hasFailed, setHasFailed] = useState(false);
  const [isLoading, setIsLoading] = useState(true);
  // The last question wins: an older answer says what is not true any more
  const last = useRef(0);
  const ask = () => {
    const mine = ++last.current;
    return knowiiApiClient.communities.cohorts.check(communityCuid, programCuid, cohort?.cuid ?? null).then((result) => {
      if (mine === last.current) {
        setIsLoading(false);
        setHasFailed(!result.ok);
        if (result.ok) {
          setCheck(result.data);
        }
      }
    });
  };
  const askNow = useEffectEvent(ask);
  useEffect(() => void askNow(), [communityCuid, programCuid, cohort, spaceGroups]);
  return {
    check,
    hasFailed,
    isLoading,
    load: () => {
      setIsLoading(true);
      void ask();
    },
    show: (next) => {
      last.current++;
      setCheck(next);
    },
  };
}

const isClosed = ({ closed, drafts, unknown }: CohortCheck) => closed.length + drafts.length + unknown.length > 0;

interface ClosedStepsProps {
  steps: StepsCheck;
  /** What is at the line of a closed space, for a person who can open it */
  children: (space: CohortCheck['closed'][number]['space']) => ReactNode;
  /** When everything is open. Without it, the page says nothing then */
  allOpen?: ReactNode;
}

/** The steps that are closed for the people, by space, and who can open them (design 4.1.3). It stops nothing */
function ClosedSteps({ steps: { check, hasFailed, isLoading, load }, children, allOpen }: ClosedStepsProps) {
  const words = COHORT_HOST_WORDS;
  if (check === null) {
    return hasFailed ? (
      <LoadError message={words.stepsNotLoaded} onRetry={load} retrying={isLoading} focusAfterLoad={() => null} />
    ) : (
      allOpen !== undefined && <Skeleton label={words.stepsLoad} lines={1} />
    );
  }
  if (!isClosed(check)) {
    return allOpen;
  }
  const ask = !check.can_open_spaces && <p>{words.askToOpen(check.openers, check.closed.length || check.unknown.length)}</p>;
  return (
    <Callout tone="warning" title={words.closedTitle(check)}>
      <div className="flex flex-col gap-3 pt-1">
        {check.closed.map((one) => (
          <div key={one.space.cuid} className="flex flex-col items-start gap-2">
            <p>{words.closedIn(one)}</p>
            {check.can_open_spaces && children(one.space)}
          </div>
        ))}
        {check.closed.length > 0 && ask}
        {check.unknown.length > 0 && <p>{words.closedForYou(check.unknown, check.can_let_people_in)}</p>}
        {check.closed.length === 0 && check.unknown.length > 0 && ask}
        {check.drafts.length > 0 && <p>{words.draftEvents(check.drafts)}</p>}
        <p>{words.stopsNothing}</p>
      </div>
    </Callout>
  );
}

interface StepsToOpenProps {
  community: Pick<Community, 'cuid'>;
  program: Pick<Program, 'cuid'>;
  spaceGroups: NavigationSpaceGroup[];
  chosen: string[];
  onChange: (spaces: string[]) => void;
}

/** In the form of a new cohort: nothing is open for it yet, so the choice goes with "Make the cohort" */
export const StepsToOpen = ({ community, program, spaceGroups, chosen, onChange }: StepsToOpenProps) => (
  <ClosedSteps steps={useStepsCheck(community.cuid, program.cuid, null, spaceGroups)}>
    {({ cuid, name }) => (
      <label className="flex min-h-11 cursor-pointer items-center gap-3 font-bold">
        <Checkbox
          checked={chosen.includes(cuid)}
          onChange={(event) => onChange(event.target.checked ? [...chosen, cuid] : chosen.filter((one) => one !== cuid))}
        />
        {COHORT_HOST_WORDS.openSpace(name)}
      </label>
    )}
  </ClosedSteps>
);

interface OpenStepsProps {
  community: Pick<Community, 'cuid'>;
  program: Pick<Program, 'cuid'>;
  cohort: Pick<Cohort, 'cuid'>;
  steps: StepsCheck;
  isQuiet?: boolean;
}

/** On the page of a cohort: one press opens a space for its people. `isQuiet`: nothing to say while every step is open */
export function OpenSteps({ community, program, cohort, steps, isQuiet = false }: OpenStepsProps) {
  const id = useId();
  const focusAfterRender = useFocusAfterRender();
  const [busy, setBusy] = useState<string | null>(null);
  const [error, setError] = useState<string | undefined>(undefined);
  const [done, setDone] = useState('');
  const open = async ({ cuid, name }: { cuid: string; name: string }) => {
    setBusy(cuid);
    setError(undefined);
    const result = await knowiiApiClient.communities.cohorts.openSpaces(community.cuid, program.cuid, cohort.cuid, [cuid]);
    setBusy(null);
    if (!result.ok) {
      setError(result.message);
      return;
    }
    steps.show(result.data);
    setDone(isClosed(result.data) ? COHORT_HOST_WORDS.spaceOpened(name) : COHORT_HOST_WORDS.allOpen);
    // The button is gone: the person reads what it did
    focusAfterRender(() => document.getElementById(id));
  };
  const allOpen = steps.check !== null && !isClosed(steps.check);
  return (
    <div className="flex flex-col gap-3 empty:hidden">
      {(done !== '' || (allOpen && !isQuiet)) && (
        <p id={id} tabIndex={-1} className={`flex items-start gap-2 ${focusTargetClasses}`}>
          <FaCircleCheck aria-hidden="true" className="mt-1 size-4 shrink-0 text-success" />
          {allOpen ? COHORT_HOST_WORDS.allOpen : done}
        </p>
      )}
      <ClosedSteps steps={steps} {...(isQuiet ? {} : { allOpen: null })}>
        {(space) => (
          <Button
            size="sm"
            variant="secondary"
            wraps
            className="touch-target"
            loading={busy === space.cuid}
            onClick={() => void open(space)}
          >
            {COHORT_HOST_WORDS.openSpace(space.name)}
          </Button>
        )}
      </ClosedSteps>
      <InputError message={error} />
    </div>
  );
}

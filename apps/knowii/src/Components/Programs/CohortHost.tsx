import { useEffect, useState } from 'react';
import type { Author, NavigationSpaceGroup, Program } from '@knowii/common';
import { EDIT_COHORT_URL, knowiiApiClient, MAX_COHORT_PLACES_AT_ONCE, PROGRAM_COHORT_URL } from '@knowii/common';
import {
  Badge,
  Button,
  Callout,
  ConfirmDialog,
  focusWentAway,
  LinkButton,
  PageHeading,
  SegmentedControl,
  useFocusAfterRender,
} from '@/Components/ui';
import { pageTitle } from '@/page-title';
import { OpenSteps, useStepsCheck } from './ClosedSteps';
import { COHORT_HOST_WORDS as WORDS } from './cohort-host-words';
import { COHORT_STATE_BADGES } from './cohort-state-badges';
import { forgetUnfinished, unfinishedOf } from './cohort-unfinished';
import { COHORT_WORDS } from './cohort-words';
import { CohortHostMore } from './CohortHostMore';
import { CohortHostPeople } from './CohortHostPeople';
import type { OfCohortProps } from './CohortNow';
import { ZoneOfDays } from './CohortNow';
import { CohortPart } from './CohortPart';
import { MembersDialog } from './MembersDialog';
import { useCohortActs } from './use-cohort-acts';

export interface CohortHostProps extends OfCohortProps {
  program: Program;
  spaceGroups: NavigationSpaceGroup[];
  canManage: boolean;
  /** The reader can enter it too: they ask for the page with the notice */
  onReadNotice: () => void;
}

const TABS = (['people', 'more'] as const).map((value) => ({ value, label: WORDS.tabs[value] }));
// The button that opened a question can be gone after it: the person starts again at the title
const toTitle = () => focusWentAway() && pageTitle()?.focus();

/** The page of a cohort for who runs it (#2064, design 4.2): what it is today, its people, and everything that a host can change */
export function CohortHost({ community, program, cohort, spaceGroups, canManage, onReadNotice }: CohortHostProps) {
  const { show } = useCohortActs(community);
  const focusAfterRender = useFocusAfterRender();
  const steps = useStepsCheck(community.cuid, program.cuid, cohort, spaceGroups);
  const [tab, setTab] = useState<'people' | 'more'>('people');
  const [isOpening, setIsOpening] = useState(false);
  const [isAdding, setIsAdding] = useState(false);
  const [unfinished, setUnfinished] = useState(() => unfinishedOf(cohort.cuid));
  useEffect(() => {
    // Without people to choose again, the words are for one time
    if (unfinished?.people.length === 0) {
      forgetUnfinished(cohort.cuid);
    }
  }, [unfinished, cohort.cuid]);
  const { state = 'draft', phase, week, mine, places, places_left: left, people_count: isIn = 0, kept_count: kept = 0 } = cohort;
  const isDraft = state === 'draft';
  const isOver = phase === 'ended';
  const canLetIn = steps.check?.can_let_people_in !== false;
  const at = [community.cuid, program.cuid, cohort.cuid] as const;
  const of = { community, program, cohort };
  const address = { communitySlug: community.slug, programSlug: program.slug, cohortSlug: cohort.slug };
  const editHref = route(EDIT_COHORT_URL, address);
  const api = knowiiApiClient.communities.cohorts;

  const open = async () => {
    const result = await api.open(...at);
    if (!result.ok) {
      return result.message;
    }
    setIsOpening(false);
    show(result.data, WORDS.isOpen);
    return undefined;
  };
  // The server says it about the names that show: a cohort can have hundreds of people
  const askTaken = async (cuids: string[]) => {
    const [inIt, withPlace] = await Promise.all([
      api.people(...at, 'in', cuids.length, 0, cuids),
      api.places(...at, cuids.length, 0, cuids),
    ]);
    if (!inIt.ok || !withPlace.ok) {
      return inIt.ok ? withPlace.message : inIt.message;
    }
    return new Map<string, string>([
      ...inIt.data.items.map(({ person }) => [person.cuid, WORDS.taken.in] as const),
      // Who said no can be asked again
      ...withPlace.data.items.flatMap((place) => (place.declined_at === null ? [[place.person.cuid, WORDS.taken.kept] as const] : [])),
    ]);
  };
  const keep = async (people: Author[]) => {
    const result = await api.keepPlaces(
      ...at,
      people.map(({ cuid }) => cuid),
    );
    if (!result.ok) {
      return result.message;
    }
    setIsAdding(false);
    forgetUnfinished(cohort.cuid);
    setUnfinished(null);
    // Somebody can have a place already, or be in it
    show(result.data, WORDS.placesKept(Math.max(0, (result.data.kept_count ?? 0) - kept)));
    return undefined;
  };

  return (
    <div className="readable-width flex flex-col gap-6">
      <header className="flex flex-col items-start gap-2">
        <p className="wrap-anywhere text-muted">{COHORT_WORDS.aCohortOf(program.title)}</p>
        <PageHeading dir="auto">{cohort.title}</PageHeading>
        <Badge {...COHORT_STATE_BADGES[isOver ? 'ended' : state]} />
        <p>
          {week !== null && <strong>{COHORT_WORDS.week(week)}. </strong>}
          {COHORT_WORDS.days(cohort)}.
          <ZoneOfDays zone={cohort.time_zone} />
        </p>
        <p>
          {isOver ? COHORT_WORDS.inIt(isIn) : COHORT_WORDS.counts(isIn, kept)}
          {!isOver && places !== null && left !== null && ` ${COHORT_WORDS.free(places, left)}`}
        </p>
        {mine.state === 'in' && (
          <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
            <p>{WORDS.youAreIn}</p>
            <LinkButton size="sm" variant="secondary" className="touch-target" href={route(PROGRAM_COHORT_URL, address)}>
              {COHORT_WORDS.openProgram}
            </LinkButton>
          </div>
        )}
        {mine.can_enter && (
          <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
            <p>{mine.state === 'kept' ? <>{COHORT_WORDS.keeps(mine.kept_by)}.</> : WORDS.youCanEnter}</p>
            <Button size="sm" variant="secondary" className="touch-target" onClick={onReadNotice}>
              {COHORT_WORDS.seeWhat}
            </Button>
          </div>
        )}
      </header>

      {unfinished !== null && (
        <Callout tone="warning" title={WORDS.madeNotAll}>
          <div className="flex flex-col items-start gap-2 pt-1">
            {unfinished.messages.map((message) => (
              <p key={message}>{message}</p>
            ))}
            {unfinished.people.length > 0 && (
              <>
                <p>{WORDS.noPlaceYet(unfinished.people.map(({ name }) => name))}</p>
                <Button size="sm" variant="secondary" className="touch-target" onClick={() => setIsAdding(true)}>
                  {WORDS.tryPeople}
                </Button>
              </>
            )}
          </div>
        </Callout>
      )}
      {!canLetIn && !isOver && <Callout tone="warning">{WORDS.cannotLetIn}</Callout>}

      {isDraft && (
        <CohortPart title={WORDS.beforeOpen}>
          <p>{WORDS.nobodyKnows}</p>
          {isOver ? <p className="font-bold">{WORDS.daysOver}</p> : <OpenSteps {...of} steps={steps} isQuiet />}
          <div className="flex flex-wrap gap-2">
            {!isOver && canLetIn && <Button onClick={() => setIsOpening(true)}>{WORDS.open}</Button>}
            <LinkButton variant={isOver ? 'primary' : 'secondary'} href={editHref}>
              {WORDS.change}
            </LinkButton>
          </div>
        </CohortPart>
      )}

      <SegmentedControl aria-label={WORDS.parts} options={TABS} value={tab} onChange={setTab} className="self-start" />
      {tab === 'people' ? (
        <CohortHostPeople {...of} canAdd={canLetIn && !isOver} onAdd={() => setIsAdding(true)} />
      ) : (
        <CohortHostMore {...of} steps={steps} canManage={canManage} canLetIn={canLetIn} editHref={editHref} />
      )}

      <ConfirmDialog
        open={isOpening}
        onClose={() => setIsOpening(false)}
        onGone={toTitle}
        title={WORDS.openTitle(cohort.title)}
        description={WORDS.openText(cohort)}
        confirmLabel={WORDS.openIt}
        confirmVariant="primary"
        cancelLabel={WORDS.notYet}
        onConfirm={open}
      />
      <MembersDialog
        open={isAdding}
        onClose={() => setIsAdding(false)}
        onGone={() => focusWentAway() && focusAfterRender(pageTitle)}
        communityCuid={community.cuid}
        title={WORDS.addPeople}
        description={WORDS.addText[state]}
        label={WORDS.nameThem}
        start={unfinished?.people ?? []}
        taken={(cuid) => (cohort.hosts.some((host) => host.cuid === cuid) ? WORDS.taken.host : undefined)}
        askTaken={askTaken}
        max={MAX_COHORT_PLACES_AT_ONCE}
        saveLabel={WORDS.keepPlaces}
        onSave={keep}
      />
    </div>
  );
}

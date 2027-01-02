import type { ReactNode } from 'react';
import { useState } from 'react';
import { FaPlus } from 'react-icons/fa6';
import type { Author } from '@knowii/common';
import { HttpStatus, knowiiApiClient, useAppData } from '@knowii/common';
import { Avatar, Button, ConfirmDialog, focusTargetClasses, focusWentAway } from '@/Components/ui';
import { pageTitle } from '@/page-title';
import { COHORT_HOST_WORDS as WORDS } from './cohort-host-words';
import { COHORT_WORDS } from './cohort-words';
import { CohortList, LOADING_PEOPLE } from './CohortList';
import type { OfCohortProps } from './CohortNow';
import { peopleOf } from './CohortPeople';
import { dayText } from './program-words';
import { useCohortActs } from './use-cohort-acts';

/** One person, what is said about them, and what a host can do */
const Row = ({
  person: { cuid, name, avatar_url: picture },
  about,
  children,
}: {
  person: Author;
  about?: ReactNode;
  children?: ReactNode;
}) => (
  <li data-person={cuid} tabIndex={-1} className={`flex min-h-14 flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2 ${focusTargetClasses}`}>
    <Avatar name={name} imageUrl={picture ?? null} size="sm" />
    <span className="min-w-0 flex-1 basis-32 wrap-anywhere">
      <span dir="auto">{name}</span>
      {about && <span className="block text-sm text-muted">{about}</span>}
    </span>
    {children}
  </li>
);
const Rows = ({ children }: { children: ReactNode }) => (
  <ul className="divide-y divide-border rounded-xl border border-border bg-surface">{children}</ul>
);

interface Taking {
  person: Author;
  remove: (cuid: string) => void;
}

export interface CohortHostPeopleProps extends OfCohortProps {
  canAdd: boolean;
  onAdd: () => void;
}

/** Who is in the cohort, for whom a place is kept, and who left (#2064, design 4.2). The server gives each list, in the order of the names */
export function CohortHostPeople({ canAdd, onAdd, ...of }: CohortHostPeopleProps) {
  const { community, program, cohort } = of;
  const { showToast } = useAppData();
  const { load, say } = useCohortActs(community);
  const [taking, setTaking] = useState<Taking | null>(null);
  const [isOut, setIsOut] = useState(false);
  const [busy, setBusy] = useState<string | null>(null);
  const isDraft = cohort.state === 'draft';
  const isOver = cohort.phase === 'ended';
  const at = [community.cuid, program.cuid, cohort.cuid] as const;
  const api = knowiiApiClient.communities.cohorts;
  const day = (date: Date) => dayText(new Date(date), cohort.time_zone);

  const takeBack = async ({ person, remove }: Taking) => {
    setBusy(person.cuid);
    const result = await api.takePlaceBack(...at, person.cuid);
    setBusy(null);
    if (result.ok) {
      remove(person.cuid);
      say(WORDS.tookBack(person.name));
    } else {
      showToast({ severity: 'error', summary: result.message });
    }
    load();
  };
  const takeOut = async () => {
    if (taking === null) {
      return undefined;
    }
    const result = await api.takeOut(...at, taking.person.cuid);
    // They left a moment ago: the words of the server say it, and the list loads again
    if (!result.ok && result.status !== HttpStatus.CONFLICT) {
      return result.message;
    }
    showToast(
      result.ok ? { severity: 'success', summary: WORDS.tookOut(taking.person.name) } : { severity: 'info', summary: result.message },
    );
    setIsOut(true);
    return undefined;
  };
  const add = canAdd && (
    <Button size="sm" variant="secondary" className="touch-target" leftIcon={<FaPlus aria-hidden="true" />} onClick={onAdd}>
      {WORDS.addPeople}
    </Button>
  );
  return (
    <div className="flex flex-col gap-8">
      {!isDraft && (
        <CohortList
          title={COHORT_WORDS.people}
          titleAs="h2"
          action={add}
          words={LOADING_PEOPLE}
          cohort={cohort}
          read={peopleOf(of, 'in')}
          nobody={COHORT_WORDS.inIt(0)}
        >
          {(people, remove) => (
            <Rows>
              {people.map((person) => (
                <Row key={person.cuid} person={person}>
                  {!isOver && (
                    <Button
                      size="sm"
                      variant="ghost"
                      className="touch-target"
                      onClick={() => {
                        setIsOut(false);
                        setTaking({ person, remove });
                      }}
                    >
                      {WORDS.takeOut}
                      <span className="sr-only">{WORDS.takeOutOf(person.name)}</span>
                    </Button>
                  )}
                </Row>
              ))}
            </Rows>
          )}
        </CohortList>
      )}
      <CohortList
        title={WORDS.kept}
        titleAs="h2"
        action={isDraft && add}
        words={{ load: WORDS.keptLoad, notLoaded: WORDS.keptNotLoaded }}
        cohort={cohort}
        read={async (limit, offset) => {
          const result = await api.places(...at, limit, offset);
          return result.ok
            ? { ...result, data: { ...result.data, items: result.data.items.map(({ person, ...place }) => ({ ...person, ...place })) } }
            : result;
        }}
        {...(isDraft ? { nobody: WORDS.keptNone } : {})}
      >
        {(places, remove) => (
          <Rows>
            {places.map(({ given_at: givenAt, declined_at: declinedAt, ...person }) => (
              <Row key={person.cuid} person={person} about={declinedAt === null ? WORDS.since(day(givenAt)) : WORDS.saidNo}>
                {declinedAt === null && !isOver && (
                  <Button
                    size="sm"
                    variant="ghost"
                    className="touch-target"
                    loading={busy === person.cuid}
                    onClick={() => void takeBack({ person, remove })}
                  >
                    {WORDS.takeBack}
                    <span className="sr-only">{WORDS.takeBackOf(person.name)}</span>
                  </Button>
                )}
              </Row>
            ))}
          </Rows>
        )}
      </CohortList>
      {/* The server gives it to the hosts only */}
      {cohort.mine.state === 'host' && (
        <CohortList
          title={WORDS.gone}
          titleAs="h2"
          words={{ load: WORDS.goneLoad, notLoaded: WORDS.goneNotLoaded }}
          cohort={cohort}
          read={peopleOf(of, 'ended')}
        >
          {(people) => (
            <Rows>
              {people.map(({ ended_at: endedAt, end_reason: reason, ...person }) => (
                <Row key={person.cuid} person={person} about={endedAt && reason && WORDS.ends[reason](day(endedAt))} />
              ))}
            </Rows>
          )}
        </CohortList>
      )}
      <ConfirmDialog
        open={taking !== null && !isOut}
        onClose={() => setTaking(null)}
        onGone={() => {
          // Now the focus is on the button of the row again, so the row can give it to the next one
          if (isOut && taking !== null) {
            taking.remove(taking.person.cuid);
            setTaking(null);
            load();
          }
          if (focusWentAway()) {
            pageTitle()?.focus();
          }
        }}
        title={WORDS.takeOutTitle(taking?.person.name ?? '', cohort.title)}
        description={WORDS.takeOutText(taking?.person.name ?? '')}
        confirmLabel={WORDS.takeOut}
        cancelLabel={WORDS.stays}
        onConfirm={takeOut}
      />
    </div>
  );
}

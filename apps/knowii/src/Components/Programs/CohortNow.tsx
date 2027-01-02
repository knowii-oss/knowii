import type { ReactNode } from 'react';
import { useId, useState } from 'react';
import type { Cohort, CohortNotice, Community, Program } from '@knowii/common';
import { HttpStatus, knowiiApiClient, PROGRAM_URL, useAppData } from '@knowii/common';
import { Button, Card, Collapsible, ConfirmDialog, useAccountTimeZone } from '@/Components/ui';
import { leaveGonePage } from '@/Components/Spaces/refused-reload';
import { pageTitle } from '@/page-title';
import { COHORT_WORDS } from './cohort-words';
import { CohortPeople } from './CohortPeople';
import { quietButton } from './KnowAlready';
import { dayText } from './program-words';

export interface OfCohortProps {
  community: Pick<Community, 'cuid' | 'slug'>;
  program: Pick<Program, 'cuid' | 'slug'>;
  cohort: Cohort;
}

/** The days of a cohort are in its own zone. Under the layout, which knows the time zone of the account */
export const ZoneOfDays = ({ zone }: { zone: string }) =>
  useAccountTimeZone() !== zone && <span className="block text-sm text-muted">{COHORT_WORDS.zone(zone)}</span>;

/** The one that the person is in: the server puts it first */
export const ownCohortOf = (cohorts: Cohort[]): Cohort | undefined => (cohorts[0]?.mine.state === 'in' ? cohorts[0] : undefined);

/** The cohort of the person on the page of its program (#2063, design 3.1). Without one, the action of the page stands alone */
export function CohortNow({ cohort, isCompleted, children }: { cohort: Cohort | undefined; isCompleted: boolean; children: ReactNode }) {
  const id = useId();
  if (cohort === undefined) {
    return children;
  }
  const { phase, week } = cohort;
  const [title, text] =
    week !== null
      ? [COHORT_WORDS.week(week), COHORT_WORDS.weekDays(week)]
      : phase === 'coming'
        ? [COHORT_WORDS.startsOn(cohort.starts_on), `${COHORT_WORDS.youAreIn} ${COHORT_WORDS.hosts(cohort.hosts)}`]
        : [COHORT_WORDS.over(isCompleted), COHORT_WORDS.endedOn(cohort.ends_on)];
  return (
    <Card aria-labelledby={id} className="flex flex-col gap-5 p-4 sm:p-5">
      <div className="flex flex-col gap-1 wrap-anywhere">
        <p className="text-muted">{COHORT_WORDS.yours(cohort.title)}</p>
        <h2 id={id} className="text-2xl leading-tight font-extrabold">
          {title}
        </h2>
        <p className="text-muted">{text}</p>
      </div>
      {children}
    </Card>
  );
}

/** "Who sees what you do": the words of the server, each line with its subject first */
export const CohortNoticeText = ({ notice }: { notice: CohortNotice }) => (
  <ul className="flex list-disc flex-col gap-2 pl-5 large-text:pl-[20px]">
    {notice.lines.map(({ subject, text }) => (
      <li key={subject}>
        <strong>{subject}</strong> {text}
      </li>
    ))}
  </ul>
);

/** Who is in it, and the text that the person said yes to: closed at first */
export function CohortAbout({ cohort, ...of }: OfCohortProps) {
  const zone = useAccountTimeZone();
  const [isOpened, setIsOpened] = useState(false);
  const { notice, mine, people_count: count = 0 } = cohort;
  return (
    <Collapsible
      className="bg-surface"
      onOpen={() => setIsOpened(true)}
      title={
        <span className="min-w-0 wrap-anywhere">
          {COHORT_WORDS.peopleAndNotice}
          <span className="block text-sm font-normal text-muted">
            {COHORT_WORDS.hosts(cohort.hosts)} {COHORT_WORDS.inIt(count)}
          </span>
        </span>
      }
    >
      <div className="flex flex-col gap-5">
        {isOpened && <CohortPeople cohort={cohort} {...of} />}
        {notice !== null && (
          <section aria-label={notice.title} className="flex flex-col gap-2">
            <h3 className="font-bold">{notice.title}</h3>
            <CohortNoticeText notice={notice} />
            {mine.notice_at !== null && <p className="text-sm text-muted">{COHORT_WORDS.saidYes(dayText(mine.notice_at, zone))}</p>}
          </section>
        )}
      </div>
    </Collapsible>
  );
}

/** The way out asks first. The question stays in the page when the cohort goes, and the title of the page then gets the focus */
export function LeaveCohort({ community, program, cohort }: Omit<OfCohortProps, 'cohort'> & { cohort: Cohort | undefined }) {
  const { showToast } = useAppData();
  const [asked, setAsked] = useState<Cohort | null>(null);
  const [isOpen, setIsOpen] = useState(false);
  const leave = async (left: Cohort) => {
    const result = await knowiiApiClient.communities.cohorts.leave(community.cuid, program.cuid, left.cuid);
    // A host took the person out, or the cohort is gone: the page of now does not have it
    const isGone = !result.ok && result.status === HttpStatus.NOT_FOUND;
    if (!result.ok && !isGone) {
      return result.message;
    }
    setAsked(null);
    // The address of a cohort is not for everybody: the page of the program is
    leaveGonePage({
      href: route(PROGRAM_URL, { communitySlug: community.slug, programSlug: program.slug }),
      words: isGone ? COHORT_WORDS.gone : COHORT_WORDS.left(left.title),
      showToast,
      visit: { preserveState: true, preserveScroll: true },
    });
    setIsOpen(false);
    return undefined;
  };
  return (
    <>
      {cohort && (
        <Button
          variant="ghost"
          size="sm"
          className={`${quietButton} self-start`}
          onClick={() => {
            setAsked(cohort);
            setIsOpen(true);
          }}
        >
          {COHORT_WORDS.leave}
        </Button>
      )}
      <ConfirmDialog
        open={isOpen}
        onClose={() => setIsOpen(false)}
        onGone={() => asked === null && pageTitle()?.focus()}
        title={COHORT_WORDS.leaveTitle(asked?.title ?? '')}
        description={COHORT_WORDS.leaveText(asked?.phase === 'ended')}
        confirmLabel={COHORT_WORDS.leave}
        cancelLabel={COHORT_WORDS.stay}
        onConfirm={() => (asked === null ? undefined : leave(asked))}
      />
    </>
  );
}

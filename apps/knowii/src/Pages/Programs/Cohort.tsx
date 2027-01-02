import type { ReactNode } from 'react';
import { useEffect, useId, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import type { Cohort, Community, NavigationSpaceGroup, Program } from '@knowii/common';
import { COMMUNITY_URL, HttpStatus, knowiiApiClient, PROGRAM_COHORT_URL, PROGRAM_URL, PROGRAMS_URL, useAppData } from '@knowii/common';
import { FaRoute } from 'react-icons/fa6';
import AppLayout from '@/Layouts/AppLayout';
import { breadcrumbHome } from '@/Components/BreadcrumbHome';
import { changesOf } from '@/Components/Programs/cohort-changes';
import { COHORT_BADGES } from '@/Components/Programs/cohort-state-badges';
import { COHORT_WORDS } from '@/Components/Programs/cohort-words';
import { CohortHost } from '@/Components/Programs/CohortHost';
import { CohortNoticeText, ZoneOfDays } from '@/Components/Programs/CohortNow';
import { NameList } from '@/Components/Programs/CohortPeople';
import { programCrumb } from '@/Components/Programs/program-crumb';
import { PROGRAM_WORDS } from '@/Components/Programs/program-words';
import { CommunityShell } from '@/Components/Spaces/CommunityShell';
import { answersOfReload, leaveGonePage } from '@/Components/Spaces/refused-reload';
import { pageTitle } from '@/page-title';
import { Badge, Button, Callout, Card, focusWentAway, LinkButton, PageHeading, useFocusAfterRender } from '@/Components/ui';

interface Props {
  // WARNING: aligned with ProgramController::cohort()
  community: Community;
  spaceGroups: NavigationSpaceGroup[];
  program: Program;
  cohort: Cohort;
  /** They write the programs of the community: they choose the hosts, and delete a cohort */
  canManage: boolean;
}

/** The page with the notice (#2063, design 5.2). Who is in the cohort gets the page of the program at this address */
export default function CohortPage(props: Props) {
  return <TheCohort key={props.cohort.cuid} {...props} />;
}

function TheCohort({ community, spaceGroups, program, cohort, canManage }: Props) {
  const ids = useId();
  const { showToast } = useAppData();
  const [busy, setBusy] = useState<'yes' | 'no' | null>(null);
  const [error, setError] = useState<string | null>(null);
  // Who runs it reads the notice only when they ask for it: a place is kept for them too, or everybody can enter
  const [readsNotice, setReadsNotice] = useState(false);
  // The cohort whose notice the person read first: what changed since then is next to the yes
  const [read, setRead] = useState(cohort);
  if (read.notice === null && cohort.notice !== null) {
    setRead(cohort);
  }
  const changes = changesOf(read, cohort);
  const { mine, notice, week, places, places_left: left, state } = cohort;
  const isKept = mine.state === 'kept';
  // Also the owner, who can be none of its hosts
  const runs = state !== undefined;
  const isStarted = Boolean(program.progress?.started_at);
  const canDoAlone = isStarted || program.can_start === true;
  const focusAfterRender = useFocusAfterRender();
  const api = knowiiApiClient.communities.cohorts;
  const of = { communitySlug: community.slug, programSlug: program.slug };
  const programHref = route(PROGRAM_URL, of);
  const homeHref = route(COMMUNITY_URL, { communitySlug: community.slug });

  // The buttons can go while one of them has the focus: the last place is taken, or a host takes the place back
  const actions = useRef<HTMLDivElement>(null);
  useEffect(() => {
    if (focusWentAway()) {
      actions.current?.querySelector<HTMLElement>('button, a')?.focus();
    }
  }, [mine.state, mine.can_enter]);

  const answer = async (yes: boolean) => {
    if (busy !== null || notice === null) {
      return;
    }
    setBusy(yes ? 'yes' : 'no');
    setError(null);
    const place = [community.cuid, program.cuid, cohort.cuid] as const;
    const result = yes ? await api.enter(...place, notice.key ?? '') : await api.decline(...place);
    if (!result.ok) {
      setBusy(null);
      if ('current' in result && result.current) {
        // The cohort of now says why, or what changed
        router.replaceProp('cohort', result.current);
      } else if (result.status === HttpStatus.NOT_FOUND) {
        router.reload({ only: ['cohort'], ...answersOfReload(community.slug, showToast) });
      } else {
        setError(result.message);
      }
      return;
    }
    if (!yes) {
      leaveGonePage({ href: homeHref, words: COHORT_WORDS.saidNo(cohort.title), showToast });
      return;
    }
    // The same address is the page of the program now, with the spaces of the cohort in the navigation
    router.visit(route(PROGRAM_COHORT_URL, { ...of, cohortSlug: cohort.slug }), { replace: true, onFinish: () => setBusy(null) });
  };

  const fact = (title: string, text: ReactNode, ...marks: string[]) => (
    <div className="flex flex-col gap-1">
      <dt className="flex flex-wrap items-center gap-2 text-muted">
        {title} {mark(...marks)}
      </dt>
      <dd className="wrap-anywhere">{text}</dd>
    </div>
  );
  const mark = (...marks: string[]) => changes.some(({ what }) => marks.includes(what)) && <Badge {...COHORT_BADGES.changed} />;
  const people = [
    ...(!runs ? [] : [COHORT_WORDS.counts(cohort.people_count ?? 0, cohort.kept_count ?? 0)]),
    ...(places === null
      ? []
      : [mine.can_enter && !isKept && left !== null ? COHORT_WORDS.free(places, left) : COHORT_WORDS.atMost(places)]),
  ];
  const path = [
    { label: community.name, href: homeHref },
    { label: PROGRAM_WORDS.title, href: route(PROGRAMS_URL, { communitySlug: community.slug }), icon: <FaRoute aria-hidden="true" /> },
    programCrumb(community, program),
    { label: cohort.title },
  ];
  if (runs && !(readsNotice && mine.can_enter)) {
    return (
      <AppLayout
        browserPageTitle={`${cohort.title} - ${program.title} - ${PROGRAM_WORDS.title} - ${community.name}`}
        breadcrumbItems={path}
        breadcrumbHome={breadcrumbHome()}
        titleInContent
      >
        <CommunityShell community={community} spaceGroups={spaceGroups}>
          <CohortHost
            community={community}
            spaceGroups={spaceGroups}
            program={program}
            cohort={cohort}
            canManage={canManage}
            onReadNotice={() => {
              setReadsNotice(true);
              focusAfterRender(pageTitle);
            }}
          />
        </CommunityShell>
      </AppLayout>
    );
  }
  return (
    <AppLayout
      browserPageTitle={`${cohort.title} - ${program.title} - ${PROGRAM_WORDS.title} - ${community.name}`}
      breadcrumbItems={path}
      breadcrumbHome={breadcrumbHome()}
      titleInContent
    >
      <CommunityShell community={community} spaceGroups={spaceGroups}>
        <article aria-labelledby={`${ids}-title`} className="readable-width flex flex-col gap-6">
          <header className="flex flex-col gap-2">
            <p className="wrap-anywhere text-muted">{COHORT_WORDS.aCohortOf(program.title)}</p>
            <PageHeading id={`${ids}-title`} dir="auto">
              {cohort.title}
            </PageHeading>
            {program.outcome && (
              <p className="text-lg wrap-anywhere">
                {PROGRAM_WORDS.outcomeLabel} <span dir="auto">{program.outcome}</span>
              </p>
            )}
          </header>
          <Card as="div" className="flex flex-col gap-4 p-4 sm:p-5">
            {isKept && <p className="font-bold wrap-anywhere">{COHORT_WORDS.keeps(mine.kept_by)}</p>}
            <dl className="flex flex-col gap-4">
              {fact(
                COHORT_WORDS.when,
                <>
                  {COHORT_WORDS.days(cohort)}
                  {week !== null && `. ${COHORT_WORDS.week(week)} now`}
                  <ZoneOfDays zone={cohort.time_zone} />
                </>,
                'days',
                'zone',
              )}
              {program.counts.steps > 0 && fact(COHORT_WORDS.program, PROGRAM_WORDS.facts(program.counts))}
              {fact(
                COHORT_WORDS.hostsTitle(cohort.hosts.length),
                cohort.hosts.length === 0 ? COHORT_WORDS.hosts([]) : <NameList people={cohort.hosts} />,
                'hosts',
              )}
              {people.length > 0 && fact(COHORT_WORDS.people, people.join(' '))}
            </dl>
          </Card>
          {notice !== null && (
            <section aria-labelledby={`${ids}-notice`} className="flex flex-col gap-3">
              <h2 id={`${ids}-notice`} className="flex flex-wrap items-center gap-2 text-xl font-extrabold">
                {notice.title} {mark('text')}
              </h2>
              <CohortNoticeText notice={notice} />
            </section>
          )}
          <div className="flex flex-col gap-4">
            {/* Always in the page: a screen reader hears one time what another person changed */}
            <div role="status" className="empty:hidden">
              {changes.length > 0 ? (
                <Callout tone="warning" title={COHORT_WORDS.changed}>
                  <ul className="my-1 flex list-disc flex-col gap-1 pl-5 large-text:pl-[20px]">
                    {changes.map(({ what, words }) => (
                      <li key={what}>{words}</li>
                    ))}
                  </ul>
                  <p>{COHORT_WORDS.readAgain}</p>
                </Callout>
              ) : (
                mine.refusal !== null && <p className="font-bold">{mine.refusal.message}</p>
              )}
            </div>
            <div ref={actions} className="flex flex-wrap gap-2">
              {mine.can_enter ? (
                <>
                  <Button size="lg" loading={busy === 'yes'} onClick={() => void answer(true)}>
                    {COHORT_WORDS.yes}
                  </Button>
                  {/* It changes nothing: the card of the place stays on the home, and the cohort on the page of the program */}
                  <LinkButton size="lg" variant="secondary" href={isKept ? homeHref : programHref}>
                    {COHORT_WORDS.notNow}
                  </LinkButton>
                  {isKept && (
                    <Button size="lg" variant="ghost" loading={busy === 'no'} onClick={() => void answer(false)}>
                      {COHORT_WORDS.no}
                    </Button>
                  )}
                </>
              ) : (
                <LinkButton size="lg" variant={runs ? 'secondary' : 'primary'} href={programHref}>
                  {COHORT_WORDS.openProgram}
                </LinkButton>
              )}
            </div>
            {error !== null && (
              <p role="alert" className="text-danger-text">
                {error}
              </p>
            )}
            {(mine.can_enter || (canDoAlone && !runs)) && (
              <p className="text-sm text-muted">
                {mine.can_enter && COHORT_WORDS.afterNotNow(cohort)} {canDoAlone && COHORT_WORDS.alone(isStarted)}
              </p>
            )}
          </div>
        </article>
      </CommunityShell>
    </AppLayout>
  );
}

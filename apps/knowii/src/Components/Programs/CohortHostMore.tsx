import { useState } from 'react';
import { knowiiApiClient, MAX_HOSTS_PER_COHORT, PROGRAM_URL, useAppData } from '@knowii/common';
import { leaveGonePage } from '@/Components/Spaces/refused-reload';
import { Button, ConfirmDialog, LinkButton } from '@/Components/ui';
import type { StepsCheck } from './ClosedSteps';
import { OpenSteps } from './ClosedSteps';
import { COHORT_HOST_WORDS as WORDS } from './cohort-host-words';
import { COHORT_WORDS } from './cohort-words';
import type { OfCohortProps } from './CohortNow';
import { CohortPart } from './CohortPart';
import { NameList } from './CohortPeople';
import { MembersDialog } from './MembersDialog';
import { useCohortActs } from './use-cohort-acts';

export interface CohortHostMoreProps extends OfCohortProps {
  steps: StepsCheck;
  /** They choose the hosts, and delete the cohort */
  canManage: boolean;
  canLetIn: boolean;
  editHref: string;
}

/** Everything about a cohort that a host needs now and then (#2064, design 4.2) */
export function CohortHostMore({ steps, canManage, canLetIn, editHref, ...of }: CohortHostMoreProps) {
  const { community, program, cohort } = of;
  const { showToast } = useAppData();
  const { show, load, say } = useCohortActs(community);
  const [asks, setAsks] = useState<'reopen' | 'hosts' | 'delete' | null>(null);
  const [isClosing, setIsClosing] = useState(false);
  const at = [community.cuid, program.cuid, cohort.cuid] as const;
  const api = knowiiApiClient.communities.cohorts;
  const isDraft = cohort.state === 'draft';
  const isClosed = cohort.state === 'closed';
  const isOver = cohort.phase === 'ended';
  const opened = steps.check?.opened_spaces ?? [];
  const done = () => setAsks(null);

  const close = async () => {
    setIsClosing(true);
    const result = await api.close(...at);
    setIsClosing(false);
    if (result.ok) {
      show(result.data, WORDS.isClosed);
    } else {
      showToast({ severity: 'error', summary: result.message });
    }
  };
  return (
    <div className="flex flex-col gap-4">
      {!isDraft && !isOver && (
        <>
          <CohortPart title={WORDS.entry}>
            <p>{WORDS.entryIs(cohort)}</p>
            {/* One button for both, so it keeps the focus */}
            {(!isClosed || canLetIn) && (
              <div>
                <Button variant="secondary" loading={isClosing} onClick={() => (isClosed ? setAsks('reopen') : void close())}>
                  {isClosed ? WORDS.reopen : WORDS.close}
                </Button>
              </div>
            )}
          </CohortPart>
          <CohortPart title={WORDS.steps}>
            <OpenSteps {...of} steps={steps} />
            {opened.length > 0 && <p>{WORDS.opened(opened.map(({ name }) => name))}</p>}
          </CohortPart>
        </>
      )}
      <CohortPart title={WORDS.settings}>
        <p>{WORDS.settingsText}</p>
        <div>
          <LinkButton variant="secondary" href={editHref}>
            {WORDS.changeSettings}
          </LinkButton>
        </div>
      </CohortPart>
      <CohortPart title={COHORT_WORDS.hostsTitle(cohort.hosts.length)}>
        {cohort.hosts.length === 0 ? <p>{COHORT_WORDS.hosts([])}</p> : <NameList people={cohort.hosts} />}
        {canManage ? (
          canLetIn && (
            <div>
              <Button variant="secondary" onClick={() => setAsks('hosts')}>
                {WORDS.changeHosts}
              </Button>
            </div>
          )
        ) : (
          <p className="text-sm text-muted">{WORDS.whoNamesHosts}</p>
        )}
      </CohortPart>
      {canManage && (
        <CohortPart title={WORDS.delete}>
          <p>{WORDS.deleteAbout}</p>
          <div>
            <Button variant="danger" onClick={() => setAsks('delete')}>
              {WORDS.delete}
            </Button>
          </div>
        </CohortPart>
      )}

      <ConfirmDialog
        open={asks === 'reopen'}
        onClose={done}
        title={WORDS.openTitle(cohort.title)}
        description={WORDS.reopenText}
        confirmLabel={WORDS.openIt}
        confirmVariant="primary"
        cancelLabel={WORDS.notYet}
        onConfirm={async () => {
          const result = await api.open(...at);
          if (!result.ok) {
            return result.message;
          }
          done();
          show(result.data, WORDS.isOpen);
          return undefined;
        }}
      />
      <MembersDialog
        open={asks === 'hosts'}
        onClose={done}
        communityCuid={community.cuid}
        title={WORDS.hosts}
        description={WORDS.hostsText(isDraft)}
        label={() => WORDS.changeHosts}
        start={cohort.hosts}
        max={MAX_HOSTS_PER_COHORT}
        saveLabel={() => WORDS.save}
        onSave={async (hosts) => {
          const result = await api.setHosts(
            ...at,
            hosts.map(({ cuid }) => cuid),
          );
          if (!result.ok) {
            return result.message;
          }
          done();
          say(WORDS.hostsSaved);
          load();
          return undefined;
        }}
      />
      <ConfirmDialog
        open={asks === 'delete'}
        onClose={done}
        title={WORDS.deleteTitle(cohort.title)}
        description={WORDS.deleteText(cohort.people_count ?? 0, cohort.kept_count ?? 0)}
        cannotBeUndone
        confirmLabel={WORDS.delete}
        onConfirm={async () => {
          const result = await api.remove(...at);
          if (!result.ok) {
            return result.message;
          }
          const href = route(PROGRAM_URL, { communitySlug: community.slug, programSlug: program.slug });
          leaveGonePage({ href, words: WORDS.deleted(cohort.title), showToast });
          return undefined;
        }}
      />
    </div>
  );
}

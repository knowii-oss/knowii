import { useState } from 'react';
import type { Community, CommunityJoinPolicy, PlanNotice } from '@knowii/common';
import { COMMUNITY_OPEN_JOIN_DESCRIPTION, knowiiApiClient } from '@knowii/common';
import { FaDoorOpen } from 'react-icons/fa6';
import { Card, CardBody, CardHeader, cn, ConfirmDialog, Radio, SaveStatus, useInstantSave } from '@/Components/ui';
import { JoinPauseControl } from './JoinPauseControl';
import { PLAN_REFUSAL_WORDS, planNoticeOf } from './plan-refusal-words';
import { PlanRefusal, PlanRefusalAlert } from './PlanRefusal';
import { usePlanRefusal } from './use-plan-refusal';

export interface JoinPolicySettingProps {
  community: Community;
  onSaved?: (community: Community) => void;
  /**
   * The plan of the community does not give "By invitation" (#1910): a community that is by invitation keeps it, and an open one stays
   * open
   */
  closed?: PlanNotice | undefined;
  /**
   * The page is older than the end of a plan: it reads what the plan gives again
   */
  onRefusedByPlan?: () => void;
}

const PLAN_ID = 'join-policy-plan';

const OPTIONS: Array<{ value: CommunityJoinPolicy; name: string; description: string }> = [
  { value: 'invitation', name: 'By invitation', description: 'People join when the team invites them.' },
  { value: 'open', name: 'Open', description: COMMUNITY_OPEN_JOIN_DESCRIPTION },
];

/**
 * Who can join the community (#1486): the owner and the admins choose between "By invitation" (the default) and
 * "Open". A person whom a manager removed cannot join again by themselves, even when it is open. Saved at once, with
 * its status (#1569). "Open" lets anyone with an account in, so a question asks first, and nothing is saved before the
 * yes; "By invitation" saves at once.
 *
 * Under the choice, "Nobody new for 7 days" (#1910): it stops the invite links too, so it is there for both choices.
 *
 * On a plan without "By invitation" (#1910), an open community reads why the choice is off, and one by invitation reads in the question
 * that there is no way back.
 */
export function JoinPolicySetting({ community, onSaved, closed, onRefusedByPlan }: JoinPolicySettingProps) {
  const setting = useInstantSave<CommunityJoinPolicy>(community.join_policy ?? 'invitation');
  const [refused, setRefused] = usePlanRefusal(closed !== undefined);
  // A person reads a refusal of the plan once, at the choice, and never in the status
  const [isOfPlan, setIsOfPlan] = useState(false);
  const isInvitationOff = closed !== undefined && setting.value === 'open';
  const hasPlanWords = isInvitationOff || refused !== null;
  // The question "Open this community to anyone with an account?" is open
  const [asking, setAsking] = useState(false);

  const save = async (value: CommunityJoinPolicy) => {
    setRefused(null);
    setIsOfPlan(false);
    const result = await setting.save(value, () => knowiiApiClient.communities.updateJoinPolicy(community.cuid, value));
    if (result?.ok) {
      onSaved?.(result.data);
    } else if (result) {
      const ofPlan = planNoticeOf(result);
      setRefused(ofPlan);
      setIsOfPlan(ofPlan !== null);
      if (ofPlan !== null) {
        onRefusedByPlan?.();
      }
    }
  };

  const change = (value: CommunityJoinPolicy) => {
    if (setting.busy || value === setting.value || (value === 'invitation' && isInvitationOff)) {
      return;
    }
    if (value === 'open') {
      setAsking(true);
      return;
    }
    void save(value);
  };

  const open = () => {
    setAsking(false);
    void save('open');
  };

  return (
    <Card as="section" aria-labelledby="join-policy-title">
      <CardHeader title={<span id="join-policy-title">Who can join</span>} icon={<FaDoorOpen aria-hidden="true" />} />
      <CardBody>
        <fieldset className="flex flex-col gap-4" aria-busy={setting.busy}>
          <legend className="sr-only">Who can join this community</legend>
          {OPTIONS.map((option) => {
            const isOff = option.value === 'invitation' && isInvitationOff;
            return (
              <label key={option.value} className={cn('flex items-start gap-3', isOff ? 'cursor-not-allowed' : 'cursor-pointer')}>
                <Radio
                  name="join_policy"
                  value={option.value}
                  checked={setting.value === option.value}
                  onChange={() => change(option.value)}
                  aria-disabled={isOff || undefined}
                  aria-describedby={`join-policy-${option.value}-hint${option.value === 'invitation' && hasPlanWords ? ` ${PLAN_ID}` : ''}`}
                />
                <span>
                  <span className={cn('font-bold', isOff && 'text-muted')}>{option.name}</span>
                  <span id={`join-policy-${option.value}-hint`} className="block text-sm text-muted">
                    {option.description}
                  </span>
                </span>
              </label>
            );
          })}
        </fieldset>
        {isInvitationOff && refused === null ? (
          <PlanRefusal notice={closed} id={PLAN_ID} className="mt-4" />
        ) : (
          <PlanRefusalAlert notice={refused} id={PLAN_ID} className="mt-4" />
        )}
        <SaveStatus state={isOfPlan ? { status: 'idle' } : setting.saveState} />
        <JoinPauseControl community={community} onSaved={onSaved} />
      </CardBody>

      {/* Cancel, Escape and a click outside keep "By invitation"; the dialog gives the focus back to the choice */}
      <ConfirmDialog
        open={asking}
        onClose={() => setAsking(false)}
        title="Open this community to anyone with an account?"
        description={`${community.joins_paused_until === undefined ? 'Anyone with an account can then join' : 'After the pause, anyone with an account can join'} without an invitation. ${
          closed === undefined ? 'If you change it back later, the people who joined stay members.' : PLAN_REFUSAL_WORDS.noWayBack
        }`}
        confirmLabel="Open the community"
        confirmVariant="primary"
        onConfirm={open}
      />
    </Card>
  );
}

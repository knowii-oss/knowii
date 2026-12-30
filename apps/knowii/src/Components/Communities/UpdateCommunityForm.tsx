import { useEffect, useRef, useState } from 'react';
import { Controller, useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import type { Community, CommunityVisibility, NewCommunity, PlanNotice } from '@knowii/common';
import {
  COMMUNITY_VISIBILITY_DESCRIPTIONS,
  communityVisibilityOptions,
  DEFAULT_TEXTAREA_ROWS,
  knowiiApiClient,
  newCommunitySchema,
  useAppData,
} from '@knowii/common';
import { FaCircleInfo } from 'react-icons/fa6';
import {
  Button,
  Card,
  CardBody,
  CardHeader,
  ConfirmDialog,
  InputError,
  InputLabel,
  SegmentedControl,
  Textarea,
  TextInput,
  useFocusOnRefusal,
} from '@/Components/ui';
import { LeaveGuard } from '@/Components/LeaveGuard/LeaveGuard';
import CommunityIcon from './CommunityIcon';
import { CommunityNameStatus } from './CommunityNameStatus';
import { PLAN_REFUSAL_WORDS, planNoticeOf } from './plan-refusal-words';
import { PlanRefusal, PlanRefusalAlert } from './PlanRefusal';
import { useCommunityNameAvailability } from './use-community-name-availability';
import { usePlanRefusal } from './use-plan-refusal';
import { refusalBesideFields } from '@/refusal-words';

export interface UpdateCommunityFormProps {
  community: Community;
  onSaved?: (community: Community) => void;
  /**
   * The plan of the community has no private community (#1910): a private one stays private, and a public one stays public
   */
  closed?: PlanNotice | undefined;
  /**
   * The page is older than the end of a plan: it reads what the plan gives again
   */
  onRefusedByPlan?: () => void;
}

const PLAN_ID = 'community-visibility-plan';

// A shared community moves between private and public; a personal community stays personal (#1129)
const sharedVisibilityOptions = communityVisibilityOptions
  .filter((option) => option.visibility !== 'personal')
  .map((option) => ({ value: option.visibility, label: option.name, icon: <CommunityIcon visibility={option.visibility} /> }));

const FIELDS = ['name', 'description', 'visibility'] as const;

/**
 * The details of a community, changed by its owner (#1129). The address (slug) of the community stays the same.
 *
 * On a plan without private communities (#1910), a public community reads why "Private" is off, and a private one gets a question before
 * it becomes public: there is no way back.
 */
export function UpdateCommunityForm({ community, onSaved, closed, onRefusedByPlan }: UpdateCommunityFormProps) {
  const { showToast } = useAppData();
  const values = { name: community.name, description: community.description, visibility: community.visibility };
  const form = useForm<NewCommunity>({ resolver: zodResolver(newCommunitySchema), defaultValues: values });
  const { errors } = form.formState;

  // A personal community never takes a name, and the current name stays available to its community (ADR 0033)
  const name = form.watch('name');
  const nameStatus = useCommunityNameAvailability(
    name,
    community.visibility !== 'personal' && name.trim() !== community.name,
    community.cuid,
  );
  const nameBlocked = nameStatus === 'checking' || nameStatus === 'taken';

  // Another manager saved the details: the fields follow, but not one that the person changed and did not save
  useEffect(() => {
    form.reset(
      { name: community.name, description: community.description, visibility: community.visibility },
      { keepDirtyValues: true, keepErrors: true },
    );
  }, [community.name, community.description, community.visibility, form]);

  const { fields, refused } = useFocusOnRefusal<HTMLFormElement>();

  const [refusedByPlan, setRefusedByPlan] = usePlanRefusal(closed !== undefined);
  const isPrivateOff = closed !== undefined && community.visibility === 'public';
  const hasPlanWords = isPrivateOff || refusedByPlan !== null;
  // The question "Make this community public?" is open
  const [asking, setAsking] = useState(false);
  const isConfirmed = useRef(false);

  const send = async (data: NewCommunity) => {
    setRefusedByPlan(null);
    const result = await knowiiApiClient.communities.update(community.cuid, data);
    if (!result.ok) {
      const ofPlan = planNoticeOf(result);
      setRefusedByPlan(ofPlan);
      refused();
      if (ofPlan !== null) {
        // The words are at the choice: the field shows no error of its own
        onRefusedByPlan?.();
        return;
      }
      const beside = refusalBesideFields(result, FIELDS, form.setError);
      if (beside !== null) {
        showToast({ severity: 'error', summary: beside });
      }
      return;
    }
    form.reset({ name: result.data.name, description: result.data.description, visibility: result.data.visibility });
    showToast({ severity: 'success', summary: 'Community details saved' });
    onSaved?.(result.data);
  };

  const onSubmit = form.handleSubmit(async (data) => {
    if (closed !== undefined && community.visibility === 'private' && data.visibility === 'public') {
      // The focus comes back to the choice, which is always there: "Save" is off again after the save
      fields.current?.querySelector<HTMLElement>('input[type="radio"]:checked')?.focus();
      // Each question needs its own yes, also one that opens while the one of before fades
      isConfirmed.current = false;
      setAsking(true);
      return;
    }
    await send(data);
  });

  const makePublic = () => {
    isConfirmed.current = true;
    setAsking(false);
  };

  // The form is sent when the question is gone: a refusal then gives the focus to its field, and the dialog does not take it back
  const afterQuestion = () => {
    if (isConfirmed.current) {
      void form.handleSubmit(send)();
    }
  };

  return (
    <Card aria-labelledby="community-details-title">
      <CardHeader title={<span id="community-details-title">Community details</span>} icon={<FaCircleInfo aria-hidden="true" />} />
      <CardBody>
        <LeaveGuard when={form.formState.isDirty && !form.formState.isSubmitting} />
        <form ref={fields} onSubmit={onSubmit} noValidate className="flex flex-col gap-4">
          <div>
            <InputLabel htmlFor="community-name">Name</InputLabel>
            <Controller
              name="name"
              control={form.control}
              render={({ field }) => (
                <TextInput
                  id="community-name"
                  wrapperClassName="mt-1"
                  {...field}
                  required
                  invalid={!!errors.name || nameStatus === 'taken'}
                  aria-describedby={
                    errors.name
                      ? 'community-name-error community-name-status community-name-hint'
                      : 'community-name-status community-name-hint'
                  }
                />
              )}
            />
            <CommunityNameStatus id="community-name-status" status={nameStatus} />
            <p id="community-name-hint" className="mt-1 text-xs text-muted">
              The address of the community stays the same, so links keep working.
            </p>
            <InputError id="community-name-error" className="mt-2" message={errors.name?.message} />
          </div>

          <div>
            <InputLabel htmlFor="community-description">Description</InputLabel>
            <Controller
              name="description"
              control={form.control}
              render={({ field }) => (
                <Textarea
                  id="community-description"
                  wrapperClassName="mt-1"
                  {...field}
                  rows={DEFAULT_TEXTAREA_ROWS}
                  invalid={!!errors.description}
                  aria-describedby={errors.description ? 'community-description-error' : undefined}
                />
              )}
            />
            <InputError id="community-description-error" className="mt-2" message={errors.description?.message} />
          </div>

          <div data-invalid={!!errors.visibility || refusedByPlan !== null || undefined}>
            <InputLabel id="community-visibility-label">Visibility</InputLabel>
            {community.visibility === 'personal' ? (
              <p className="mt-1 text-sm text-muted">
                {COMMUNITY_VISIBILITY_DESCRIPTIONS.personal} It cannot become a shared community: create one from Home.
              </p>
            ) : (
              <Controller
                name="visibility"
                control={form.control}
                render={({ field }) => (
                  <SegmentedControl<CommunityVisibility>
                    aria-labelledby="community-visibility-label"
                    className="mt-1"
                    name={field.name}
                    options={sharedVisibilityOptions.map((option) =>
                      hasPlanWords && option.value === 'private' ? { ...option, ariaDisabled: isPrivateOff, describedBy: PLAN_ID } : option,
                    )}
                    value={field.value}
                    onChange={(value) => {
                      setRefusedByPlan(null);
                      field.onChange(value);
                    }}
                    onBlur={field.onBlur}
                    description={COMMUNITY_VISIBILITY_DESCRIPTIONS[field.value]}
                  />
                )}
              />
            )}
            <InputError className="mt-2" message={errors.visibility?.message} />
            {/* The refusal first: it says that nothing was saved, also when the notice of the page came before the press */}
            {isPrivateOff && refusedByPlan === null ? (
              <PlanRefusal notice={closed} id={PLAN_ID} inForm className="mt-3" />
            ) : (
              <PlanRefusalAlert notice={refusedByPlan} id={PLAN_ID} className="mt-3" />
            )}
          </div>

          <div className="flex justify-end">
            <Button type="submit" disabled={!form.formState.isDirty || nameBlocked} loading={form.formState.isSubmitting}>
              Save
            </Button>
          </div>
        </form>
      </CardBody>

      {/* Cancel, Escape and a click outside save nothing, and the choice stays as the person made it */}
      <ConfirmDialog
        open={asking}
        onClose={() => setAsking(false)}
        onAfterClose={afterQuestion}
        title="Make this community public?"
        description={PLAN_REFUSAL_WORDS.noWayBack}
        confirmLabel="Make it public"
        confirmVariant="primary"
        onConfirm={makePublic}
      />
    </Card>
  );
}

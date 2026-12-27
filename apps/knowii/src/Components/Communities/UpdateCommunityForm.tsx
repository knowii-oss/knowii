import { useEffect } from 'react';
import { Controller, useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import type { Community, CommunityVisibility, NewCommunity } from '@knowii/common';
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
  InputError,
  InputLabel,
  SegmentedControl,
  Textarea,
  TextInput,
  useFocusOnRefusal,
} from '@/Components/ui';
import CommunityIcon from './CommunityIcon';
import { CommunityNameStatus } from './CommunityNameStatus';
import { useCommunityNameAvailability } from './use-community-name-availability';

export interface UpdateCommunityFormProps {
  community: Community;
  onSaved?: (community: Community) => void;
}

// A shared community moves between private and public; a personal community stays personal (#1129)
const sharedVisibilityOptions = communityVisibilityOptions
  .filter((option) => option.visibility !== 'personal')
  .map((option) => ({ value: option.visibility, label: option.name, icon: <CommunityIcon visibility={option.visibility} /> }));

const FIELDS = ['name', 'description', 'visibility'] as const;

/**
 * The details of a community, changed by its owner (#1129). The address (slug) of the community stays the same.
 */
export function UpdateCommunityForm({ community, onSaved }: UpdateCommunityFormProps) {
  const { showToast } = useAppData();
  const values = { name: community.name, description: community.description, visibility: community.visibility };
  const form = useForm<NewCommunity>({ resolver: zodResolver(newCommunitySchema), defaultValues: values });
  const { errors } = form.formState;
  // Not isDirty: it is false after a reset that keeps the changed fields
  const hasChanges = Object.keys(form.formState.dirtyFields).length > 0;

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

  const onSubmit = form.handleSubmit(async (data) => {
    const result = await knowiiApiClient.communities.update(community.cuid, data);
    if (!result.ok) {
      let fieldError = false;
      for (const [field, messages] of Object.entries(result.errors)) {
        const known = FIELDS.find((name) => name === field);
        if (known && messages[0]) {
          form.setError(known, { message: messages[0] });
          fieldError = true;
        }
      }
      if (fieldError) {
        refused();
      } else {
        showToast({ severity: 'error', summary: result.message });
      }
      return;
    }
    form.reset({ name: result.data.name, description: result.data.description, visibility: result.data.visibility });
    showToast({ severity: 'success', summary: 'Community details saved' });
    onSaved?.(result.data);
  });

  return (
    <Card aria-labelledby="community-details-title">
      <CardHeader title={<span id="community-details-title">Community details</span>} icon={<FaCircleInfo aria-hidden="true" />} />
      <CardBody>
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

          <div data-invalid={!!errors.visibility || undefined}>
            <InputLabel id="community-visibility-label">Visibility</InputLabel>
            {community.visibility === 'personal' ? (
              <p className="mt-1 text-sm text-muted">Personal. A personal community stays personal.</p>
            ) : (
              <Controller
                name="visibility"
                control={form.control}
                render={({ field }) => (
                  <SegmentedControl<CommunityVisibility>
                    aria-labelledby="community-visibility-label"
                    className="mt-1"
                    name={field.name}
                    options={sharedVisibilityOptions}
                    value={field.value}
                    onChange={field.onChange}
                    onBlur={field.onBlur}
                    description={COMMUNITY_VISIBILITY_DESCRIPTIONS[field.value]}
                  />
                )}
              />
            )}
            <InputError className="mt-2" message={errors.visibility?.message} />
          </div>

          <div className="flex justify-end">
            <Button type="submit" disabled={!hasChanges || nameBlocked} loading={form.formState.isSubmitting}>
              Save
            </Button>
          </div>
        </form>
      </CardBody>
    </Card>
  );
}

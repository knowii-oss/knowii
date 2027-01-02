import { useCallback, useEffect, useState } from 'react';
import { Controller, useForm, useWatch } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import type { CommunityResource, NewCommunityResource, ResourceLevel, ResourceType, Space } from '@knowii/common';
import {
  DEFAULT_TEXTAREA_ROWS,
  knowiiApiClient,
  MAX_LENGTH_COMMUNITY_RESOURCE_DESCRIPTION,
  MAX_LENGTH_COMMUNITY_RESOURCE_NAME,
  newCommunityResourceSchema,
  resourceLevelSchemaOptions,
  resourceTypeSchemaOptions,
  startTextKey,
  useAppData,
} from '@knowii/common';
import { PRODUCT_ICONS } from '@/Components/product-icons';
import { AudienceNotice } from '@/Components/Spaces/AudienceNotice';
import type { Readers } from '@/Components/Spaces/readers';
import {
  Button,
  Checkbox,
  cn,
  Dialog,
  DialogCloseButton,
  InputError,
  InputLabel,
  Select,
  Textarea,
  TextInput,
  useFocusOnRefusal,
} from '@/Components/ui';
import { refusalBesideFields } from '@/refusal-words';

const levelOptions = resourceLevelSchemaOptions.map((option) => ({ value: option.level, label: option.name, icon: option.icon }));

const typeOptions: Array<{ value: ResourceType | ''; label: string }> = [
  { value: '', label: 'Detect it from the page' },
  ...resourceTypeSchemaOptions.map((option) => ({ value: option.type, label: option.name })),
];

const EMPTY_FORM: NewCommunityResource = { url: '', name: '', description: '', level: 'unknown', type: '', capture: true };

interface CreateResourceDialogProps {
  open: boolean;
  communityCuid: string;
  // The resources space that receives the resource (ADR 0015)
  space: Space;
  /**
   * Who can read the text now (`readersOf`). Null: not known, and the form says nothing
   */
  readers: Readers | null;
  onClose: () => void;
  onResourceCreated: (newResource: CommunityResource) => void;
  /**
   * An earlier try is saved with other words (#1981): its cuid. The form stays open
   */
  onSavedBefore?: (resourceCuid: string) => void;
}

/**
 * Add a web article to a resources space. The server fetches the page (title, description, cover image, readable
 * content), which takes a few seconds (#1131). "Keep only the link" (#1294) adds it without any request to the site.
 */
export function CreateResourceDialog({
  open,
  communityCuid,
  space,
  readers,
  onClose,
  onResourceCreated,
  onSavedBefore,
}: CreateResourceDialogProps) {
  const { showToast } = useAppData();
  const form = useForm<NewCommunityResource>({
    resolver: zodResolver(newCommunityResourceSchema),
    defaultValues: EMPTY_FORM,
    mode: 'onTouched',
  });

  const [key] = useState({ value: '' });
  const startAgain = useCallback(() => {
    form.reset(EMPTY_FORM);
    startTextKey(key);
  }, [form, key]);

  useEffect(() => {
    if (open) {
      startAgain();
    }
  }, [open, startAgain]);

  const capture = useWatch({ control: form.control, name: 'capture' }) !== false;

  const { fields, refused } = useFocusOnRefusal<HTMLFormElement>();

  const onSubmit = form.handleSubmit(async (data) => {
    const result = await knowiiApiClient.resources.create(communityCuid, space.cuid, data, key);

    if (result.ok) {
      showToast({
        severity: 'success',
        summary: 'Resource added',
        detail: data.capture === false ? 'Knowii keeps only the link.' : 'Knowii saves a copy of the page now.',
      });
      onResourceCreated(result.data);
      onClose();
      return;
    }

    if (result.savedCuid !== undefined) {
      onSavedBefore?.(result.savedCuid);
    }
    // Validation errors go next to their field; business errors (video URL, duplicate) in the toast
    const beside = refusalBesideFields(result, ['url', 'name', 'type', 'level', 'description'], form.setError);
    refused();
    if (beside !== null) {
      showToast({ severity: 'error', summary: beside });
    }
  });

  const errors = form.formState.errors;
  const submitting = form.formState.isSubmitting;

  return (
    <Dialog
      open={open}
      onClose={onClose}
      // Escape, a click outside and "Cancel" ask before they lose the text (#1563)
      hasUnsavedChanges={form.formState.isDirty && !submitting}
      sending={submitting}
      size="lg"
      title={
        <>
          <PRODUCT_ICONS.resource aria-hidden="true" />
          Add a resource
        </>
      }
      description={
        capture
          ? `Share a link in ${space.name}. Knowii then reads the page to get its title, summary, cover image and article.`
          : `Share a link in ${space.name}. Knowii does not open the page.`
      }
      footer={
        <>
          <Button variant="ghost" onClick={startAgain} disabled={submitting}>
            Reset
          </Button>
          <DialogCloseButton>Cancel</DialogCloseButton>
          <Button type="submit" form="resource-form" loading={submitting}>
            {submitting && capture ? 'Reading the page…' : 'Add'}
          </Button>
        </>
      }
    >
      <form ref={fields} id="resource-form" onSubmit={onSubmit} noValidate className="flex flex-col gap-4">
        <div>
          <InputLabel htmlFor="resource-url">Link</InputLabel>
          <Controller
            name="url"
            control={form.control}
            render={({ field }) => (
              <TextInput
                id="resource-url"
                type="url"
                wrapperClassName="mt-1"
                {...field}
                onChange={(event) => {
                  field.onChange(event);
                  if (event.target.value.trim() === '') {
                    // What the person adds after that is another resource
                    startTextKey(key);
                  }
                }}
                autoFocus
                required
                placeholder="https://"
                invalid={!!errors.url}
                aria-describedby={errors.url ? 'resource-url-error' : undefined}
              />
            )}
          />
          <InputError id="resource-url-error" className="mt-2" message={errors.url?.message} />
        </div>

        <Controller
          name="capture"
          control={form.control}
          render={({ field }) => (
            <label className="flex cursor-pointer items-start gap-2 text-sm">
              <Checkbox
                name="resource-link-only"
                className="mt-0.5"
                checked={field.value === false}
                onChange={(event) => field.onChange(!event.target.checked)}
                aria-describedby="resource-link-only-hint"
              />
              <span>
                <span className="font-bold">Keep only the link</span>
                <span id="resource-link-only-hint" className="block text-xs text-muted">
                  Knowii does not open the page: no title, image or article. Use it for pages behind a sign-in or sites that block bots. You
                  can save a copy of the page later.
                </span>
              </span>
            </label>
          )}
        />

        <div>
          <InputLabel htmlFor="resource-name">Name in this community (optional)</InputLabel>
          <Controller
            name="name"
            control={form.control}
            render={({ field }) => (
              <TextInput
                id="resource-name"
                wrapperClassName="mt-1"
                {...field}
                maxLength={MAX_LENGTH_COMMUNITY_RESOURCE_NAME}
                invalid={!!errors.name}
                aria-describedby={errors.name ? 'resource-name-error resource-name-hint' : 'resource-name-hint'}
              />
            )}
          />
          <p id="resource-name-hint" className="mt-1 text-xs text-muted">
            {capture
              ? 'Leave it empty to use the title of the page. The article keeps its own title.'
              : 'Leave it empty to use a name made from the address.'}
          </p>
          <InputError id="resource-name-error" className="mt-2" message={errors.name?.message} />
        </div>

        <div>
          <InputLabel htmlFor="resource-type">Type</InputLabel>
          <Controller
            name="type"
            control={form.control}
            render={({ field }) => (
              <Select<ResourceType | ''>
                id="resource-type"
                className="mt-1"
                options={typeOptions}
                value={field.value ?? ''}
                onChange={field.onChange}
                invalid={!!errors.type}
              />
            )}
          />
          <InputError className="mt-2" message={errors.type?.message} />
        </div>

        <div>
          <InputLabel htmlFor="resource-level">Level</InputLabel>
          <Controller
            name="level"
            control={form.control}
            render={({ field }) => (
              <Select<ResourceLevel>
                id="resource-level"
                className="mt-1"
                options={levelOptions}
                value={field.value}
                onChange={field.onChange}
                invalid={!!errors.level}
              />
            )}
          />
          <InputError className="mt-2" message={errors.level?.message} />
        </div>

        <div>
          <InputLabel htmlFor="resource-description">Why it is useful (optional)</InputLabel>
          <AudienceNotice id="resource-description-readers" readers={readers} />
          <Controller
            name="description"
            control={form.control}
            render={({ field }) => (
              <Textarea
                id="resource-description"
                wrapperClassName="mt-1"
                {...field}
                value={field.value ?? ''}
                rows={DEFAULT_TEXTAREA_ROWS}
                maxLength={MAX_LENGTH_COMMUNITY_RESOURCE_DESCRIPTION}
                invalid={!!errors.description}
                aria-describedby={
                  cn(errors.description && 'resource-description-error', readers && 'resource-description-readers') || undefined
                }
              />
            )}
          />
          <InputError id="resource-description-error" className="mt-2" message={errors.description?.message} />
        </div>
      </form>
    </Dialog>
  );
}

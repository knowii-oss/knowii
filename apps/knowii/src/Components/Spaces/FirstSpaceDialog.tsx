import { useRef, useState } from 'react';
import { Controller, useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { router } from '@inertiajs/react';
import type { PlanNotice, Space } from '@knowii/common';
import { firstPostingPolicy, knowiiApiClient, SPACE_TYPE_LABELS, SPACE_TYPES, spaceFormSchema, useAppData } from '@knowii/common';
import { Button, Dialog, DialogCloseButton, InputError, InputLabel, Radio, TextInput } from '@/Components/ui';
import type { FirstSpaceType } from '@/Components/Communities/first-steps-words';
import { FIRST_SPACE_NAMES, FIRST_STEPS_WORDS, PERSONAL_FIRST_SPACE_NAMES } from '@/Components/Communities/first-steps-words';
import { planNoticeOf } from '@/Components/Communities/plan-refusal-words';
import { PlanRefusalAlert } from '@/Components/Communities/PlanRefusal';
import { refusalBesideFields } from '@/refusal-words';

const WORDS = FIRST_STEPS_WORDS.firstSpace;
const TYPES = SPACE_TYPES.filter((type): type is FirstSpaceType => type !== 'link');

const firstSpaceSchema = spaceFormSchema.pick({ name: true }).extend({ type: spaceFormSchema.shape.type.exclude(['link']) });

interface FirstSpaceForm {
  name: string;
  type: FirstSpaceType;
}

export interface FirstSpaceDialogProps {
  open: boolean;
  communityCuid: string;
  /**
   * A personal community: other names, and pages first
   */
  personal: boolean;
  /**
   * The address of the page of the new space: it opens at once
   */
  spaceHref: (space: Space) => string;
  onClose: () => void;
  /**
   * The plan of the community gives no space (#1910): the page behind the dialog is older than that
   */
  onRefusedByPlan: () => void;
}

/**
 * The first space of a community (#1575): what it is for and its name, both filled in, so that Enter is enough. The type comes
 * first: it cannot change later. The server chooses the space group, or makes it. Everything else has the default of a new
 * space and can change in the settings.
 */
export function FirstSpaceDialog({ open, communityCuid, personal, spaceHref, onClose, onRefusedByPlan }: FirstSpaceDialogProps) {
  const { showToast } = useAppData();
  const names = personal ? PERSONAL_FIRST_SPACE_NAMES : FIRST_SPACE_NAMES;
  const firstType: FirstSpaceType = personal ? 'pages' : 'discussion';
  const initialValues = { type: firstType, name: names[firstType] };
  const form = useForm<FirstSpaceForm>({ resolver: zodResolver(firstSpaceSchema), defaultValues: initialValues });
  const { errors, dirtyFields } = form.formState;
  // From the press until the page of the space is there: a second Enter makes no second space
  const isCreating = useRef(false);
  const [busy, setBusy] = useState(false);
  // The plan of the community gives no space (#1910): it changed since the page was read, or another person took the last place
  const [closed, setClosed] = useState<PlanNotice | null>(null);

  const settle = () => {
    isCreating.current = false;
    setBusy(false);
  };

  const create = async ({ name, type }: FirstSpaceForm) => {
    if (isCreating.current) {
      return;
    }
    isCreating.current = true;
    setBusy(true);
    setClosed(null);
    const result = await knowiiApiClient.communities.spaces.create(communityCuid, {
      name,
      description: '',
      emoji: '',
      type,
      visibility: 'members',
      posting_policy: firstPostingPolicy(type, personal),
    });
    if (!result.ok) {
      settle();
      const ofPlan = planNoticeOf(result);
      if (ofPlan !== null) {
        setClosed(ofPlan);
        onRefusedByPlan();
        return;
      }
      const beside = refusalBesideFields(result, ['name'], form.setError);
      if (beside !== null) {
        showToast({ severity: 'error', summary: beside });
      }
      return;
    }
    router.visit(spaceHref(result.data), {
      onFinish: () => {
        settle();
        onClose();
      },
    });
  };

  const chooseType = (type: FirstSpaceType) => {
    form.setValue('type', type);
    if (!dirtyFields.name) {
      form.resetField('name', { defaultValue: names[type] });
    }
  };

  return (
    <Dialog
      open={open}
      onClose={() => {
        if (!isCreating.current) {
          onClose();
        }
      }}
      onAfterClose={() => {
        form.reset(initialValues);
        setClosed(null);
      }}
      hasUnsavedChanges={dirtyFields.name === true && !busy}
      title={WORDS.title}
      footer={
        <>
          <DialogCloseButton>Cancel</DialogCloseButton>
          <Button type="submit" form="first-space-form" loading={busy}>
            {WORDS.submit}
          </Button>
        </>
      }
    >
      <form id="first-space-form" onSubmit={(event) => void form.handleSubmit(create)(event)} noValidate className="flex flex-col gap-5">
        <Controller
          name="type"
          control={form.control}
          render={({ field }) => (
            <fieldset aria-describedby="first-space-type-help">
              <legend className="text-sm font-bold text-primary">{WORDS.type}</legend>
              <p id="first-space-type-help" className="mt-1 text-xs text-muted">
                {WORDS.typeHelp}
              </p>
              <div className="mt-2 flex flex-col">
                {TYPES.map((type) => (
                  <label key={type} className="flex min-h-11 cursor-pointer items-center gap-3 rounded-lg px-2 py-1.5 hover:bg-overlay/5">
                    <Radio
                      name={field.name}
                      value={type}
                      checked={field.value === type}
                      // The choice that is made has the focus: a name with the focus opens the keyboard of a phone over the choices
                      autoFocus={field.value === type}
                      onChange={() => chooseType(type)}
                      onBlur={field.onBlur}
                    />
                    <span aria-hidden="true" className="w-6 shrink-0 text-center">
                      {SPACE_TYPE_LABELS[type].emoji}
                    </span>
                    <span className="min-w-0 text-sm">
                      <span className="font-bold">{SPACE_TYPE_LABELS[type].name}</span>{' '}
                      <span className="block text-muted">{SPACE_TYPE_LABELS[type].description}</span>
                    </span>
                  </label>
                ))}
              </div>
            </fieldset>
          )}
        />
        <div>
          <InputLabel htmlFor="first-space-name">{WORDS.name}</InputLabel>
          <Controller
            name="name"
            control={form.control}
            render={({ field }) => (
              <TextInput
                id="first-space-name"
                wrapperClassName="mt-1"
                {...field}
                required
                invalid={!!errors.name}
                aria-describedby={errors.name ? 'first-space-name-error' : undefined}
                // The first letter replaces the suggestion
                onFocus={(event) => {
                  if (!dirtyFields.name) {
                    event.target.select();
                  }
                }}
              />
            )}
          />
          <InputError id="first-space-name-error" className="mt-2" message={errors.name?.message} />
        </div>
        <PlanRefusalAlert notice={closed} />
      </form>
    </Dialog>
  );
}

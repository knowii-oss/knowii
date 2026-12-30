import { Controller, useForm, useWatch } from 'react-hook-form';
import { router } from '@inertiajs/react';
import { useRoute } from 'ziggy-js';
import { zodResolver } from '@hookform/resolvers/zod';

import type { NewCommunity, NewSharedCommunity, Community, CommunityVisibility } from '@knowii/common';
import {
  COMMUNITY_URL,
  COMMUNITY_VISIBILITY_DESCRIPTIONS,
  communityVisibilityOptions,
  OPEN_COMMUNITY,
  newCommunitySchema,
  knowiiApiClient,
  MIN_ACTION_TIME,
  sleep,
  useAppData,
  useTypedPage,
  DEFAULT_TEXTAREA_ROWS,
  DPA_URL,
} from '@knowii/common';
import { useRef, useState } from 'react';
import CommunityIcon from './CommunityIcon';
import { CommunityNameStatus } from './CommunityNameStatus';
import { planNoticeOf } from './plan-refusal-words';
import { useCommunityNameAvailability } from './use-community-name-availability';
import { Button, Dialog, DialogCloseButton, InputError, InputLabel, SegmentedControl, Spinner, Textarea, TextInput } from '@/Components/ui';
import { refusalBesideFields } from '@/refusal-words';
import { useCanSend } from '@/use-can-send';

interface CreateCommunityDialogProps {
  visible: boolean;
  onHide: () => void;
  onCommunityCreated: (community: Community) => void;
  /**
   * The account owns the most shared communities that one account can own here (ADR 0077): the words of the server,
   * shown before the person types. A personal community can still be created. Null: one more can be created
   */
  sharedLimit?: string | null | undefined;
  /**
   * No choice "Personal": "Start your own community" (#1575) is for a person who has a personal one already
   */
  sharedOnly?: boolean;
  /**
   * What a new shared community is here, when nobody can choose it (#1910). Without it, the person chooses
   */
  newShared?: NewSharedCommunity | undefined;
}

// The words of a new community that is open to everybody (#1910). No plan has a name here: each account reads this
const OPEN_WORDS = {
  choice: 'Everybody with an account can join a new community here. You choose for each space who can read it.',
  refused:
    'We did not create the community. A new community here is open to everybody with an account. If that is what you want, create it again.',
};

const visibilityOptions = communityVisibilityOptions.map((option) => ({
  value: option.visibility,
  label: option.name,
  icon: <CommunityIcon visibility={option.visibility} />,
}));

const sharedVisibilityOptions = visibilityOptions.filter((option) => option.value !== 'personal');

// Where every new shared community is open: "Shared", in the place of "Private" and "Public"
const openVisibilityOptions = visibilityOptions
  .filter((option) => option.value !== 'private')
  .map((option) => (option.value === 'public' ? { ...option, label: 'Shared' } : option));

export default function CreateCommunityDialog(props: CreateCommunityDialogProps) {
  const [loading, setLoading] = useState(false);
  const { showToast } = useAppData();
  const route = useRoute();
  // An instance without the text of the agreement shows none, and the server records none (#1653)
  const hasDpa = (useTypedPage().props.legalPages ?? []).includes('dpa');

  const form = useForm<NewCommunity>({
    resolver: zodResolver(newCommunitySchema),
    defaultValues: {
      name: '',
      description: '',
      // Decision of the owner (#1576): "Public" only marks a community for a list that does not exist yet
      visibility: 'private',
    },
    mode: 'onChange',
    reValidateMode: 'onChange',
  });

  const canSend = useCanSend(form.control, newCommunitySchema);
  const name = useWatch({ control: form.control, name: 'name' });
  const description = useWatch({ control: form.control, name: 'description' });
  const chosen = useWatch({ control: form.control, name: 'visibility' });
  // The page can be older than the plans of the instance: the refusal of the server says it then, and the dialog keeps this form
  const [planRefusal, setPlanRefusal] = useState<'none' | 'now' | 'before'>('none');
  const newShared = props.newShared ?? (planRefusal === 'none' ? null : OPEN_COMMUNITY);
  const visibility = newShared !== null && chosen !== 'personal' ? newShared.visibility : chosen;

  // Personal communities never take a name (ADR 0033): no check for them
  const nameStatus = useCommunityNameAvailability(name, visibility !== 'personal');
  const nameBlocked = nameStatus === 'checking' || nameStatus === 'taken';
  // At the limit, only a personal community can be created (ADR 0077). The page may be older than the limit: the refusal
  // of the server then says it in the dialog
  const [refusedLimit, setRefusedLimit] = useState<string | null>(null);
  const sharedLimit = props.sharedLimit ?? refusedLimit;
  const limitBlocks = sharedLimit !== null && visibility !== 'personal';
  // Only the text counts (#1563): a change of the visibility alone closes the dialog without a question
  const hasText = name !== '' || description !== '';

  // The next try and the next dialog do not say the refusal of before
  const readPlanRefusal = () => setPlanRefusal((refusal) => (refusal === 'now' ? 'before' : refusal));

  const submitRef = useRef<HTMLButtonElement>(null);

  const handleSubmit = form.handleSubmit(async (data: NewCommunity) => {
    setLoading(true);
    readPlanRefusal();

    await sleep(MIN_ACTION_TIME);

    // A shared community says who can join: nothing becomes open in silence. Nobody joins a personal one
    const result = await knowiiApiClient.communities.create(
      visibility === 'personal' ? data : { ...data, visibility, join_policy: newShared?.join_policy ?? 'invitation' },
    );

    if (result.ok) {
      props.onCommunityCreated(result.data);
      // The next step is in the new community (#1576), and its page says that it is there: a message would cover the question
      // of the first space on a phone (#1595). The dialog stays busy until the page is there
      router.visit(route(COMMUNITY_URL, { communitySlug: result.data.slug }), {
        onFinish: () => {
          form.reset();
          setLoading(false);
          props.onHide();
        },
      });
      return;
    }

    setLoading(false);
    // Before the limit: this refusal can have an error at the visibility too
    if (planNoticeOf(result) !== null) {
      setPlanRefusal('now');
      return;
    }
    // The refusal of a shared community at the limit (ADR 0077)
    const limit = result.errors['visibility']?.[0];
    if (limit !== undefined) {
      setRefusedLimit(limit);
      return;
    }
    const beside = refusalBesideFields(result, ['name', 'description'], form.setError);
    if (beside !== null) {
      showToast({ severity: 'error', summary: beside });
    }
  });

  return (
    <Dialog
      open={props.visible}
      onClose={props.onHide}
      // A closed dialog keeps no text: "Discard" really discards it
      onAfterClose={() => {
        form.reset();
        readPlanRefusal();
      }}
      title={
        <>
          <CommunityIcon visibility={null} />
          New community
        </>
      }
      description="Provide the details of your new community."
      // Escape, a click outside and "Cancel" ask before they lose the text (#1563). A create closes without a question.
      hasUnsavedChanges={hasText && !loading}
      sending={loading}
      footer={
        <>
          <DialogCloseButton>Cancel</DialogCloseButton>
          <Button
            ref={submitRef}
            type="submit"
            form="create-community-form"
            disabled={!canSend || nameBlocked || limitBlocks}
            loading={loading}
          >
            Create the community
          </Button>
        </>
      }
    >
      {loading ? (
        <div className="flex flex-row items-center justify-center py-8">
          <Spinner size="lg" label="Creating the community" />
        </div>
      ) : (
        <form
          id="create-community-form"
          onSubmit={(event) => {
            // The spinner takes the place of the form: a field that has the focus (Enter in the name) would lose it. The
            // busy button keeps it instead (#1564).
            if (event.currentTarget.contains(document.activeElement)) {
              submitRef.current?.focus();
            }
            void handleSubmit(event);
          }}
          noValidate
        >
          {/* The limit of shared communities, before the person types: a personal community stays possible */}
          {sharedLimit !== null && (
            <p
              id="create-community-limit"
              data-slot="create-community-limit"
              // The refusal of the server is read when it comes; the words of the page are read with the name field
              role={props.sharedLimit ? undefined : 'alert'}
              className="mb-4 text-sm font-bold"
            >
              {sharedLimit} You can still create a personal community.
            </p>
          )}

          {planRefusal === 'now' && (
            <p role="alert" className="mb-4 text-sm font-bold">
              {OPEN_WORDS.refused}
            </p>
          )}

          {/* Name */}
          <div>
            <InputLabel htmlFor="name">Name</InputLabel>
            <Controller
              name="name"
              control={form.control}
              render={({ field }) => (
                <TextInput
                  id="name"
                  type="text"
                  wrapperClassName="mt-1"
                  {...field}
                  autoFocus
                  invalid={!!form.formState.errors.name || nameStatus === 'taken'}
                  // The limit is read with the field that has the focus when the dialog opens
                  aria-describedby={[
                    sharedLimit !== null ? 'create-community-limit' : null,
                    form.formState.errors.name ? 'name-error' : null,
                    'name-status',
                  ]
                    .filter((id) => id !== null)
                    .join(' ')}
                  required
                  disabled={form.formState.isSubmitting || loading}
                />
              )}
            />
            <CommunityNameStatus id="name-status" status={nameStatus} />
            <InputError id="name-error" className="mt-2" message={form.formState.errors.name?.message} />
          </div>

          {/* Description */}
          <div className="mt-4">
            <InputLabel htmlFor="description">Description</InputLabel>
            <Controller
              name="description"
              control={form.control}
              render={({ field }) => (
                <Textarea
                  id="description"
                  wrapperClassName="mt-1"
                  {...field}
                  rows={DEFAULT_TEXTAREA_ROWS}
                  invalid={!!form.formState.errors.description}
                  aria-describedby={form.formState.errors.description ? 'description-error' : undefined}
                  disabled={loading}
                />
              )}
            />
            <InputError id="description-error" className="mt-2" message={form.formState.errors.description?.message} />
          </div>

          {/* Visibility */}
          {props.sharedOnly && newShared !== null ? (
            <p className="mt-4 text-sm text-muted">{OPEN_WORDS.choice}</p>
          ) : (
            <div className="mt-4">
              <InputLabel id="visibility-label">Community visibility</InputLabel>
              <Controller
                name="visibility"
                control={form.control}
                render={({ field }) => (
                  <SegmentedControl<CommunityVisibility>
                    aria-labelledby="visibility-label"
                    className="mt-1"
                    name={field.name}
                    options={newShared !== null ? openVisibilityOptions : props.sharedOnly ? sharedVisibilityOptions : visibilityOptions}
                    value={visibility}
                    onChange={field.onChange}
                    onBlur={field.onBlur}
                    disabled={loading}
                    // The approved texts (#1512), not new ones
                    description={
                      newShared !== null && visibility !== 'personal' ? OPEN_WORDS.choice : COMMUNITY_VISIBILITY_DESCRIPTIONS[visibility]
                    }
                  />
                )}
              />
              <InputError className="mt-2" message={form.formState.errors.visibility?.message} />
            </div>
          )}

          {/* A shared community holds the data of other people: the owner accepts the DPA (GDPR art. 28, #1353). Approved
              texts: the first line is the decision of the owner of #1576. Both lines name the agreement: they show only
              when the instance has its text (#1653) */}
          {visibility !== 'personal' && hasDpa && (
            <>
              <p className="mt-4 text-xs text-muted">You will hold the data of your members; this agreement says how.</p>
              <p id="create-community-dpa" className="mt-1 text-xs text-muted">
                By creating a community, you accept the{' '}
                <a href={route(DPA_URL)} target="_blank" rel="noreferrer" className="simple-link">
                  data processing agreement
                </a>
                .
              </p>
            </>
          )}
        </form>
      )}
    </Dialog>
  );
}

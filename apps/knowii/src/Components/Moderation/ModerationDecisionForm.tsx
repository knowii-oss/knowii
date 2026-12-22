import { useId, useMemo, useState } from 'react';
import { Controller, useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { z } from 'zod';
import type { ModerationCase, ModerationCaseDecisionInput, ModerationGround } from '@knowii/common';
import {
  knowiiApiClient,
  MODERATION_GROUND_LABELS,
  MODERATION_GROUNDS,
  MODERATION_KINDS_WITH_REPLIES,
  MODERATION_NOTE_MAX_LENGTH,
  moderationCaseDecisionInputSchemaFor,
  moderationGroundNeedsNote,
  moderationGroundSchema,
} from '@knowii/common';
import { LeaveGuard } from '@/Components/LeaveGuard/LeaveGuard';
import { Button, CharacterCount, Checkbox, Dialog, InputError, InputLabel, Radio, Select, Textarea } from '@/Components/ui';
import {
  authorName,
  formerMemberText,
  MODERATION_WORDS,
  noteLabel,
  removeLabel,
  removeMemberLabel,
  removeMemberQuestion,
  repliesLabel,
  threatLine,
} from './moderation-words';

export interface ModerationDecisionFormProps {
  /**
   * An open case, with its large fields (`current`, `can_remove_member`)
   */
  moderationCase: ModerationCase;
  communityCuid: string;
  communityName: string;
  /**
   * The contact address of the operator: the line about a threat to a person. Empty: no line
   */
  contactEmail: string;
  /**
   * The decision is saved: the decided case, as the server answers it
   */
  onDecided: (decided: ModerationCase) => void;
  /**
   * The case changed on the server (another person decided first, the item went): the page shows the message of the
   * server and loads the case again
   */
  onStale: (message: string) => void;
}

const formSchema = z.object({
  action: z.enum(['keep', 'remove']),
  delete_replies: z.boolean(),
  remove_member: z.boolean(),
  ground: moderationGroundSchema.nullable(),
  note: z.string(),
});
type FormValues = z.infer<typeof formSchema>;

interface DecisionOptions {
  kind: ModerationCase['item_kind'];
  offersReplies: boolean;
  canRemoveMember: boolean;
}

/**
 * The body of the decision from the fields of the form: only the fields of what is chosen. A keep sends no rule, no note
 * and no replies; a profile is kept, and its "remove" is the removal of the member
 */
function toDecisionInput(values: FormValues, { kind, offersReplies, canRemoveMember }: DecisionOptions): ModerationCaseDecisionInput {
  const removesContent = kind !== 'profile' && values.action === 'remove';
  const removesMember = kind === 'profile' ? canRemoveMember && values.action === 'remove' : canRemoveMember && values.remove_member;
  const input: ModerationCaseDecisionInput = { content_action: removesContent ? 'removed' : 'kept' };
  if (removesContent && offersReplies && values.delete_replies) {
    input.delete_replies = true;
  }
  if (removesMember) {
    input.remove_member = true;
  }
  if (removesContent || removesMember) {
    input.ground = values.ground;
    input.note = values.note.trim() === '' ? null : values.note;
  }
  return input;
}

/**
 * The form of the decision of the team on an open case (#1394, reports design 6.4 point 6, decisions 9 and 19). "Keep it"
 * or "Remove the <kind>"; a profile is kept, or its member is removed from the community. With a removal: "Also delete
 * the replies (N)" for a post or a comment that has some, the rule (required), and the note to the author (required for
 * "Illegal content" and "A rule of this community"). "Also remove <name> from the community" for a person who may. A
 * removal of the member asks first. The form sends only the fields of what is chosen: a keep sends no rule, no note and
 * no replies, as the server asks. Errors show next to their fields; the focus stays on "Save decision".
 */
export function ModerationDecisionForm({
  moderationCase,
  communityCuid,
  communityName,
  contactEmail,
  onDecided,
  onStale,
}: ModerationDecisionFormProps) {
  const id = useId();
  const kind = moderationCase.item_kind;
  const name = authorName(moderationCase);
  const repliesCount = moderationCase.current?.replies_count ?? 0;
  const offersReplies = MODERATION_KINDS_WITH_REPLIES.includes(kind) && repliesCount > 0;
  const canRemoveMember = moderationCase.can_remove_member === true;
  // The profile of a person who left: the team can still keep it, nothing else
  const formerMember = kind === 'profile' && !moderationCase.current;
  const offersRemove = kind === 'profile' ? canRemoveMember && !formerMember : true;
  const decisionSchema = useMemo(() => moderationCaseDecisionInputSchemaFor(kind), [kind]);

  const options: DecisionOptions = useMemo(() => ({ kind, offersReplies, canRemoveMember }), [kind, offersReplies, canRemoveMember]);

  // The rules of the decision (the schema of the server), on the fields of the form
  const resolverSchema = useMemo(
    () =>
      formSchema.superRefine((values, context) => {
        const parsed = decisionSchema.safeParse(toDecisionInput(values, options));
        if (parsed.success) {
          return;
        }
        for (const issue of parsed.error.issues) {
          const field = issue.path[0] === 'content_action' ? 'action' : String(issue.path[0] ?? 'action');
          context.addIssue({ code: 'custom', path: [field], message: issue.message });
        }
      }),
    [decisionSchema, options],
  );

  const form = useForm<FormValues>({
    resolver: zodResolver(resolverSchema),
    defaultValues: { action: 'keep', delete_replies: false, remove_member: false, ground: null, note: '' },
    shouldFocusError: false,
  });
  const { register, control, handleSubmit, watch, formState, setError } = form;
  const [confirming, setConfirming] = useState<ModerationCaseDecisionInput | null>(null);
  const [saving, setSaving] = useState(false);
  const [saved, setSaved] = useState(false);
  const [failure, setFailure] = useState<string | null>(null);

  const action = watch('action');
  const removeMember = watch('remove_member');
  const ground = watch('ground');
  const note = watch('note');
  const removesContent = kind !== 'profile' && action === 'remove';
  const removes = removesContent || (kind === 'profile' ? action === 'remove' : canRemoveMember && removeMember);
  const noteRequired = ground !== null && moderationGroundNeedsNote(ground);

  const send = async (input: ModerationCaseDecisionInput) => {
    if (saving) {
      return;
    }
    setSaving(true);
    setFailure(null);
    const result = await knowiiApiClient.communities.moderationCases.decide(communityCuid, moderationCase.cuid, input);
    setSaving(false);
    if (result.ok) {
      setSaved(true);
      onDecided(result.data);
      return;
    }
    if (result.status === 400) {
      for (const [field, messages] of Object.entries(result.errors)) {
        const target = field === 'content_action' ? 'action' : field;
        if (target in formSchema.shape && messages[0]) {
          setError(target as keyof FormValues, { type: 'server', message: messages[0] });
        }
      }
      setFailure(Object.keys(result.errors).length === 0 ? result.message : null);
      return;
    }
    if (result.status === 403 || result.status === 404) {
      setFailure(MODERATION_WORDS.lostRight);
      return;
    }
    // 409: another person decided first; 422: the item went, or the member left. The page says it and loads the case
    if (result.status === 409 || result.status === 422) {
      onStale(result.message);
      return;
    }
    setFailure(result.message);
  };

  const submit = handleSubmit((values) => {
    const input = toDecisionInput(values, options);
    if (input.remove_member === true) {
      setConfirming(input);
      return;
    }
    void send(input);
  });

  const question = removeMemberQuestion(name, communityName);
  const groundOptions = useMemo(() => MODERATION_GROUNDS.map((value) => ({ value, label: MODERATION_GROUND_LABELS[value] })), []);
  const errors = formState.errors;
  const fieldIds = {
    action: `${id}-action-error`,
    ground: `${id}-ground`,
    groundLabel: `${id}-ground-label`,
    groundError: `${id}-ground-error`,
    note: `${id}-note`,
    noteHint: `${id}-note-hint`,
    noteCount: `${id}-note-count`,
    noteError: `${id}-note-error`,
    replies: `${id}-replies-error`,
    member: `${id}-member-error`,
  };

  return (
    <form
      onSubmit={(event) => void submit(event)}
      noValidate
      // A name can be long and without a space (#1817): every text of the form breaks inside a word, and a group is never
      // wider than the form (by default, a fieldset is as wide as its content)
      className="flex flex-col gap-5 wrap-anywhere"
    >
      <LeaveGuard when={formState.isDirty && !saving && !saved} />

      {formerMember && <p>{formerMemberText(name)}</p>}

      <fieldset className="flex min-w-0 flex-col gap-2" aria-describedby={errors.action ? fieldIds.action : undefined}>
        <legend className="mb-1 font-semibold">{MODERATION_WORDS.whatDoYouDo}</legend>
        <label className="flex min-h-11 cursor-pointer items-center gap-3 md:min-h-0">
          <Radio value="keep" {...register('action')} />
          <span>{MODERATION_WORDS.keep}</span>
        </label>
        {offersRemove && (
          <label className="flex min-h-11 cursor-pointer items-center gap-3 md:min-h-0">
            <Radio value="remove" {...register('action')} />
            <span>{removeLabel(kind, name)}</span>
          </label>
        )}
        <InputError id={fieldIds.action} message={errors.action?.message} />
      </fieldset>

      {kind !== 'profile' && canRemoveMember && (
        <fieldset className="flex min-w-0 flex-col gap-1">
          <legend className="mb-1 font-semibold">{MODERATION_WORDS.memberLegend}</legend>
          <div className="flex flex-col gap-1">
            <label className="flex min-h-11 cursor-pointer items-center gap-3 md:min-h-0 text-sm">
              <Checkbox {...register('remove_member')} aria-describedby={errors.remove_member ? fieldIds.member : undefined} />
              <span>{removeMemberLabel(name)}</span>
            </label>
            <InputError id={fieldIds.member} message={errors.remove_member?.message} />
          </div>
        </fieldset>
      )}

      {removes && (
        <fieldset className="flex min-w-0 flex-col gap-4">
          <legend className="mb-1 font-semibold">{MODERATION_WORDS.removalLegend}</legend>
          {removesContent && offersReplies && (
            <div className="flex flex-col gap-1">
              <label className="flex min-h-11 cursor-pointer items-center gap-3 md:min-h-0 text-sm">
                <Checkbox {...register('delete_replies')} aria-describedby={errors.delete_replies ? fieldIds.replies : undefined} />
                <span>{repliesLabel(kind, repliesCount)}</span>
              </label>
              <InputError id={fieldIds.replies} message={errors.delete_replies?.message} />
            </div>
          )}
          <div className="flex flex-col gap-1">
            <InputLabel id={fieldIds.groundLabel} htmlFor={fieldIds.ground} value={`${MODERATION_WORDS.whichRule} (required)`} />
            <Controller
              control={control}
              name="ground"
              render={({ field }) => (
                <Select<ModerationGround>
                  id={fieldIds.ground}
                  options={groundOptions}
                  value={field.value}
                  onChange={field.onChange}
                  placeholder={MODERATION_WORDS.chooseRule}
                  invalid={!!errors.ground}
                  aria-describedby={errors.ground ? fieldIds.groundError : undefined}
                />
              )}
            />
            <InputError id={fieldIds.groundError} message={errors.ground?.message} />
          </div>

          <div className="flex flex-col gap-1">
            <InputLabel htmlFor={fieldIds.note} value={noteLabel(name, noteRequired)} />
            <p id={fieldIds.noteHint} className="text-sm text-muted">
              {MODERATION_WORDS.noteHint}
            </p>
            <Textarea
              id={fieldIds.note}
              rows={4}
              invalid={!!errors.note}
              aria-describedby={[fieldIds.noteHint, fieldIds.noteCount, errors.note ? fieldIds.noteError : null].filter(Boolean).join(' ')}
              {...register('note')}
            />
            <CharacterCount id={fieldIds.noteCount} length={note.length} max={MODERATION_NOTE_MAX_LENGTH} />
            <InputError id={fieldIds.noteError} message={errors.note?.message} />
          </div>
        </fieldset>
      )}

      {contactEmail !== '' && <p className="text-sm text-muted">{threatLine(contactEmail)}</p>}

      <div className="flex flex-col gap-2">
        <div>
          <Button type="submit" loading={saving}>
            {MODERATION_WORDS.save}
          </Button>
        </div>
        {failure !== null && (
          <p role="alert" className="text-sm text-danger-text">
            {failure}
          </p>
        )}
      </div>

      <Dialog
        open={confirming !== null}
        onClose={() => setConfirming(null)}
        size="sm"
        title={<span className="min-w-0 wrap-anywhere">{question.title}</span>}
        description={question.text}
        footer={
          <>
            <Button variant="secondary" autoFocus onClick={() => setConfirming(null)}>
              {MODERATION_WORDS.cancel}
            </Button>
            <Button
              variant="danger"
              // The button holds the name: it grows to more lines, never wider than the dialog
              className="h-auto min-h-10 shrink py-2 whitespace-normal wrap-anywhere"
              onClick={() => {
                const input = confirming;
                setConfirming(null);
                if (input !== null) {
                  void send(input);
                }
              }}
            >
              {question.confirm}
            </Button>
          </>
        }
      />
    </form>
  );
}

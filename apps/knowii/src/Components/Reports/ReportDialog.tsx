import { useEffect, useId, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import type { Community, ReportForm, ReportInput } from '@knowii/common';
import {
  knowiiApiClient,
  REPORT_REASON_LABELS,
  REPORT_REASONS,
  REPORT_REASONS_WITH_TEXT,
  REPORT_TEXT_MAX_LENGTH,
  reportFormSchema,
  USER_REPORTS_URL,
  useToasts,
} from '@knowii/common';
import {
  Button,
  CharacterCount,
  Checkbox,
  Dialog,
  DialogCloseButton,
  InputError,
  InputLabel,
  Radio,
  Textarea,
  useFocusOnRefusal,
} from '@/Components/ui';
import type { ReportTarget } from './report-context';
import {
  messageWindow,
  noLongerThere,
  onlyTwoPeople,
  operatorAlsoGetsIt,
  OWNER_RUNS_PLATFORM,
  ownerRunsCommunity,
  REPORT_REASON_HELP,
  REPORT_WORDS,
  reportThis,
  whoSees,
} from './report-words';
import { refusalBesideFields } from '@/refusal-words';

export interface ReportDialogProps {
  open: boolean;
  community: Community;
  target: ReportTarget;
  /**
   * Who runs the platform, and the contact address: for the content of the owner, and for "Against the law"
   */
  operator: { name: string; contact: string };
  onClose: () => void;
  onAfterClose: () => void;
  /**
   * The report is sent, or the person sent it before: the words of the server
   */
  onSent: (message: string) => void;
}

/**
 * The dialog "Report this <kind>" (#1394, reports design 6.2). It says first who sees the report. On the content of the
 * owner of the community it holds no form: its team cannot decide on it, so it gives the address of the operator.
 *
 * The toast of an earlier report has a link, so it stays until the person closes it. It goes when the dialog opens: at
 * 360 px it would cover the buttons of the dialog.
 */
export function ReportDialog(props: ReportDialogProps) {
  const { open, community, target } = props;
  const { toasts, dismissToast } = useToasts();
  useEffect(() => {
    if (!open) {
      return;
    }
    for (const toast of toasts) {
      if (toast.action?.href === route(USER_REPORTS_URL)) {
        dismissToast(toast.id);
      }
    }
  }, [open, toasts, dismissToast]);
  const owner = community.owner;
  return owner !== undefined && target.author?.username === owner.username ? (
    <OwnerDialog {...props} ownerName={owner.name} />
  ) : (
    <FormDialog {...props} />
  );
}

function OwnerDialog({ open, community, target, operator, onClose, onAfterClose, ownerName }: ReportDialogProps & { ownerName: string }) {
  return (
    <Dialog
      open={open}
      onClose={onClose}
      onAfterClose={onAfterClose}
      title={reportThis(target.kind)}
      description={ownerRunsCommunity(ownerName, operator.name, operator.contact)}
      footer={<DialogCloseButton autoFocus>{REPORT_WORDS.close}</DialogCloseButton>}
    >
      {community.owner_runs_platform === true ? <p className="text-sm">{OWNER_RUNS_PLATFORM}</p> : null}
    </Dialog>
  );
}

function FormDialog({ open, community, target, operator, onClose, onAfterClose, onSent }: ReportDialogProps) {
  const id = useId();
  const form = useForm<ReportForm>({
    resolver: zodResolver(reportFormSchema),
    defaultValues: { reason: null, text: '', good_faith: false },
    // Each error is said next to its field, and the focus goes to the first one
    shouldFocusError: false,
  });
  const { register, handleSubmit, watch, formState, setError } = form;
  const { fields, refused } = useFocusOnRefusal<HTMLFormElement>();
  const [sending, setSending] = useState(false);
  const [failure, setFailure] = useState<string | null>(null);
  const [gone, setGone] = useState(false);
  const reason = watch('reason');
  const text = watch('text');
  const errors = formState.errors;
  const authorName = target.author?.name ?? null;
  const textRequired = reason !== null && REPORT_REASONS_WITH_TEXT.includes(reason);
  const formId = `${id}-form`;
  const reasonError = `${id}-reason-error`;
  const textId = `${id}-text`;
  const goodFaithError = `${id}-good-faith-error`;

  const submit = handleSubmit(async (values) => {
    if (sending || values.reason === null) {
      return;
    }
    const input: ReportInput = { item_kind: target.kind, item_cuid: target.cuid, reason: values.reason };
    if (values.text.trim() !== '') {
      input.text = values.text;
    }
    if (values.reason === 'illegal') {
      input.good_faith = values.good_faith;
    }
    setSending(true);
    setFailure(null);
    const result = await knowiiApiClient.communities.reports.send(community.cuid, input);
    setSending(false);
    if (result.ok) {
      onSent(result.message);
      return;
    }
    if (result.status === 404) {
      setGone(true);
      setFailure(noLongerThere(target.kind));
      return;
    }
    // A limit, a refusal: the words of the server
    setFailure(
      refusalBesideFields(
        result,
        values.reason === 'illegal' ? ['reason', 'text', 'good_faith'] : ['reason', 'text'],
        (field, { message }) => setError(field, { type: 'server', message }),
      ),
    );
    refused();
  }, refused);

  return (
    <Dialog
      open={open}
      onClose={onClose}
      onAfterClose={onAfterClose}
      title={reportThis(target.kind)}
      description={whoSees(community.name, authorName)}
      hasUnsavedChanges={text.trim() !== '' && !sending && !gone}
      sending={sending}
      footer={
        <>
          {/* "Send report" had the focus and goes: a new "Close" takes it */}
          <DialogCloseButton key={gone ? 'close' : 'cancel'} autoFocus={gone}>
            {gone ? REPORT_WORDS.close : REPORT_WORDS.cancel}
          </DialogCloseButton>
          {!gone && (
            <Button type="submit" form={formId} loading={sending}>
              {REPORT_WORDS.send}
            </Button>
          )}
        </>
      }
    >
      <form ref={fields} id={formId} onSubmit={(event) => void submit(event)} noValidate className="flex flex-col gap-4">
        {target.kind === 'direct_message' && (
          <div className="flex flex-col gap-2 text-sm">
            <p>{messageWindow(authorName)}</p>
            {target.onlyTwoPeople === true && authorName !== null && <p className="font-semibold">{onlyTwoPeople(authorName)}</p>}
          </div>
        )}
        {!gone && (
          <>
            <fieldset
              data-invalid={!!errors.reason || undefined}
              className="flex flex-col gap-1"
              aria-describedby={errors.reason ? reasonError : undefined}
            >
              <legend className="mb-1 font-semibold">{REPORT_WORDS.whyLegend}</legend>
              {REPORT_REASONS.map((value, index) => {
                const help = REPORT_REASON_HELP[value];
                const helpId = `${id}-help-${value}`;
                return (
                  <div key={value} className="flex flex-col">
                    <label className="flex min-h-11 cursor-pointer items-center gap-3 md:min-h-8">
                      <Radio value={value} autoFocus={index === 0} aria-describedby={help ? helpId : undefined} {...register('reason')} />
                      <span>{REPORT_REASON_LABELS[value]}</span>
                    </label>
                    {help && (
                      <p id={helpId} className="ml-9 text-sm text-muted">
                        {help}
                      </p>
                    )}
                  </div>
                );
              })}
              <InputError id={reasonError} message={errors.reason?.message} />
            </fieldset>

            <div className="flex flex-col gap-1">
              <InputLabel htmlFor={textId} value={textRequired ? REPORT_WORDS.textRequired : REPORT_WORDS.textOptional} />
              <Textarea
                id={textId}
                rows={4}
                invalid={!!errors.text}
                aria-required={textRequired}
                aria-describedby={[`${textId}-count`, errors.text ? `${textId}-error` : null].filter(Boolean).join(' ')}
                {...register('text')}
              />
              <CharacterCount id={`${textId}-count`} length={text.length} max={REPORT_TEXT_MAX_LENGTH} />
              <InputError id={`${textId}-error`} message={errors.text?.message} />
            </div>

            {reason === 'illegal' && (
              <div className="flex flex-col gap-1">
                <label className="flex min-h-11 cursor-pointer items-center gap-3 md:min-h-8">
                  <Checkbox
                    aria-required
                    aria-invalid={!!errors.good_faith}
                    aria-describedby={errors.good_faith ? goodFaithError : undefined}
                    {...register('good_faith')}
                  />
                  <span>{REPORT_WORDS.goodFaith}</span>
                </label>
                <InputError id={goodFaithError} message={errors.good_faith?.message} />
                <p className="text-sm text-muted">{operatorAlsoGetsIt(operator.name)}</p>
              </div>
            )}
          </>
        )}
        {failure !== null && (
          <p role="alert" className="text-sm text-danger-text">
            {failure}
          </p>
        )}
      </form>
    </Dialog>
  );
}

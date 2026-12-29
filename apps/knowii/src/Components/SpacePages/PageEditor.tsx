import { Controller, useForm, useWatch } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { useEffect, useMemo, useState } from 'react';
import type { LessonForm, Page } from '@knowii/common';
import {
  knowiiApiClient,
  lessonFormSchema,
  MAX_LENGTH_POST_BODY,
  MAX_LENGTH_POST_TITLE,
  pageFormSchema,
  POST_EDITOR_ROWS,
  sectionFormSchema,
  useAppData,
} from '@knowii/common';
import { AudienceNotice } from '@/Components/Spaces/AudienceNotice';
import type { Readers } from '@/Components/Spaces/readers';
import { useImageUploader } from '@/Components/Uploads/use-image-uploader';
import {
  Button,
  cn,
  Dialog,
  DialogCloseButton,
  InputError,
  InputLabel,
  MarkdownEditor,
  SEND_KEYS,
  TextInput,
  sendKeyHint,
  sendWithKey,
  sentence,
  useFocusOnRefusal,
  whatIsMissing,
} from '@/Components/ui';
import { KeptTextNotice } from '@/Components/KeptText/KeptTextNotice';
import { useKeptText } from '@/Components/KeptText/use-kept-text';
import { useCanSend } from '../../use-can-send';
import { refusalBesideFields } from '@/refusal-words';

/**
 * page: a page of a page space (#1179). lesson: a lesson of a course space, with an optional video (#1188). section:
 * a heading that groups the pages or lessons after it, a title only (#1188).
 */
export type PageEditorMode = 'page' | 'lesson' | 'section';

export interface PageEditorProps {
  open: boolean;
  communityCuid: string;
  spaceCuid: string;
  spaceName: string;
  /**
   * Who can read the text now (`readersOf`). Null: not known, and the form says nothing
   */
  readers?: Readers | null | undefined;
  mode?: PageEditorMode;
  /**
   * The page to edit (with its Markdown body). Absent: a new page at the end of the space.
   */
  page?: Page | undefined;
  onClose: () => void;
  onSaved: (page: Page) => void;
}

const NOUNS: Record<PageEditorMode, string> = { page: 'page', lesson: 'lesson', section: 'section' };
const SCHEMAS = { page: pageFormSchema, lesson: lessonFormSchema, section: sectionFormSchema };
// The fields of each kind that show an error: the text of another one shows beside the form
const FIELDS_WITH_ERROR = {
  page: ['title', 'body'],
  lesson: ['title', 'body', 'video_url'],
  section: ['title'],
} as const satisfies Record<PageEditorMode, readonly (keyof LessonForm)[]>;

function text(value: string | boolean | undefined): string {
  return typeof value === 'string' ? value : '';
}

/**
 * Write or edit a page, a lesson or a section: a title, a Markdown text with images, a video for a lesson.
 */
export function PageEditor({ open, communityCuid, spaceCuid, spaceName, readers, mode = 'page', page, onClose, onSaved }: PageEditorProps) {
  const { showToast } = useAppData();
  const images = useImageUploader(communityCuid);
  // Pages have no mentions: the preview renders plain Markdown
  const renderPreview = useMemo(() => (markdown: string, signal: AbortSignal) => knowiiApiClient.markdown.preview(markdown, signal), []);
  const values = useMemo(
    () => ({ title: page?.title ?? '', body: page?.body ?? '', video_url: page?.video?.url ?? '' }),
    [page?.title, page?.body, page?.video?.url],
  );
  // One form for the three modes: the schema of the mode decides what is checked
  const form = useForm<LessonForm>({
    resolver: zodResolver(SCHEMAS[mode] as typeof lessonFormSchema),
    defaultValues: values,
    mode: 'onChange',
  });
  const canSend = useCanSend(form.control, SCHEMAS[mode]);
  const [title, body] = useWatch({ control: form.control, name: ['title', 'body'] });
  // An image or a video that waits in the box of the text: the browser does not keep it
  const [waits, setWaits] = useState<string | null>(null);
  const noun = NOUNS[mode];
  // The text of a page or a lesson stays in the browser until it is saved or discarded (#1622): the place is the page
  // for an edit, the space for a new one. A section is a title only and is not kept.
  const kept = useKeptText({
    kind: 'page',
    place: mode === 'section' ? null : (page?.cuid ?? spaceCuid),
    start: values,
    updatedAt: page?.updated_at,
  });
  const { load: loadKeptText, change: keepText } = kept;

  useEffect(() => {
    if (!open) {
      return;
    }
    form.reset(values);
    const fields = loadKeptText();
    if (fields) {
      // The start of the form stays the page: the kept text counts as a change, and a close asks first (#1563)
      form.reset(
        { title: text(fields['title']), body: text(fields['body']), video_url: text(fields['video_url']) },
        { keepDefaultValues: true },
      );
    }
  }, [open, values, form, loadKeptText]);

  // Only what the person types is kept (the fields call it after their change): a reset of the form is not a change
  const keepForm = () => {
    const { title, body, video_url } = form.getValues();
    keepText({ title, body, video_url });
  };

  // Escape, a click outside or "Cancel": after "Discard" when the form had changes (#1563), at once without changes
  const closeByPerson = () => {
    if (form.formState.isDirty) {
      kept.discardForm();
    } else {
      kept.flush();
    }
    onClose();
  };

  // "Use my text" (the page changed on the server after the text was written): the kept text goes in the form
  const putKeptTextInForm = () => {
    // The focus moves first: the button goes away, and a reset forgets the fields until the next render
    form.setFocus('title');
    const fields = kept.use();
    if (fields) {
      form.reset(
        { title: text(fields['title']), body: text(fields['body']), video_url: text(fields['video_url']) },
        { keepDefaultValues: true },
      );
    }
  };

  // "Discard" of the line above the form: the form opens again as without a kept text, and the focus goes to the title
  const discardKeptText = () => {
    form.setFocus('title');
    kept.remove();
    form.reset(values);
  };

  const { fields: formFields, refused } = useFocusOnRefusal<HTMLFormElement>();

  const onSubmit = form.handleSubmit(async (data) => {
    const fields =
      mode === 'section'
        ? { title: data.title }
        : mode === 'lesson'
          ? { title: data.title, body: data.body, video_url: data.video_url }
          : { title: data.title, body: data.body };
    const result = page
      ? await knowiiApiClient.communities.pages.update(communityCuid, spaceCuid, page.cuid, fields)
      : mode === 'section'
        ? await knowiiApiClient.communities.pages.create(communityCuid, spaceCuid, { kind: 'section', title: data.title })
        : await knowiiApiClient.communities.pages.create(communityCuid, spaceCuid, { ...fields, body: data.body });

    if (result.ok) {
      kept.remove();
      const label = noun.charAt(0).toUpperCase() + noun.slice(1);
      showToast({ severity: 'success', summary: page ? `${label} saved` : `${label} created` });
      onSaved(result.data);
      onClose();
      return;
    }
    const beside = refusalBesideFields<keyof LessonForm>(result, FIELDS_WITH_ERROR[mode], form.setError);
    refused();
    if (beside !== null) {
      showToast({ severity: 'error', summary: beside });
    }
  });

  const errors = form.formState.errors;
  // The dialog closes with the answer: words that the person adds meanwhile would go with it (#1595)
  const isSending = form.formState.isSubmitting;
  const verb = page ? 'save' : (`create the ${noun}` as const);
  const missing = whatIsMissing(verb, waits, { title, body, leftTitle: form.formState.touchedFields.title, saysText: !!errors.body });

  return (
    <Dialog
      open={open}
      onClose={closeByPerson}
      size={mode === 'section' ? 'md' : 'lg'}
      title={page ? `Edit the ${noun}` : sentence`New ${noun} in ${spaceName}`}
      description={mode === 'section' ? 'A section is a heading for the lessons or pages that follow it.' : undefined}
      // Escape, a click outside and "Cancel" ask before they lose the text (#1563). A save closes without a question.
      hasUnsavedChanges={(form.formState.isDirty || waits !== null) && !isSending}
      sending={isSending}
      // While the kept text waits for a choice ("Use my text" or "Discard"), the browser keeps no new words
      keepsText={mode !== 'section' && kept.state !== 'changed' && waits === null}
      footer={
        <>
          <DialogCloseButton>Cancel</DialogCloseButton>
          <Button type="submit" form="page-form" disabled={!canSend || waits !== null} loading={isSending} aria-keyshortcuts={SEND_KEYS}>
            {page ? 'Save' : 'Create'}
          </Button>
        </>
      }
    >
      <form
        ref={formFields}
        id="page-form"
        onSubmit={onSubmit}
        onKeyDown={(event) => sendWithKey(event, () => void form.trigger(undefined, { shouldFocus: true }))}
        noValidate
        className="flex flex-col gap-4"
      >
        <KeptTextNotice state={kept.state} changedAt={kept.changedAt} noun={noun} onUse={putKeptTextInForm} onDiscard={discardKeptText} />
        <div>
          <InputLabel htmlFor="page-title">Title</InputLabel>
          <Controller
            name="title"
            control={form.control}
            render={({ field }) => (
              <TextInput
                id="page-title"
                wrapperClassName="mt-1"
                {...field}
                onChange={(event) => {
                  field.onChange(event);
                  keepForm();
                }}
                data-autofocus
                required
                readOnly={isSending}
                maxLength={MAX_LENGTH_POST_TITLE}
                invalid={!!errors.title}
                aria-describedby={errors.title ? 'page-title-error' : undefined}
              />
            )}
          />
          <InputError id="page-title-error" className="mt-2" message={errors.title?.message} />
        </div>

        {mode === 'lesson' && (
          <div>
            <InputLabel htmlFor="page-video">Video (optional)</InputLabel>
            <Controller
              name="video_url"
              control={form.control}
              render={({ field }) => (
                <TextInput
                  id="page-video"
                  type="url"
                  inputMode="url"
                  wrapperClassName="mt-1"
                  {...field}
                  onChange={(event) => {
                    field.onChange(event);
                    keepForm();
                  }}
                  placeholder="https://www.youtube.com/watch?v=…"
                  readOnly={isSending}
                  invalid={!!errors.video_url}
                  aria-describedby={errors.video_url ? 'page-video-hint page-video-error' : 'page-video-hint'}
                />
              )}
            />
            <p id="page-video-hint" className="mt-1 text-xs text-muted">
              A YouTube or Vimeo address. The player loads only when a member presses Play.
            </p>
            <InputError id="page-video-error" className="mt-2" message={errors.video_url?.message} />
          </div>
        )}

        {mode !== 'section' && (
          <div>
            <InputLabel htmlFor="page-body">Text</InputLabel>
            <AudienceNotice id="page-body-readers" readers={readers} />
            <div className="mt-1">
              <Controller
                name="body"
                control={form.control}
                render={({ field }) => (
                  <MarkdownEditor
                    id="page-body"
                    value={field.value}
                    onChange={(value) => {
                      field.onChange(value);
                      keepForm();
                    }}
                    onBlur={field.onBlur}
                    ref={field.ref}
                    renderPreview={renderPreview}
                    images={images}
                    rows={POST_EDITOR_ROWS}
                    row={{ tall: true, missing, hint: sendKeyHint(verb) }}
                    onWaits={setWaits}
                    maxLength={MAX_LENGTH_POST_BODY}
                    readOnly={isSending}
                    invalid={!!errors.body}
                    aria-describedby={cn(errors.body && 'page-body-error', readers && 'page-body-readers') || undefined}
                  />
                )}
              />
            </div>
            <InputError id="page-body-error" className="mt-2" message={errors.body?.message} />
          </div>
        )}
      </form>
    </Dialog>
  );
}

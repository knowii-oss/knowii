import { Controller, useForm, useWatch } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { useEffect, useMemo, useState } from 'react';
import type { ApiTextResult, KeptTextFields, Post, PostForm } from '@knowii/common';
import {
  HttpStatus,
  knowiiApiClient,
  MAX_LENGTH_POST_BODY,
  MAX_LENGTH_POST_TITLE,
  POST_EDITOR_ROWS,
  postFormSchema,
  startTextKey,
  textKeyNow,
  useAppData,
} from '@knowii/common';
import { useMentionSource } from '@/Components/Members/use-mention-source';
import { AudienceNotice } from '@/Components/Spaces/AudienceNotice';
import type { Readers } from '@/Components/Spaces/readers';
import { useImageUploader } from '@/Components/Uploads/use-image-uploader';
import {
  Button,
  Checkbox,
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

// A new post opens empty. An edit of a post opens with the post and keeps nothing in the browser (#1622).
const EMPTY_POST: KeptTextFields = { title: '', body: '', notify_now: false };

function text(value: string | boolean | undefined): string {
  return typeof value === 'string' ? value : '';
}

export interface PostComposerProps {
  open: boolean;
  communityCuid: string;
  spaceCuid: string;
  spaceName: string;
  /**
   * Who can read the text now (`readersOf`). Null: not known, and the form says nothing
   */
  readers: Readers | null;
  /**
   * The post to edit (with its Markdown body). Absent: write a new post.
   */
  post?: Post | undefined;
  /**
   * The member can moderate the space: a new post can tell its followers now, without the 5 minutes of waiting (#1497)
   */
  canModerate?: boolean | undefined;
  onClose: () => void;
  onSaved: (post: Post) => void;
  /**
   * An earlier try of a new post is saved with other words (#1981): its cuid. The form stays open with the words of now
   */
  onSavedBefore?: (postCuid: string) => void;
}

export function PostComposer({
  open,
  communityCuid,
  spaceCuid,
  spaceName,
  readers,
  post,
  canModerate = false,
  onClose,
  onSaved,
  onSavedBefore,
}: PostComposerProps) {
  const { showToast } = useAppData();
  const mentions = useMentionSource(communityCuid);
  const images = useImageUploader(communityCuid);
  const renderPreview = useMemo(
    () => (markdown: string, signal: AbortSignal) => knowiiApiClient.markdown.preview(markdown, signal, communityCuid),
    [communityCuid],
  );
  // "Notify now": off by default, the members at "Everything" are told after 5 minutes. Null: the person did
  // not choose, the kept text gives the choice (#1622)
  const [notifyNowChoice, setNotifyNow] = useState<boolean | null>(null);
  const form = useForm<PostForm>({
    resolver: zodResolver(postFormSchema),
    defaultValues: { title: post?.title ?? '', body: post?.body ?? '' },
    mode: 'onChange',
  });
  const canSend = useCanSend(form.control, postFormSchema);
  const [title, body] = useWatch({ control: form.control, name: ['title', 'body'] });
  // An image or a video that waits in the box of the text: the browser does not keep it
  const [waits, setWaits] = useState<string | null>(null);
  // The text of a new post stays in the browser until it is published or discarded (#1622)
  const kept = useKeptText({ kind: 'post', place: post ? null : spaceCuid, start: EMPTY_POST });
  const { load: loadKeptText, change: keepText } = kept;
  // Kept with the text: a try after a reload, or in another tab, is a try of the same post (#1981)
  const [key] = useState({ value: '' });
  // A try with this key had no answer, so the post can be there already. Kept with the text too
  const [wasSent, setWasSent] = useState(false);
  const notifyNow = notifyNowChoice ?? kept.restored?.['notify_now'] === true;

  useEffect(() => {
    if (!open) {
      return;
    }
    form.reset({ title: post?.title ?? '', body: post?.body ?? '' });
    const fields = loadKeptText();
    startTextKey(key, text(fields?.['key']));
    setWasSent(fields?.['was_sent'] === true);
    if (fields) {
      // The start of the form stays the default: the kept text counts as a change, and a close asks first (#1563)
      form.reset({ title: text(fields['title']), body: text(fields['body']) }, { keepDefaultValues: true });
    }
  }, [open, post, form, loadKeptText, key]);

  // Only what the person types is kept (the fields call it after their change): a reset of the form is not a change
  const keepForm = (notify = notifyNow, sent = wasSent) => {
    const { title, body } = form.getValues();
    const isEmpty = title.trim() === '' && body.trim() === '';
    if (isEmpty) {
      // What the person writes after that is another post
      startTextKey(key);
      setWasSent(false);
    }
    keepText({ title, body, notify_now: notify, ...(isEmpty ? {} : { key: textKeyNow(key), ...(sent && { was_sent: true }) }) });
  };

  const changeNotifyNow = (checked: boolean) => {
    setNotifyNow(checked);
    keepForm(checked);
  };

  // The choice does not stay for the next post
  const close = () => {
    setNotifyNow(null);
    onClose();
  };

  // Escape, a click outside or "Cancel": after "Discard" when the form had changes (#1563), at once without changes
  const closeByPerson = () => {
    if (form.formState.isDirty) {
      kept.discardForm();
    } else {
      kept.flush();
    }
    close();
  };

  // "Discard" of the line above the form: the form is empty again, and the focus goes to the title. The focus moves
  // first: the button goes away, and a reset forgets the fields until the next render.
  const discardKeptText = () => {
    form.setFocus('title');
    kept.remove();
    form.reset({ title: '', body: '' });
    startTextKey(key);
    setWasSent(false);
    setNotifyNow(null);
  };

  const { fields, refused } = useFocusOnRefusal<HTMLFormElement>();

  const onSubmit = form.handleSubmit(async (data) => {
    if (!post) {
      // Before the answer: the page can close while the post is on its way
      keepForm(notifyNow, true);
      kept.flush();
    }
    const result: ApiTextResult<Post> = post
      ? await knowiiApiClient.communities.posts.update(communityCuid, spaceCuid, post.cuid, data)
      : await knowiiApiClient.communities.posts.create(
          communityCuid,
          spaceCuid,
          canModerate && notifyNow ? { ...data, notify_now: true } : data,
          key,
        );

    if (result.ok) {
      kept.remove();
      showToast({ severity: 'success', summary: post ? 'Post saved' : 'Post published' });
      onSaved(result.data);
      close();
      return;
    }
    // Not when the page went away: the person can write in the next one by now
    if (!post && fields.current !== null) {
      // After a 409, the next press sends a second post, with a key of its own. Another refusal says nothing about an earlier try
      const isRefusal = result.status >= HttpStatus.BAD_REQUEST && result.status < HttpStatus.INTERNAL_SERVER_ERROR;
      const canBeThere = !isRefusal || (wasSent && result.status !== HttpStatus.CONFLICT);
      setWasSent(canBeThere);
      keepForm(notifyNow, canBeThere);
      if (result.savedCuid !== undefined) {
        onSavedBefore?.(result.savedCuid);
      }
    }
    const beside = refusalBesideFields(result, ['title', 'body'], form.setError);
    refused();
    if (beside !== null) {
      showToast({ severity: 'error', summary: beside });
    }
  });

  const errors = form.formState.errors;
  // The dialog closes with the answer: words that the person adds meanwhile would go with it (#1595)
  const isSending = form.formState.isSubmitting;
  const verb = post ? 'save' : 'publish';
  const missing = whatIsMissing(verb, waits, { title, body, leftTitle: form.formState.touchedFields.title, saysText: !!errors.body });

  return (
    <Dialog
      open={open}
      onClose={closeByPerson}
      size="lg"
      title={post ? 'Edit the post' : sentence`New post in ${spaceName}`}
      // Escape, a click outside and "Cancel" ask before they lose the text (#1563). A save closes without a question.
      hasUnsavedChanges={(form.formState.isDirty || waits !== null) && !isSending}
      sending={isSending}
      keepsText={!post && waits === null}
      footer={
        <>
          <DialogCloseButton>Cancel</DialogCloseButton>
          <Button type="submit" form="post-form" disabled={!canSend || waits !== null} loading={isSending} aria-keyshortcuts={SEND_KEYS}>
            {post ? 'Save' : 'Publish'}
          </Button>
        </>
      }
    >
      <form
        ref={fields}
        id="post-form"
        onSubmit={onSubmit}
        onKeyDown={(event) => sendWithKey(event, () => void form.trigger().then(refused))}
        noValidate
        className="flex flex-col gap-4"
      >
        <KeptTextNotice state={kept.state} changedAt={kept.changedAt} wasSent={wasSent} onDiscard={discardKeptText} />
        <div>
          <InputLabel htmlFor="post-title">Title</InputLabel>
          <Controller
            name="title"
            control={form.control}
            render={({ field }) => (
              <TextInput
                id="post-title"
                wrapperClassName="mt-1"
                {...field}
                onChange={(event) => {
                  field.onChange(event);
                  keepForm();
                }}
                autoFocus
                required
                readOnly={isSending}
                maxLength={MAX_LENGTH_POST_TITLE}
                invalid={!!errors.title}
                aria-describedby={errors.title ? 'post-title-error' : undefined}
              />
            )}
          />
          <InputError id="post-title-error" className="mt-2" message={errors.title?.message} />
        </div>
        <div>
          <InputLabel htmlFor="post-body">Post</InputLabel>
          <AudienceNotice id="post-body-readers" readers={readers} />
          <div className="mt-1">
            <Controller
              name="body"
              control={form.control}
              render={({ field }) => (
                <MarkdownEditor
                  id="post-body"
                  value={field.value}
                  onChange={(value) => {
                    field.onChange(value);
                    keepForm();
                  }}
                  onBlur={field.onBlur}
                  ref={field.ref}
                  renderPreview={renderPreview}
                  mentions={mentions}
                  images={images}
                  rows={POST_EDITOR_ROWS}
                  row={{ tall: true, missing, hint: sendKeyHint(verb) }}
                  onWaits={setWaits}
                  maxLength={MAX_LENGTH_POST_BODY}
                  readOnly={isSending}
                  invalid={!!errors.body}
                  aria-describedby={cn(errors.body && 'post-body-error', readers && 'post-body-readers') || undefined}
                />
              )}
            />
          </div>
          <InputError id="post-body-error" className="mt-2" message={errors.body?.message} />
        </div>
        {!post && canModerate && (
          <label className="flex min-h-11 cursor-pointer items-start gap-3">
            <Checkbox
              name="notify_now"
              checked={notifyNow}
              onChange={(event) => changeNotifyNow(event.target.checked)}
              aria-describedby="post-notify-now-hint"
            />
            <span>
              <span className="font-bold">Notify now</span>
              <span id="post-notify-now-hint" className="block text-sm text-muted">
                Members whose level is Everything get a notification after 5 minutes. Tick this to send it now. If you delete the post in
                those 5 minutes, nobody gets it.
              </span>
            </span>
          </label>
        )}
      </form>
    </Dialog>
  );
}

import type { SyntheticEvent } from 'react';
import { useEffect, useMemo, useRef, useState } from 'react';
import type { FieldErrors, Path } from 'react-hook-form';
import { Controller, useForm, useWatch } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { FaImage, FaTrash } from 'react-icons/fa6';
import type { Community, LockScreenForm as LockScreenFormValues, Space, SpaceLockScreen } from '@knowii/common';
import {
  ACCEPTED_IMAGE_TYPES,
  characterCount,
  knowiiApiClient,
  lockScreenFormSchema,
  lockScreenFormValues,
  lockScreenUpdateInput,
  MAX_LENGTH_LOCK_SCREEN_BODY,
  MAX_LENGTH_LOCK_SCREEN_IMAGE_ALT,
  MAX_LENGTH_LOCK_SCREEN_TITLE,
  MAX_UPLOAD_SIZE_BYTES,
  POST_EDITOR_ROWS,
} from '@knowii/common';
import type { SaveState } from '@/Components/ui';
import {
  Button,
  CharacterCount,
  CoverImage,
  InputError,
  InputLabel,
  MarkdownEditor,
  SaveStatus,
  Switch,
  TextInput,
  UPLOAD_WAITS,
  useFocusAfterRender,
  useFocusOnRefusal,
  useWaiting,
} from '@/Components/ui';
import { LeaveGuard } from '@/Components/LeaveGuard/LeaveGuard';
import { useImageUploader } from '@/Components/Uploads/use-image-uploader';
import { LockScreen } from './LockScreen';
import { WaysInFields } from './WaysInFields';

export const LOCK_SCREEN_WORDS = {
  switchLabel: 'Show this space to members without access, with a lock',
  switchName: (name: string, slug: string) => `Members without access see the name ${name} and the address .../space/${slug}.`,
  readers: 'Every member of the community who cannot open this space reads this page. Write nothing that is only for the members inside.',
  draft: 'Only a space for access groups can be shown with a lock. What you write here stays a draft.',
  title: 'Title',
  titleHint: 'Empty: the name of the space.',
  text: 'Text',
  image: 'Image',
  chooseImage: 'Choose an image',
  changeImage: 'Change the image',
  removeImage: 'Remove the image',
  imageFormats: `JPEG, PNG, WebP or GIF, ${MAX_UPLOAD_SIZE_BYTES / (1024 * 1024)} MB at most.`,
  imageUploaded: 'Image uploaded.',
  imageRemoved: 'Image removed.',
  imageAlt: 'Image description',
  imageAltHint: 'What the image shows, for people who cannot see it. Empty: the image is decorative.',
  // The upload needs a description: the description of the lock screen stays what the manager typed, also when empty
  imageUploadAlt: 'The image of a lock screen',
  save: 'Save',
  checkFields: 'Check the fields with a problem.',
  // The fields with a problem, named as the screen shows them: the focus stays on "Save" (design 6.4 point 6)
  checkNamedFields: (names: string[]) => `Check ${names.length === 1 ? '1 field' : `${names.length} fields`}: ${names.join(', ')}.`,
  preview: 'Preview',
  previewHint: 'What a member without access sees.',
  previewFailed: 'The preview of the text is not available. Try again in a moment.',
} as const;

// The wait before the preview of the text asks the server again, after the last key
const PREVIEW_DELAY_MS = 400;

interface LockScreenImage {
  cuid: string;
  url: string;
  width: number;
  height: number;
  srcset: string | null;
  sizes: string | null;
}

export interface LockScreenFormProps {
  community: Community;
  space: Space;
  /**
   * The lock screen as its writers read it (with `body`, `image_upload_cuid` and `show_locked`)
   */
  lockScreen: SpaceLockScreen;
  /**
   * A space for access groups of a shared community: the switch is offered. Otherwise the text is a draft
   */
  canShowLocked: boolean;
}

const WAY_IN_FIELD_NAMES: Record<string, string> = { name: 'the name', text: 'the short text', url: 'the link' };
const FIELD_ORDER = ['show_locked', 'title', 'body', 'image_upload_cuid', 'image_alt', 'ways_in'];

/**
 * The name of a field as the screen shows it, from its path (`ways_in.1.url` is "the link of way in 2")
 */
export function lockScreenFieldName(path: string): string {
  const [field, index, part] = path.split('.');
  if (field === 'ways_in' && index !== undefined) {
    const wayIn = `way in ${Number(index) + 1}`;
    return part === undefined ? wayIn : `${WAY_IN_FIELD_NAMES[part] ?? part} of ${wayIn}`;
  }
  const names: Record<string, string> = {
    show_locked: 'the switch',
    title: 'Title',
    body: 'Text',
    image_upload_cuid: 'Image',
    image_alt: 'Image description',
    ways_in: 'Ways in',
  };
  return names[field ?? ''] ?? path;
}

/**
 * The paths of the fields of a form with an error, in the order of the screen
 */
function errorPaths(errors: FieldErrors<LockScreenFormValues>): string[] {
  const paths: string[] = [];
  for (const field of FIELD_ORDER) {
    const error = errors[field as keyof LockScreenFormValues];
    if (!error) {
      continue;
    }
    if (field === 'ways_in' && Array.isArray(error)) {
      error.forEach((wayIn: Record<string, unknown> | undefined, index: number) => {
        for (const part of ['name', 'text', 'url']) {
          if (wayIn?.[part]) {
            paths.push(`ways_in.${index}.${part}`);
          }
        }
      });
    } else {
      paths.push(field);
    }
  }
  return paths;
}

function imageOf(lockScreen: SpaceLockScreen): LockScreenImage | null {
  const cuid = lockScreen.image_upload_cuid;
  if (!lockScreen.image || !cuid) {
    return null;
  }
  const { url, width, height, srcset, sizes } = lockScreen.image;
  return { cuid, url, width, height, srcset, sizes };
}

/**
 * The lock screen editor (#1421, ADR 0082, design 6.4 to 6.6): the switch and its content, saved together with one `PUT`.
 * Errors show next to their fields (`role="alert"`) and the focus stays where it is; a status line says "Saved". A page
 * with changes asks before it is left (`LeaveGuard`). The preview uses the lock screen of the lock page with the values
 * of the form, and the text rendered by the server without video players, as the save stores it.
 */
export function LockScreenForm({ community, space, lockScreen, canShowLocked }: LockScreenFormProps) {
  const images = useImageUploader(community.cuid);
  const renderPreview = useMemo(
    () => (markdown: string, signal: AbortSignal) => knowiiApiClient.markdown.preview(markdown, signal, community.cuid, { videos: false }),
    [community.cuid],
  );
  const form = useForm<LockScreenFormValues>({
    resolver: zodResolver(lockScreenFormSchema),
    defaultValues: lockScreenFormValues(lockScreen, space.show_locked ?? false),
    mode: 'onTouched',
    // Each error is next to its field, and the focus goes to the first one (design 6.4 point 6)
    shouldFocusError: false,
  });
  const { fields, refused } = useFocusOnRefusal<HTMLFormElement>();
  const waiting = useWaiting(fields);
  const [image, setImage] = useState<LockScreenImage | null>(() => imageOf(lockScreen));
  const [imageBusy, setImageBusy] = useState(false);
  const [imageError, setImageError] = useState<string | null>(null);
  const [imageStatus, setImageStatus] = useState('');
  const [saveState, setSaveState] = useState<SaveState>({ status: 'idle' });
  const imageInput = useRef<HTMLInputElement>(null);
  const imageButton = useRef<HTMLButtonElement>(null);
  const focusAfterRender = useFocusAfterRender();

  const values = useWatch({ control: form.control }) as LockScreenFormValues;
  const errors = form.formState.errors;
  const submitting = form.formState.isSubmitting;

  // The text of the preview: rendered by the server after a short wait, the last good render kept while the next one loads.
  // An empty text needs no request: the render shows no text and no failure (the state is written only by the request)
  const [previewHtml, setPreviewHtml] = useState<string>(lockScreen.body_html);
  const [renderFailed, setRenderFailed] = useState(false);
  const body = values.body ?? '';
  const bodyEmpty = body.trim() === '';
  const previewFailed = renderFailed && !bodyEmpty;
  useEffect(() => {
    if (bodyEmpty) {
      return;
    }
    const controller = new AbortController();
    const timer = window.setTimeout(() => {
      void renderPreview(body, controller.signal).then((html) => {
        if (controller.signal.aborted) {
          return;
        }
        setRenderFailed(html === null);
        if (html !== null) {
          setPreviewHtml(html);
        }
      });
    }, PREVIEW_DELAY_MS);
    return () => {
      window.clearTimeout(timer);
      controller.abort();
    };
  }, [body, bodyEmpty, renderPreview]);

  const chooseImage = async (file: File) => {
    setImageError(null);
    setImageStatus('');
    if (!(ACCEPTED_IMAGE_TYPES as readonly string[]).includes(file.type)) {
      setImageError('Choose a JPEG, PNG, WebP or GIF image.');
      return;
    }
    if (file.size > MAX_UPLOAD_SIZE_BYTES) {
      setImageError(`The image is too large (maximum ${MAX_UPLOAD_SIZE_BYTES / (1024 * 1024)} MB).`);
      return;
    }
    setImageBusy(true);
    waiting.onWaits('image')(UPLOAD_WAITS);
    const description = form.getValues('image_alt').trim() || LOCK_SCREEN_WORDS.imageUploadAlt;
    const result = await knowiiApiClient.communities.uploads.image(community.cuid, file, description);
    setImageBusy(false);
    waiting.onWaits('image')(null);
    if (imageInput.current) {
      imageInput.current.value = '';
    }
    if (!result.ok) {
      setImageError(result.message);
      return;
    }
    const { cuid, url, width, height } = result.data;
    setImage({ cuid, url, width, height, srcset: null, sizes: null });
    form.setValue('image_upload_cuid', cuid, { shouldDirty: true });
    setImageStatus(LOCK_SCREEN_WORDS.imageUploaded);
  };

  const removeImage = () => {
    setImage(null);
    setImageError(null);
    form.setValue('image_upload_cuid', null, { shouldDirty: true });
    setImageStatus(LOCK_SCREEN_WORDS.imageRemoved);
    // The button goes away with the image: the focus goes to the button that chooses an image
    focusAfterRender(() => imageButton.current);
  };

  const send = form.handleSubmit(
    async (data) => {
      setSaveState({ status: 'saving' });
      const result = await knowiiApiClient.communities.spaces.lockScreen.update(community.cuid, space.cuid, lockScreenUpdateInput(data));
      if (result.ok) {
        form.reset(lockScreenFormValues(result.data, data.show_locked));
        setImage(imageOf(result.data));
        setSaveState({ status: 'saved' });
        return;
      }
      // The errors of the server next to their fields: the keys are the paths of the form (`ways_in.2.url`)
      const shown: string[] = [];
      for (const [key, messages] of Object.entries(result.errors)) {
        const message = messages[0];
        if (!message) {
          continue;
        }
        if (key === 'image_upload_cuid') {
          setImageError(message);
          shown.push(key);
        } else if (/^(show_locked|title|body|image_alt|ways_in(\.\d+(\.(name|text|url))?)?)$/.test(key)) {
          form.setError(key as Path<LockScreenFormValues>, { message });
          shown.push(key);
        }
      }
      setSaveState({
        status: 'error',
        message: shown.length > 0 ? LOCK_SCREEN_WORDS.checkNamedFields(shown.map(lockScreenFieldName)) : result.message,
      });
      refused();
    },
    (errors) => {
      const paths = errorPaths(errors);
      setSaveState({
        status: 'error',
        message: paths.length > 0 ? LOCK_SCREEN_WORDS.checkNamedFields(paths.map(lockScreenFieldName)) : LOCK_SCREEN_WORDS.checkFields,
      });
      refused();
    },
  );

  const onSubmit = (event: SyntheticEvent<HTMLFormElement>) => {
    if (waiting.stops('save')) {
      event.preventDefault();
      setSaveState({ status: 'idle' });
      return;
    }
    void send(event);
  };

  const describedBy = (...ids: (string | false | undefined)[]) => ids.filter(Boolean).join(' ') || undefined;

  const preview: SpaceLockScreen = {
    space: {
      cuid: space.cuid,
      name: space.name,
      slug: space.slug,
      emoji: space.emoji,
      type: space.type,
      space_group_cuid: space.space_group_cuid,
      locked: true,
    },
    title: (values.title ?? '').trim() || space.name,
    body_html: bodyEmpty ? '' : previewHtml,
    image: image
      ? {
          url: image.url,
          width: image.width,
          height: image.height,
          srcset: image.srcset,
          sizes: image.sizes,
          alt: (values.image_alt ?? '').trim(),
        }
      : null,
    ways_in: (values.ways_in ?? []).map((wayIn) => ({
      name: wayIn.name.trim() || 'Way in',
      text: wayIn.text.trim(),
      url: wayIn.url.trim(),
    })),
  };

  return (
    <div className="grid grid-cols-1 gap-8 @4xl:grid-cols-2">
      <form ref={fields} onSubmit={onSubmit} noValidate className="flex min-w-0 flex-col gap-6">
        <LeaveGuard when={(form.formState.isDirty && !submitting) || waiting.isWaiting} />

        {canShowLocked ? (
          <div
            data-invalid={!!errors.show_locked || undefined}
            className="flex flex-col gap-2 rounded-lg border border-border bg-surface p-4"
          >
            <Controller
              name="show_locked"
              control={form.control}
              render={({ field }) => (
                <Switch
                  checked={field.value}
                  onChange={field.onChange}
                  label={LOCK_SCREEN_WORDS.switchLabel}
                  description={LOCK_SCREEN_WORDS.switchName(space.name, space.slug)}
                />
              )}
            />
            <p className="text-sm">{LOCK_SCREEN_WORDS.readers}</p>
            <InputError message={errors.show_locked?.message} />
          </div>
        ) : (
          <div role="note" className="flex flex-col gap-1 rounded-lg border border-border bg-well p-4 text-sm">
            <p className="font-bold">{LOCK_SCREEN_WORDS.draft}</p>
            <p>{LOCK_SCREEN_WORDS.readers}</p>
            <InputError message={errors.show_locked?.message} />
          </div>
        )}

        <div>
          <InputLabel htmlFor="lock-screen-title-field">{LOCK_SCREEN_WORDS.title}</InputLabel>
          <TextInput
            id="lock-screen-title-field"
            wrapperClassName="mt-1"
            placeholder={space.name}
            invalid={!!errors.title}
            aria-describedby={describedBy(errors.title && 'lock-screen-title-error', 'lock-screen-title-hint', 'lock-screen-title-count')}
            {...form.register('title')}
          />
          <p id="lock-screen-title-hint" className="mt-1 text-xs text-muted">
            {LOCK_SCREEN_WORDS.titleHint}
          </p>
          <CharacterCount id="lock-screen-title-count" length={characterCount(values.title ?? '')} max={MAX_LENGTH_LOCK_SCREEN_TITLE} />
          <InputError id="lock-screen-title-error" className="mt-1" message={errors.title?.message} />
        </div>

        <div>
          <InputLabel htmlFor="lock-screen-body">{LOCK_SCREEN_WORDS.text}</InputLabel>
          <div className="mt-1">
            <Controller
              name="body"
              control={form.control}
              render={({ field }) => (
                <MarkdownEditor
                  id="lock-screen-body"
                  value={field.value}
                  onChange={field.onChange}
                  onBlur={field.onBlur}
                  renderPreview={renderPreview}
                  rows={POST_EDITOR_ROWS}
                  invalid={!!errors.body}
                  images={images}
                  onWaits={waiting.onWaits('body')}
                  // A lock screen has no player (#1421)
                  videos={false}
                  aria-describedby={describedBy(errors.body && 'lock-screen-body-error', 'lock-screen-body-count')}
                />
              )}
            />
          </div>
          <CharacterCount id="lock-screen-body-count" length={characterCount(body)} max={MAX_LENGTH_LOCK_SCREEN_BODY} className="mt-1" />
          <InputError id="lock-screen-body-error" className="mt-1" message={errors.body?.message} />
        </div>

        <div role="group" aria-labelledby="lock-screen-image-label" className="flex flex-col gap-2">
          <p id="lock-screen-image-label" className="text-sm font-bold">
            {LOCK_SCREEN_WORDS.image}
          </p>
          {image && <CoverImage src={image.url} alt={(values.image_alt ?? '').trim()} className="max-w-md" />}
          <input
            ref={imageInput}
            id="lock-screen-image-file"
            type="file"
            accept={ACCEPTED_IMAGE_TYPES.join(',')}
            className="sr-only"
            tabIndex={-1}
            aria-hidden="true"
            onChange={(changeEvent) => {
              const file = changeEvent.target.files?.[0];
              if (file) {
                void chooseImage(file);
              }
            }}
          />
          <div className="flex flex-wrap items-center gap-2">
            <Button
              ref={imageButton}
              variant="secondary"
              className="h-11 md:h-10"
              loading={imageBusy}
              data-invalid={imageError !== null || undefined}
              leftIcon={<FaImage aria-hidden="true" />}
              aria-describedby={describedBy('lock-screen-image-hint', imageError !== null && 'lock-screen-image-error')}
              onClick={() => imageInput.current?.click()}
            >
              {image ? LOCK_SCREEN_WORDS.changeImage : LOCK_SCREEN_WORDS.chooseImage}
            </Button>
            {image && (
              <Button
                variant="ghost"
                className="h-11 md:h-10"
                disabled={imageBusy}
                leftIcon={<FaTrash aria-hidden="true" />}
                onClick={removeImage}
              >
                {LOCK_SCREEN_WORDS.removeImage}
              </Button>
            )}
          </div>
          <p id="lock-screen-image-hint" className="text-xs text-muted">
            {LOCK_SCREEN_WORDS.imageFormats}
          </p>
          <p role="status" aria-live="polite" className="sr-only">
            {imageStatus}
          </p>
          <InputError id="lock-screen-image-error" message={imageError ?? undefined} />
        </div>

        {image && (
          <div>
            <InputLabel htmlFor="lock-screen-image-alt">{LOCK_SCREEN_WORDS.imageAlt}</InputLabel>
            <TextInput
              id="lock-screen-image-alt"
              wrapperClassName="mt-1"
              invalid={!!errors.image_alt}
              aria-describedby={describedBy(
                errors.image_alt && 'lock-screen-image-alt-error',
                'lock-screen-image-alt-hint',
                'lock-screen-image-alt-count',
              )}
              {...form.register('image_alt')}
            />
            <p id="lock-screen-image-alt-hint" className="mt-1 text-xs text-muted">
              {LOCK_SCREEN_WORDS.imageAltHint}
            </p>
            <CharacterCount
              id="lock-screen-image-alt-count"
              length={characterCount(values.image_alt ?? '')}
              max={MAX_LENGTH_LOCK_SCREEN_IMAGE_ALT}
            />
            <InputError id="lock-screen-image-alt-error" className="mt-1" message={errors.image_alt?.message} />
          </div>
        )}

        <WaysInFields form={form} />

        <div className="flex flex-col items-start gap-1 border-t border-border pt-4">
          {/* loading: aria-busy and aria-disabled, the focus stays (Front-end rule 12) */}
          <Button type="submit" className="h-11 md:h-10" loading={submitting}>
            {LOCK_SCREEN_WORDS.save}
          </Button>
          <SaveStatus state={waiting.why === null ? saveState : { status: 'error', message: waiting.why }} />
        </div>
      </form>

      <section aria-labelledby="lock-screen-preview-title" className="flex min-w-0 flex-col gap-3 @4xl:sticky @4xl:top-4 @4xl:self-start">
        <div>
          <h2 id="lock-screen-preview-title" className="text-xl font-extrabold">
            {LOCK_SCREEN_WORDS.preview}
          </h2>
          <p className="text-sm text-muted">{LOCK_SCREEN_WORDS.previewHint}</p>
        </div>
        <div className="rounded-xl border border-border p-4">
          <LockScreen lockScreen={preview} communitySlug={community.slug} headingLevel={3} idPrefix="lock-screen-preview" />
        </div>
        {previewFailed && (
          <p role="status" className="text-sm text-muted">
            {LOCK_SCREEN_WORDS.previewFailed}
          </p>
        )}
      </section>
    </div>
  );
}

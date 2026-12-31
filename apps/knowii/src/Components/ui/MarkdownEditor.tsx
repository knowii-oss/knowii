import type { FocusEvent, KeyboardEvent, MouseEvent, ReactNode, Ref } from 'react';
import { useEffect, useId, useLayoutEffect, useRef, useState } from 'react';
import {
  FaBold,
  FaCircleQuestion,
  FaCode,
  FaFont,
  FaImage,
  FaItalic,
  FaLink,
  FaListOl,
  FaListUl,
  FaQuoteRight,
  FaVideo,
} from 'react-icons/fa6';
import { countMarkdownImages, markdownImage, MAX_IMAGES_PER_CONTENT, MAX_IMAGES_PER_INSERT, parseVideoUrl } from '@knowii/common';
import { activeEntryClasses } from './active-entry';
import { cn } from './cn';
import { FormattingHelp } from './FormattingHelp';
import type { ImageInsertPanelProps, PendingImageItem } from './ImageInsertPanel';
import { imageAltId, ImageInsertPanel } from './ImageInsertPanel';
import { MarkdownContent } from './MarkdownContent';
import type { MarkdownFormat, TextSelection } from './markdown-format';
import { applyMarkdownFormat, MARKDOWN_SHORTCUTS } from './markdown-format';
import { mergeRefs } from './merge-refs';
import { Spinner } from './Spinner';
import { formControlClasses } from './form-field';
import { isComposing } from './is-composing';
import { Button } from './Button';
import { TextInput } from './TextInput';
import { showCaret } from './show-caret';
import { useFieldInView } from './use-field-in-view';
import { useCoarsePointer } from './use-media-query';

export interface MarkdownEditorProps {
  id: string;
  value: string;
  onChange: (value: string) => void;
  onBlur?: () => void;
  /**
   * Renders the Markdown for the preview tab (the server renderer, so the preview equals the published content).
   * Returns null when the preview fails.
   */
  renderPreview: (markdown: string, signal: AbortSignal) => Promise<string | null>;
  rows?: number;
  maxLength?: number;
  placeholder?: string;
  disabled?: boolean;
  /**
   * The text cannot change for now, and the field keeps the focus: a form that goes away with the answer is on its way
   */
  readOnly?: boolean;
  invalid?: boolean;
  'aria-describedby'?: string | undefined;
  /**
   * Extra buttons at the end of the toolbar (for example an image upload)
   */
  toolbarExtra?: ReactNode;
  /**
   * Suggests members after "@": the text field keeps its role, with aria-autocomplete, aria-controls and
   * aria-activedescendant. Absent: no suggestions.
   */
  mentions?: MentionSource | undefined;
  /**
   * Uploads images (toolbar button, paste, drag and drop). Absent: no image upload.
   */
  images?: ImageUploader | undefined;
  /**
   * The address of a YouTube or Vimeo video becomes a player in the published text. False: no button and no help for one
   */
  videos?: boolean;
  /**
   * Keys of the text field, after the mention suggestions (they keep Enter, arrows and Escape while open). Call
   * preventDefault() to stop the default handling (for example Enter sends a chat message, #1185).
   */
  onKeyDown?: ((event: KeyboardEvent<HTMLTextAreaElement>) => void) | undefined;
  /**
   * The first field of a dialog or a drawer: Headless UI gives it the focus when it opens (data-autofocus)
   */
  autoFocus?: boolean;
  /**
   * One row where the editor has little room (#1582): the text field, which grows with its text, and a button that shows
   * the tabs, the toolbar and "Formatting help". "Little room" is the variant `compact-editor` of styles.css: a container
   * (`@container`, an element around the editor) under 36rem wide, or a window under 50rem high. With more room, nothing
   * changes.
   */
  compact?: boolean;
  /**
   * The field of a comment, a post or a page (#1581): a row in the box, under the text and under the preview. Where there is little
   * room (the variant `little-room` of styles.css: a box under 36rem wide, or a window under 30rem high), the tabs and the toolbar
   * fold as with `compact`, and the row has the two buttons that a phone needs, "Formatting and preview" and "Add images". The row
   * stays in the window while the person writes. `end`: the buttons that send, for a form that has no other place for them.
   * `tall`: a long text, whose field starts higher. `missing`: why the button that sends is off (`whatIsMissing`), said to a screen
   * reader too. `hint`: the key that sends (`sendKeyHint`), for a person with a mouse and with room, while nothing is missing
   */
  row?: { end?: ReactNode; tall?: boolean; missing?: string | null; hint?: string } | undefined;
  /**
   * An image without its description, or the address of a video, waits in the box and is not in the text (#1581): the words that say
   * how to go on, for `whatIsMissing`, and null once nothing waits. The form sends nothing meanwhile, and loses nothing in silence
   */
  onWaits?: ((words: string | null) => void) | undefined;
  /**
   * What the Enter key of an on-screen keyboard says
   */
  enterKeyHint?: 'enter' | 'send' | undefined;
  ref?: Ref<HTMLTextAreaElement>;
}

type Tab = 'write' | 'preview';

export interface MentionSuggestion {
  username: string;
  name: string;
}

export interface ImageUploader {
  /**
   * Returns the URL of the stored image, or an error message. `noRoom`: no other image finds room either (#1909), and `href`
   * is the page that shows what takes the room, for the people who can open it
   */
  upload: (file: File, alt: string) => Promise<{ url: string } | { error: string; noRoom?: { href: string | null } }>;
  maxSizeBytes: number;
  acceptedTypes: readonly string[];
}

/**
 * The images that wait for their descriptions and their uploads (#1207): up to MAX_IMAGES_PER_INSERT at a time
 */
interface PendingImages {
  items: PendingImageItem[];
  // Where to insert the images in the text
  position: number;
  // The uploads run
  busy: boolean;
  // A problem with the whole insert
  message: string | null;
  // There is no room for an image (#1909)
  noRoom?: ImageInsertPanelProps['noRoom'];
  // With `noRoom`: the text that the position is for
  text?: string;
}

export interface MentionSource {
  search: (query: string, signal: AbortSignal) => Promise<MentionSuggestion[]>;
}

// "@" at the start or after a space or an opening parenthesis, then the beginning of a username
const MENTION_TRIGGER = /(?:^|[\s(])@([a-zA-Z0-9-]{0,36})$/;
const MENTION_SEARCH_DELAY = 150;

/**
 * The mention being typed before the caret, or null.
 */
export function findMentionQuery(value: string, caret: number): { start: number; query: string } | null {
  const match = MENTION_TRIGGER.exec(value.slice(0, caret));
  if (!match) {
    return null;
  }
  const query = match[1] ?? '';
  return { start: caret - query.length - 1, query };
}

const TOOLBAR: { format: MarkdownFormat; label: string; icon: ReactNode; shortcut?: string }[] = [
  { format: 'bold', label: 'Bold', icon: <FaBold />, shortcut: 'Ctrl+B' },
  { format: 'italic', label: 'Italic', icon: <FaItalic />, shortcut: 'Ctrl+I' },
  { format: 'link', label: 'Link', icon: <FaLink />, shortcut: 'Ctrl+K' },
  { format: 'code', label: 'Code', icon: <FaCode />, shortcut: 'Ctrl+E' },
  { format: 'quote', label: 'Quote', icon: <FaQuoteRight /> },
  { format: 'bulletList', label: 'Bulleted list', icon: <FaListUl /> },
  { format: 'numberedList', label: 'Numbered list', icon: <FaListOl /> },
];

const showNow = (...parts: (Element | null)[]) => parts.forEach((part) => part?.scrollIntoView({ block: 'nearest', behavior: 'instant' }));

/**
 * Brings the parts in view, the last one for sure. The browser moves the page itself first (scroll anchoring, a keyboard that comes),
 * and a smooth move for the focus can still run: hence the second time
 */
const showSoon = (...parts: (Element | null)[]) => {
  const timers = [50, 400].map((delay) => window.setTimeout(() => showNow(...parts), delay));
  return () => timers.forEach((timer) => window.clearTimeout(timer));
};

// A button beside the text or under it, where there is little room only. It stays while it has the focus, also in a window that got
// higher
const ROW_BUTTON =
  'hidden focus:flex size-11 shrink-0 cursor-pointer items-center justify-center rounded-lg text-muted transition-colors hover:bg-overlay/10 hover:text-primary focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary';

/**
 * Markdown editor with a Write tab (textarea, formatting toolbar, keyboard shortcuts) and a Preview tab. The text has the font and the
 * size of the published text, at least 16 px: Safari on a phone zooms the page to a field with a smaller one (#1581). "Formatting help"
 * opens a table of the marks, and Escape closes it.
 * Tabs follow the WAI-ARIA tabs pattern: arrow keys move between them. With `compact` or `row`, the tabs and the toolbar fold where it
 * has little room.
 */
export function MarkdownEditor({
  id,
  value,
  onChange,
  onBlur,
  renderPreview,
  rows = 8,
  maxLength,
  placeholder,
  disabled = false,
  readOnly = false,
  invalid = false,
  'aria-describedby': ariaDescribedBy,
  toolbarExtra,
  mentions,
  images,
  videos = true,
  onKeyDown,
  autoFocus = false,
  compact = false,
  row,
  onWaits,
  enterKeyHint,
  ref,
}: MarkdownEditorProps) {
  const baseId = useId();
  const isLocked = disabled || readOnly;
  // For an upload that ends after the render that started it
  const locked = useRef(isLocked);
  useEffect(() => {
    locked.current = isLocked;
  }, [isLocked]);
  const [tab, setTab] = useState<Tab>('write');
  // An error is about the text: the editor shows it again, so that the focus can go there (`useFocusOnRefusal`)
  const [wasInvalid, setWasInvalid] = useState(invalid);
  if (invalid !== wasInvalid) {
    setWasInvalid(invalid);
    if (invalid) {
      setTab('write');
    }
  }
  // With `compact` or `row`: the member opened the tabs, the toolbar and the help
  const [toolsOpen, setToolsOpen] = useState(false);
  const [helpOpen, setHelpOpen] = useState(false);
  // The last rendered preview, and the Markdown it was rendered from: it is loading while they differ
  const [preview, setPreview] = useState<{ markdown: string; html: string | null } | null>(null);
  const textareaRef = useRef<HTMLTextAreaElement>(null);
  const pendingSelection = useRef<TextSelection | null>(null);
  const writeTabRef = useRef<HTMLButtonElement>(null);
  const fileInputRef = useRef<HTMLInputElement>(null);
  const [pendingImages, setPendingImages] = useState<PendingImages | null>(null);
  const [imageError, setImageError] = useState<string | null>(null);
  // The description field that gets the focus after the member chose or checked images
  const [imageFocus, setImageFocus] = useState<{ id: string } | null>(null);
  // A video address being added (#1206): it goes alone on its line, where the server turns it into a player
  const [pendingVideo, setPendingVideo] = useState<{ url: string; error: string | null; position: number; text: string } | null>(null);
  const [mention, setMention] = useState<{ start: number; query: string } | null>(null);
  const [suggestions, setSuggestions] = useState<{ query: string; items: MentionSuggestion[] }>({ query: '', items: [] });
  const [activeSuggestion, setActiveSuggestion] = useState(0);
  const listboxId = `${baseId}-mentions`;
  const visibleSuggestions = mention !== null && suggestions.query === mention.query ? suggestions.items : [];
  const suggestionsOpen = visibleSuggestions.length > 0;
  const previewTabRef = useRef<HTMLButtonElement>(null);
  const toolbarRef = useRef<HTMLDivElement>(null);
  const helpButtonRef = useRef<HTMLButtonElement>(null);
  // The button of the toolbar that is its tab stop: the last one that had the focus (toolbar pattern, #1651)
  const toolbarStop = useRef(0);
  // The text as it is now: the uploads take time, and the member can write (or send a chat message) meanwhile
  const latestValue = useRef(value);
  // The previews to release when the editor goes away with images that still wait
  const latestPendingImages = useRef<PendingImages | null>(null);

  useEffect(() => {
    latestValue.current = value;
  }, [value]);

  useEffect(() => {
    latestPendingImages.current = pendingImages;
  }, [pendingImages]);

  useEffect(() => () => latestPendingImages.current?.items.forEach((item) => URL.revokeObjectURL(item.previewUrl)), []);

  // The timer that closes the mention list after a blur. It is cleared when the editor goes away: a timer that fires
  // later would set state on a component that is gone (#1554)
  const mentionCloseTimer = useRef<number | null>(null);
  useEffect(
    () => () => {
      if (mentionCloseTimer.current !== null) {
        window.clearTimeout(mentionCloseTimer.current);
      }
    },
    [],
  );

  const writeTabId = `${baseId}-write-tab`;
  const previewTabId = `${baseId}-preview-tab`;
  const writePanelId = `${baseId}-write-panel`;
  const previewPanelId = `${baseId}-preview-panel`;
  const toolsId = `${baseId}-tools`;
  const helpId = `${baseId}-help`;
  const several = pendingImages !== null && pendingImages.items.length > 1;
  const waits = pendingImages
    ? pendingImages.noRoom
      ? `Go on without the ${several ? 'images' : 'image'}`
      : `Insert the ${several ? 'images or remove them' : 'image or remove it'}`
    : pendingVideo !== null && pendingVideo.url.trim() !== ''
      ? 'Insert the video or remove it'
      : null;
  const sayWaits = useRef(onWaits);
  useEffect(() => {
    sayWaits.current = onWaits;
  });
  useEffect(() => {
    if (waits === null) {
      return;
    }
    sayWaits.current?.(waits);
    return () => sayWaits.current?.(null);
  }, [waits]);

  const hasRow = row !== undefined;
  const missing = row?.missing ?? null;
  const missingId = `${baseId}-missing`;
  // In the preview the key does nothing: the field is out of view
  const hint = !useCoarsePointer() && missing === null && tab === 'write' ? row?.hint : undefined;
  // The preview keeps its tabs, whatever the room: they are the way back to the text. And nothing folds while it has the focus: a
  // window that gets lower would drop the focus of the keyboard
  const foldedClass =
    (compact || hasRow) && !toolsOpen && tab === 'write'
      ? hasRow
        ? 'little-room:not-focus-within:hidden'
        : 'compact-editor:not-focus-within:hidden'
      : undefined;
  const boxRef = useRef<HTMLDivElement>(null);
  // Its buttons take two lines where the text of the browser is larger: the margin of the field does not know it
  const rowRef = useRef<HTMLDivElement>(null);
  const toolsButtonRef = useRef<HTMLButtonElement>(null);
  // The button "Formatting and preview" shows only where there is little room
  const hasLittleRoom = () => (toolsButtonRef.current?.getClientRects().length ?? 0) > 0;

  useFieldInView(boxRef, textareaRef, hasRow);

  // The reason why the button is off comes under the text: in view for the person who writes, with the address of a video that waits.
  // The focus can come a moment later: a title that a person leaves for the text says that the text is missing
  useEffect(() => {
    if (missing === null) {
      return undefined;
    }
    const show = () => {
      const active = document.activeElement;
      if (boxRef.current?.contains(active)) {
        showNow(document.getElementById(missingId), active === textareaRef.current ? null : active);
      }
    };
    show();
    const timers = [50, 400].map((delay) => window.setTimeout(show, delay));
    return () => timers.forEach((timer) => window.clearTimeout(timer));
  }, [missing, missingId]);

  // The field grows with its text where there is little room: its row, or the button beside it, stays in the window. An empty field of
  // a comment too, because the comment that went out takes room above it
  useEffect(() => {
    const field = textareaRef.current;
    if (field && document.activeElement === field && (hasLittleRoom() || (hasRow && value === ''))) {
      showNow(rowRef.current, field);
    }
  }, [value, hasRow]);

  // The tools and the help open and close above the text: the text does not jump out of the window, and the field, which gets lower
  // for the tools, still shows the line with the caret. A help that opens is what the person asked for: its button comes last. In a
  // chat the text does, because the window shows both but for a very low one
  useEffect(() => {
    const field = textareaRef.current;
    if (field && document.activeElement === field) {
      showCaret(field);
      return showSoon(field);
    }
    return undefined;
  }, [toolsOpen]);
  useEffect(() => {
    const field = textareaRef.current;
    if (field && document.activeElement === field) {
      const opened = [field, document.getElementById(helpId), helpButtonRef.current];
      return showSoon(...(helpOpen ? (compact ? opened.reverse() : opened) : [field]));
    }
    return undefined;
  }, [helpOpen, helpId, compact]);

  // The box of a video comes in view with its buttons, above the keyboard of a phone, as the one of an image does
  const hasVideo = pendingVideo !== null;
  const videoError = pendingVideo?.error ?? null;
  useEffect(() => {
    const address = document.getElementById(`${baseId}-video-url`);
    return hasVideo && address ? showSoon(address.closest('[role="group"]'), address) : undefined;
  }, [hasVideo, videoError, baseId]);

  // Opened with a key, the tools get the focus: they are before the button. With a finger or a mouse the focus stays where it is, and
  // the keyboard of a phone stays open
  const focusesTools = useRef(false);
  const pressToolsButton = (event: MouseEvent<HTMLButtonElement>) => {
    focusesTools.current = event.detail === 0 && !toolsOpen;
    setToolsOpen(!toolsOpen);
  };
  useEffect(() => {
    if (toolsOpen && focusesTools.current) {
      focusesTools.current = false;
      writeTabRef.current?.focus();
    }
  }, [toolsOpen]);

  // A comment went out from the preview: the box shows its text again, empty, ready for the next one
  const [lastValue, setLastValue] = useState(value);
  const [emptiedPreviews, setEmptiedPreviews] = useState(0);
  if (lastValue !== value) {
    setLastValue(value);
    if (value === '' && tab === 'preview') {
      setTab('write');
      setEmptiedPreviews(emptiedPreviews + 1);
    }
  }
  useEffect(() => {
    // Not from a place that got the focus meanwhile: the title of a post, after "Discard"
    if (emptiedPreviews > 0 && (document.activeElement === document.body || boxRef.current?.contains(document.activeElement))) {
      textareaRef.current?.focus();
    }
  }, [emptiedPreviews]);

  // Restore the selection after a formatting command changed the value
  useEffect(() => {
    const selection = pendingSelection.current;
    const textarea = textareaRef.current;
    if (selection && textarea && textarea.value === selection.value) {
      textarea.focus();
      textarea.setSelectionRange(selection.selectionStart, selection.selectionEnd);
      showCaret(textarea);
      pendingSelection.current = null;
    }
  }, [value]);

  useEffect(() => {
    if (!mentions || mention === null || mention.query === '') {
      return;
    }
    const controller = new AbortController();
    const query = mention.query;
    const timer = window.setTimeout(() => {
      mentions.search(query, controller.signal).then((items) => {
        if (!controller.signal.aborted) {
          setSuggestions({ query, items });
          setActiveSuggestion(0);
        }
      });
    }, MENTION_SEARCH_DELAY);
    return () => {
      window.clearTimeout(timer);
      controller.abort();
    };
  }, [mention, mentions]);

  useEffect(() => {
    if (tab !== 'preview') {
      return;
    }
    const controller = new AbortController();
    renderPreview(value, controller.signal).then((html) => {
      if (!controller.signal.aborted) {
        setPreview({ markdown: value, html });
      }
    });
    return () => controller.abort();
  }, [tab, value, renderPreview]);

  const format = (command: MarkdownFormat) => {
    const textarea = textareaRef.current;
    if (!textarea || isLocked) {
      return;
    }
    const result = applyMarkdownFormat({ value, selectionStart: textarea.selectionStart, selectionEnd: textarea.selectionEnd }, command);
    pendingSelection.current = result;
    onChange(result.value);
  };

  // Move the focus to a description field: when images are chosen (the file picker had the focus), and when one
  // has no description at the insert
  useEffect(() => {
    if (!imageFocus) {
      return;
    }
    // After the browser gives the focus back to the file input (when the picker closes)
    const timer = window.setTimeout(() => {
      const description = document.getElementById(imageAltId(baseId, imageFocus.id));
      description?.focus();
      // The panel with its buttons, and the description alone where the panel has no room
      showNow(description?.closest('[role="group"]') ?? null, description);
    }, 50);
    return () => window.clearTimeout(timer);
  }, [imageFocus, baseId]);

  /**
   * Add images to the ones that wait (toolbar button, paste, drop): several at a time (#1207). Files of another
   * type, files that are too large and files over the limit per insert are left out, with a message.
   */
  const addImages = (files: File[]) => {
    if (!images || isLocked || files.length === 0 || pendingImages?.busy) {
      return;
    }
    const accepted = files.filter((file) => images.acceptedTypes.includes(file.type) && file.size <= images.maxSizeBytes);
    const waiting = pendingImages?.items ?? [];
    const added = accepted.slice(0, Math.max(0, MAX_IMAGES_PER_INSERT - waiting.length));

    const problems: string[] = [];
    if (files.some((file) => !images.acceptedTypes.includes(file.type))) {
      problems.push(files.length === 1 ? 'Choose a JPEG, PNG, WebP or GIF image.' : 'Choose JPEG, PNG, WebP or GIF images.');
    }
    if (files.some((file) => images.acceptedTypes.includes(file.type) && file.size > images.maxSizeBytes)) {
      const megabytes = Math.round(images.maxSizeBytes / 1024 / 1024);
      problems.push(
        files.length === 1 ? `The image is too large (maximum ${megabytes} MB).` : `An image is too large (maximum ${megabytes} MB).`,
      );
    }
    if (added.length < accepted.length) {
      problems.push(`You can add ${MAX_IMAGES_PER_INSERT} images at a time: the others were left out.`);
    }
    setImageError(problems.length > 0 ? problems.join(' ') : null);
    if (added.length === 0) {
      return;
    }

    const items: PendingImageItem[] = added.map((file) => ({
      id: crypto.randomUUID(),
      file,
      previewUrl: URL.createObjectURL(file),
      alt: '',
      error: null,
      status: 'waiting',
      url: null,
    }));
    setPendingImages({
      items: [...waiting, ...items],
      position: pendingImages?.position ?? textareaRef.current?.selectionStart ?? value.length,
      busy: false,
      message: null,
    });
    const first = items[0];
    if (first) {
      setImageFocus({ id: first.id });
    }
  };

  const cancelImages = () => {
    pendingImages?.items.forEach((item) => URL.revokeObjectURL(item.previewUrl));
    setPendingImages(null);
    setImageError(null);
    textareaRef.current?.focus();
  };

  /**
   * Upload the images that wait, one after the other, then write them in the text, one per line: images that follow
   * each other form a gallery. Nothing goes in the text before every upload worked; a second try uploads only the
   * images that failed. Without room for an image, the next images are not sent, and the member chooses how to go on.
   */
  const insertImages = async () => {
    if (!images || !pendingImages || pendingImages.busy || isLocked) {
      return;
    }
    const { position } = pendingImages;
    let items = pendingImages.items.map((item) =>
      item.alt.trim() === '' ? { ...item, error: 'Describe the image for people who cannot see it.' } : item,
    );
    const withoutAlt = items.find((item) => item.alt.trim() === '');
    if (withoutAlt) {
      setPendingImages({ ...pendingImages, items });
      setImageFocus({ id: withoutAlt.id });
      return;
    }
    const room = MAX_IMAGES_PER_CONTENT - countMarkdownImages(value);
    if (items.length > room) {
      setPendingImages({
        ...pendingImages,
        message:
          room <= 0
            ? `The text already has ${MAX_IMAGES_PER_CONTENT} images, the maximum.`
            : `A text holds ${MAX_IMAGES_PER_CONTENT} images at most: there is room for ${room} more. Remove ${items.length - room}.`,
      });
      return;
    }

    const show = (busy: boolean) => setPendingImages({ items, position, busy, message: null });
    for (const item of items) {
      if (item.status === 'uploaded') {
        continue;
      }
      items = items.map((other) => (other.id === item.id ? { ...other, status: 'uploading', error: null } : other));
      show(true);
      const result = await images.upload(item.file, item.alt.trim());
      if ('error' in result && result.noRoom) {
        items = items.map((other) => (other.id === item.id ? { ...other, status: 'waiting' } : other));
        const noRoom = { message: result.error, href: result.noRoom.href };
        setPendingImages({ items, position: positionNow(value, position), busy: false, message: null, noRoom, text: latestValue.current });
        return;
      }
      items = items.map((other) =>
        other.id !== item.id
          ? other
          : 'error' in result
            ? { ...other, status: 'failed', error: result.error }
            : { ...other, status: 'uploaded', url: result.url },
      );
    }
    // The text went out meanwhile and takes no more: the images wait for the next press, and nothing uploads twice
    if (items.some((item) => item.url === null) || locked.current) {
      show(false);
      return;
    }

    writeImages(items, positionNow(value, position));
  };

  /**
   * The text can differ from the one that the position is for: nothing that the member wrote meanwhile is lost. The images, or the video,
   * go where the caret is now, not in the middle of the new words
   */
  const positionNow = (text: string, position: number): number => {
    const current = latestValue.current;
    return current === text ? position : Math.min(textareaRef.current?.selectionStart ?? current.length, current.length);
  };

  /**
   * Write the uploaded images in the text, and close the panel
   */
  const writeImages = (items: PendingImageItem[], at: number) => {
    const markdown = items.flatMap((item) => (item.url === null ? [] : [markdownImage(item.alt.trim(), item.url)])).join('\n');
    const current = latestValue.current;
    const before = current.slice(0, at);
    const after = current.slice(at);
    const prefix = before === '' || before.endsWith('\n') ? '' : '\n';
    const suffix = after.startsWith('\n') ? '' : '\n';
    const next = `${before}${prefix}${markdown}${suffix}${after}`;
    const caret = before.length + prefix.length + markdown.length + suffix.length;
    items.forEach((item) => URL.revokeObjectURL(item.previewUrl));
    setPendingImages(null);
    setImageError(null);
    pendingSelection.current = { value: next, selectionStart: caret, selectionEnd: caret };
    onChange(next);
  };

  const openVideo = () => {
    // An address that waits stays
    setPendingVideo((open) => open ?? { url: '', error: null, position: textareaRef.current?.selectionStart ?? value.length, text: value });
    document.getElementById(`${baseId}-video-url`)?.focus();
  };

  const cancelVideo = () => {
    setPendingVideo(null);
    textareaRef.current?.focus();
  };

  const insertVideo = () => {
    if (!pendingVideo || isLocked) {
      return;
    }
    const url = pendingVideo.url.trim();
    if (parseVideoUrl(url) === null) {
      setPendingVideo({ ...pendingVideo, error: 'Enter the address of a YouTube or Vimeo video.' });
      return;
    }
    // A blank line before and after: a link alone in its paragraph becomes the video
    const at = positionNow(pendingVideo.text, pendingVideo.position);
    const before = value.slice(0, at);
    const after = value.slice(at);
    const prefix = before === '' || before.endsWith('\n\n') ? '' : before.endsWith('\n') ? '\n' : '\n\n';
    const suffix = after === '' ? '\n' : after.startsWith('\n\n') ? '' : after.startsWith('\n') ? '\n' : '\n\n';
    const next = `${before}${prefix}${url}${suffix}${after}`;
    const caret = before.length + prefix.length + url.length + suffix.length;
    setPendingVideo(null);
    pendingSelection.current = { value: next, selectionStart: caret, selectionEnd: caret };
    onChange(next);
  };

  const updateMention = (text: string, caret: number) => {
    if (!mentions) {
      return;
    }
    const found = findMentionQuery(text, caret);
    setMention((current) => (current?.start === found?.start && current?.query === found?.query ? current : found));
  };

  const insertMention = (suggestion: MentionSuggestion) => {
    const textarea = textareaRef.current;
    if (!textarea || isLocked || mention === null) {
      return;
    }
    const caret = textarea.selectionStart;
    const inserted = `@${suggestion.username} `;
    const next = `${value.slice(0, mention.start)}${inserted}${value.slice(caret)}`;
    const position = mention.start + inserted.length;
    pendingSelection.current = { value: next, selectionStart: position, selectionEnd: position };
    setMention(null);
    onChange(next);
  };

  /**
   * Escape closes what is open in the box first, not the reply or the dialog around it
   */
  const closesSomething = (event: KeyboardEvent<HTMLElement>): boolean => {
    if (event.key !== 'Escape' || event.defaultPrevented || isComposing(event) || tab !== 'write') {
      return false;
    }
    const folds = hasLittleRoom();
    if (helpOpen && (toolsOpen || !folds)) {
      setHelpOpen(false);
      // Not in the help itself, which goes away: a chat gives it the focus, because it scrolls
      if (document.getElementById(helpId)?.contains(document.activeElement)) {
        helpButtonRef.current?.focus();
      }
    } else if (toolsOpen && folds) {
      // From the text, the focus stays in the text
      if (document.getElementById(toolsId)?.contains(document.activeElement)) {
        toolsButtonRef.current?.focus();
      }
      setToolsOpen(false);
    } else {
      return false;
    }
    event.preventDefault();
    event.stopPropagation();
    event.nativeEvent.stopImmediatePropagation();
    return true;
  };

  // The member that the arrows chose is in view, also above the buttons of a dialog
  useEffect(() => {
    if (suggestionsOpen) {
      showNow(document.getElementById(`${listboxId}-${activeSuggestion}`));
    }
  }, [suggestionsOpen, activeSuggestion, listboxId]);

  const onTextareaKeyDown = (event: KeyboardEvent<HTMLTextAreaElement>) => {
    if (suggestionsOpen) {
      if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        const step = event.key === 'ArrowDown' ? 1 : -1;
        setActiveSuggestion((current) => (current + step + visibleSuggestions.length) % visibleSuggestions.length);
        return;
      }
      if (event.key === 'Enter' || event.key === 'Tab') {
        const suggestion = visibleSuggestions[activeSuggestion];
        if (suggestion) {
          event.preventDefault();
          insertMention(suggestion);
        }
        return;
      }
      if (event.key === 'Escape') {
        // Close the suggestions, not the dialog around the editor
        event.preventDefault();
        event.stopPropagation();
        event.nativeEvent.stopImmediatePropagation();
        setMention(null);
        return;
      }
    }

    if (closesSomething(event)) {
      return;
    }
    onKeyDown?.(event);
    if (event.defaultPrevented) {
      return;
    }

    if (!(event.ctrlKey || event.metaKey) || event.altKey || event.shiftKey) {
      return;
    }
    const command = MARKDOWN_SHORTCUTS[event.key.toLowerCase()];
    if (command) {
      event.preventDefault();
      format(command);
    }
  };

  // A press on a tool leaves the focus in the text: the keyboard of a phone stays open
  const keepsFocus = (event: MouseEvent) => {
    if (document.activeElement === textareaRef.current) {
      event.preventDefault();
    }
  };

  // The toolbar is one tab stop (#1651): every button but one gets tabIndex -1, also the ones of toolbarExtra. After
  // every render, as a button can come or go
  const toolbarButtons = () => Array.from(toolbarRef.current?.querySelectorAll<HTMLButtonElement>('button') ?? []);
  useLayoutEffect(() => {
    const buttons = toolbarButtons();
    const remembered = buttons[toolbarStop.current];
    const stop = remembered && !remembered.disabled ? remembered : buttons.find((button) => !button.disabled);
    buttons.forEach((button) => {
      button.tabIndex = button === stop ? 0 : -1;
    });
  });

  const onToolbarFocus = (event: FocusEvent<HTMLDivElement>) => {
    const buttons = toolbarButtons();
    const index = event.target instanceof HTMLButtonElement ? buttons.indexOf(event.target) : -1;
    if (index !== -1) {
      toolbarStop.current = index;
      buttons.forEach((button, position) => {
        button.tabIndex = position === index ? 0 : -1;
      });
    }
  };

  const onToolbarKeyDown = (event: KeyboardEvent<HTMLDivElement>) => {
    if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) {
      return;
    }
    const enabled = toolbarButtons().filter((button) => !button.disabled);
    const current = event.target instanceof HTMLButtonElement ? enabled.indexOf(event.target) : -1;
    if (current === -1) {
      return;
    }
    event.preventDefault();
    const next =
      event.key === 'Home'
        ? 0
        : event.key === 'End'
          ? enabled.length - 1
          : (current + (event.key === 'ArrowRight' ? 1 : -1) + enabled.length) % enabled.length;
    enabled[next]?.focus();
  };

  const selectTab = (next: Tab) => {
    setTab(next);
    (next === 'write' ? writeTabRef : previewTabRef).current?.focus();
  };

  const onTabKeyDown = (event: KeyboardEvent<HTMLButtonElement>) => {
    if (['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) {
      event.preventDefault();
      if (event.key === 'Home') {
        selectTab('write');
      } else if (event.key === 'End') {
        selectTab('preview');
      } else {
        selectTab(tab === 'write' ? 'preview' : 'write');
      }
    }
  };

  const tabClasses = (active: boolean) =>
    cn(
      'cursor-pointer rounded-t-md border-b-2 px-3 py-1.5 text-sm font-bold transition-colors',
      'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary',
      // Forced colors draw a transparent border: the tab that is not open takes the color of the page there
      active
        ? 'border-secondary-text text-primary'
        : 'border-transparent text-muted hover:text-primary forced-colors:border-[color:Canvas]',
    );

  // At the start of the row under the text, or beside the text of a chat
  const toolsButton = (
    <button
      ref={toolsButtonRef}
      type="button"
      aria-label="Formatting and preview"
      title="Formatting and preview"
      aria-expanded={toolsOpen}
      aria-controls={toolsId}
      onMouseDown={keepsFocus}
      onClick={pressToolsButton}
      className={cn(ROW_BUTTON, hasRow ? 'little-room:flex' : 'compact-editor:flex')}
    >
      <FaFont aria-hidden="true" />
    </button>
  );

  return (
    <div
      ref={boxRef}
      onKeyDown={closesSomething}
      className={cn('rounded-lg border bg-well', invalid ? 'border-danger' : 'border-border', hasRow && '@container')}
    >
      <div id={toolsId} className={cn('flex flex-wrap items-center justify-between gap-2 border-b border-border px-2 pt-1', foldedClass)}>
        <div role="tablist" aria-label="Editor mode" className="flex gap-1 large-text:flex-wrap">
          <button
            ref={writeTabRef}
            id={writeTabId}
            type="button"
            role="tab"
            aria-selected={tab === 'write'}
            aria-controls={writePanelId}
            tabIndex={tab === 'write' ? 0 : -1}
            onClick={() => setTab('write')}
            onKeyDown={onTabKeyDown}
            className={tabClasses(tab === 'write')}
          >
            Write
          </button>
          <button
            ref={previewTabRef}
            id={previewTabId}
            type="button"
            role="tab"
            aria-selected={tab === 'preview'}
            aria-controls={previewPanelId}
            tabIndex={tab === 'preview' ? 0 : -1}
            onClick={() => setTab('preview')}
            onKeyDown={onTabKeyDown}
            className={tabClasses(tab === 'preview')}
          >
            Preview
          </button>
        </div>
        <button
          ref={helpButtonRef}
          type="button"
          hidden={tab !== 'write'}
          title={compact ? 'Formatting help' : undefined}
          data-opens-help
          aria-expanded={helpOpen}
          aria-controls={helpId}
          onMouseDown={keepsFocus}
          onClick={() => setHelpOpen((open) => !open)}
          className="me-auto flex cursor-pointer items-center gap-1.5 rounded-md px-2 py-1.5 text-sm text-muted transition-colors hover:text-primary focus-visible:outline-2 focus-visible:outline-primary max-md:min-h-11"
        >
          <FaCircleQuestion aria-hidden="true" />
          <span className={cn(compact && 'compact-editor:sr-only')}>Formatting help</span>
        </button>
        {tab === 'write' && (
          <div
            ref={toolbarRef}
            role="toolbar"
            aria-label="Formatting"
            aria-controls={id}
            onMouseDown={keepsFocus}
            onFocus={onToolbarFocus}
            onKeyDown={onToolbarKeyDown}
            // One line on a phone, whatever the number of buttons, and two for a person who makes the text of the browser larger
            className="flex flex-wrap gap-0.5 pb-1 max-sm:w-full max-sm:gap-0 max-sm:[&>button]:max-w-10 max-sm:[&>button]:grow max-sm:[&>button]:basis-6"
          >
            {TOOLBAR.map((item) => (
              <button
                key={item.format}
                type="button"
                aria-label={item.shortcut ? `${item.label} (${item.shortcut})` : item.label}
                title={item.shortcut ? `${item.label} (${item.shortcut})` : item.label}
                disabled={isLocked}
                onClick={() => format(item.format)}
                className="flex size-8 cursor-pointer items-center justify-center rounded-md text-muted transition-colors hover:bg-overlay/10 hover:text-primary focus-visible:outline-2 focus-visible:outline-primary disabled:cursor-not-allowed disabled:opacity-50"
              >
                <span aria-hidden="true">{item.icon}</span>
              </button>
            ))}
            {images && (
              <>
                <button
                  type="button"
                  aria-label="Add images"
                  title={`Add images (or paste them, or drop them on the text), up to ${MAX_IMAGES_PER_INSERT} at a time`}
                  disabled={isLocked}
                  onClick={() => fileInputRef.current?.click()}
                  className="flex size-8 cursor-pointer items-center justify-center rounded-md text-muted transition-colors hover:bg-overlay/10 hover:text-primary focus-visible:outline-2 focus-visible:outline-primary disabled:cursor-not-allowed disabled:opacity-50"
                >
                  <FaImage aria-hidden="true" />
                </button>
                <input
                  ref={fileInputRef}
                  type="file"
                  accept={images.acceptedTypes.join(',')}
                  multiple
                  className="sr-only"
                  tabIndex={-1}
                  aria-hidden="true"
                  onChange={(event) => {
                    addImages(Array.from(event.target.files ?? []));
                    event.target.value = '';
                  }}
                />
              </>
            )}
            {videos && (
              <button
                type="button"
                aria-label="Add a video"
                title="Add a YouTube or Vimeo video"
                disabled={isLocked}
                onClick={openVideo}
                className="flex size-8 cursor-pointer items-center justify-center rounded-md text-muted transition-colors hover:bg-overlay/10 hover:text-primary focus-visible:outline-2 focus-visible:outline-primary disabled:cursor-not-allowed disabled:opacity-50"
              >
                <FaVideo aria-hidden="true" />
              </button>
            )}
            {toolbarExtra}
          </div>
        )}
      </div>

      <div
        id={helpId}
        hidden={!helpOpen || tab !== 'write'}
        // In a low place the table scrolls in itself, and the text stays under it
        {...((compact || hasRow) && { role: 'region', 'aria-label': 'Formatting help', tabIndex: 0 })}
        className={cn(
          'border-b border-border bg-surface px-3 py-2',
          (compact || hasRow) && 'focus-visible:-outline-offset-2',
          compact && 'compact-editor:max-h-[18dvh] compact-editor:overflow-y-auto',
          hasRow && 'little-room:max-h-[25dvh] little-room:overflow-y-auto',
          foldedClass,
        )}
      >
        <FormattingHelp mentions={mentions !== undefined} videos={videos} />
      </div>

      <div id={writePanelId} role="tabpanel" aria-labelledby={writeTabId} hidden={tab !== 'write'}>
        {/* With large text on a phone, the button goes under the field, which keeps the width */}
        <div className={cn(compact && 'flex items-end large-text:flex-col-reverse large-text:items-stretch')}>
          {compact && toolsButton}
          <div
            // The copy of the text gives the height where the browser has no `field-sizing` (`grows-with-copy`, styles.css). The
            // letters are the ones of the field
            {...((compact || hasRow) && {
              className: cn(
                'w-full min-w-0 text-base',
                hasRow ? 'little-room:grows-with-copy' : 'compact-editor:grows-with-copy',
                // The limits of the field and of its copy. The open tools take room: the field gives it, and the row stays in the window
                !hasRow
                  ? cn('[--field-min:2.75rem]', toolsOpen ? '[--field-max:min(10rem,22dvh)]' : '[--field-max:min(10rem,40dvh)]')
                  : toolsOpen
                    ? '[--field-min:4rem] [--field-max:min(12rem,22dvh)]'
                    : row.tall
                      ? '[--field-min:min(8rem,30dvh)] [--field-max:min(20rem,40dvh)]'
                      : '[--field-min:2.75rem] [--field-max:min(12rem,40dvh)]',
              ),
              'data-text': value === '' ? placeholder : value,
            })}
          >
            <textarea
              ref={mergeRefs(textareaRef, ref)}
              id={id}
              // The text takes its direction from its own letters while the person types
              dir="auto"
              value={value}
              onChange={(event) => {
                onChange(event.target.value);
                updateMention(event.target.value, event.target.selectionStart);
              }}
              onSelect={(event) => updateMention(event.currentTarget.value, event.currentTarget.selectionStart)}
              onBlur={() => {
                // Let a click on a suggestion land before closing the list
                if (mentionCloseTimer.current !== null) {
                  window.clearTimeout(mentionCloseTimer.current);
                }
                mentionCloseTimer.current = window.setTimeout(() => {
                  mentionCloseTimer.current = null;
                  setMention(null);
                }, 150);
                onBlur?.();
              }}
              onKeyDown={onTextareaKeyDown}
              {...(autoFocus ? { 'data-autofocus': true } : {})}
              onPaste={(event) => {
                const files = Array.from(event.clipboardData.files).filter((item) => item.type.startsWith('image/'));
                // Text from a word processor or a spreadsheet comes with a picture of itself: the text is what the
                // member pastes
                if (images && files.length > 0 && event.clipboardData.getData('text/plain') === '') {
                  event.preventDefault();
                  addImages(files);
                }
              }}
              onDragOver={(event) => {
                if (images && event.dataTransfer.types.includes('Files')) {
                  event.preventDefault();
                }
              }}
              onDrop={(event) => {
                // Every dropped file stops here: the browser would open a file that is not an image in place of the
                // page, and the text would be lost. addImages says which files it refuses
                const files = Array.from(event.dataTransfer.files);
                if (images && files.length > 0) {
                  event.preventDefault();
                  addImages(files);
                }
              }}
              // The textarea keeps its role (a combobox role is not allowed on a textarea, #1651): it says that it suggests
              // a list, which list while it is open, and the member that Enter inserts
              {...(mentions
                ? {
                    'aria-autocomplete': 'list' as const,
                    ...(suggestionsOpen ? { 'aria-controls': listboxId, 'aria-activedescendant': `${listboxId}-${activeSuggestion}` } : {}),
                  }
                : {})}
              rows={rows}
              maxLength={maxLength}
              placeholder={placeholder}
              disabled={disabled}
              readOnly={readOnly}
              aria-invalid={invalid || undefined}
              aria-describedby={[ariaDescribedBy, missing === null ? null : missingId].filter(Boolean).join(' ') || undefined}
              {...(enterKeyHint ? { enterKeyHint } : {})}
              className={cn(
                formControlClasses,
                'block w-full resize-y rounded-t-none border-0 bg-transparent px-3 py-2 text-base',
                compact &&
                  'scroll-mb-3 compact-editor:field-sizing-content compact-editor:max-h-(--field-max) compact-editor:min-h-(--field-min) compact-editor:min-w-0 compact-editor:resize-none compact-editor:py-2.5',
                // The row comes into view with the field
                hasRow && (missing === null ? 'scroll-mb-16' : 'scroll-mb-24'),
                hasRow &&
                  'scroll-mt-2 little-room:field-sizing-content little-room:max-h-(--field-max) little-room:min-h-(--field-min) little-room:resize-none little-room:py-2.5',
                foldedClass && (hasRow ? 'little-room:rounded-lg' : 'compact-editor:rounded-lg'),
              )}
            />
          </div>
        </div>
        {imageError && (
          <p role="alert" className="px-3 pb-2 text-sm text-danger-text">
            {imageError}
          </p>
        )}
        {pendingImages && (
          <ImageInsertPanel
            baseId={baseId}
            items={pendingImages.items}
            busy={pendingImages.busy}
            message={pendingImages.message}
            noRoom={pendingImages.noRoom ?? null}
            onInsertUploaded={() => {
              if (!isLocked) {
                writeImages(pendingImages.items, positionNow(pendingImages.text ?? value, pendingImages.position));
              }
            }}
            onChange={(items) => setPendingImages({ ...pendingImages, items, message: null, noRoom: null })}
            onInsert={() => void insertImages()}
            onCancel={cancelImages}
            // Escape loses no description: the images wait, and the form says it
            onEscape={() => (pendingImages.items.some((item) => item.alt.trim() !== '') ? textareaRef.current?.focus() : cancelImages())}
          />
        )}
        {pendingVideo && (
          <div
            role="group"
            aria-label="Add a video"
            data-waits={waits !== null || undefined}
            className="mx-2 mb-2 flex flex-col gap-2 rounded-lg border border-border bg-surface p-3"
          >
            <label htmlFor={`${baseId}-video-url`} className="text-sm font-bold">
              Video address (YouTube or Vimeo)
            </label>
            <TextInput
              id={`${baseId}-video-url`}
              type="url"
              autoFocus
              value={pendingVideo.url}
              maxLength={500}
              placeholder="https://www.youtube.com/watch?v=..."
              // The error of the address, then the hint (#1651)
              aria-describedby={
                pendingVideo.error !== null ? `${baseId}-video-url-error ${baseId}-video-url-hint` : `${baseId}-video-url-hint`
              }
              invalid={pendingVideo.error !== null}
              onChange={(event) => setPendingVideo({ ...pendingVideo, url: event.target.value, error: null })}
              onKeyDown={(event) => {
                if (event.key === 'Enter') {
                  event.preventDefault();
                  insertVideo();
                }
                if (event.key === 'Escape') {
                  // For the video, not for the dialog around the editor. An address stays, and the form says that it waits
                  event.preventDefault();
                  event.stopPropagation();
                  event.nativeEvent.stopImmediatePropagation();
                  if (pendingVideo.url.trim() === '') {
                    cancelVideo();
                  } else {
                    textareaRef.current?.focus();
                  }
                }
              }}
            />
            <p id={`${baseId}-video-url-hint`} className="text-xs text-muted">
              The video plays in the text. Nothing loads from YouTube or Vimeo before a reader presses Play.
            </p>
            {pendingVideo.error && (
              <p id={`${baseId}-video-url-error`} role="alert" className="text-sm text-danger-text">
                {pendingVideo.error}
              </p>
            )}
            <div className="flex flex-wrap-reverse justify-end gap-2">
              <Button size="sm" variant="secondary" onClick={cancelVideo} className="max-md:h-11">
                Remove the video
              </Button>
              <Button size="sm" onClick={insertVideo} data-goes-on className="max-md:h-11">
                Insert the video
              </Button>
            </div>
          </div>
        )}
        {mentions && (
          <ul
            id={listboxId}
            role="listbox"
            aria-label="Members to mention"
            hidden={!suggestionsOpen}
            className="mx-2 mb-2 flex max-h-56 flex-col overflow-y-auto rounded-lg border border-border bg-surface-elevated p-1 shadow-xl"
          >
            {visibleSuggestions.map((suggestion, index) => (
              <li
                key={suggestion.username}
                id={`${listboxId}-${index}`}
                role="option"
                aria-selected={index === activeSuggestion}
                data-focus={index === activeSuggestion ? '' : undefined}
                onMouseDown={(event) => {
                  // Keep the focus in the textarea
                  event.preventDefault();
                  insertMention(suggestion);
                }}
                className={cn(
                  'flex cursor-pointer items-baseline gap-2 rounded-md px-3 py-1.5 text-sm text-primary/90 data-focus:text-primary',
                  activeEntryClasses,
                )}
              >
                <span className="font-bold">@{suggestion.username}</span>{' '}
                <span dir="auto" className="truncate text-xs text-muted">
                  {suggestion.name}
                </span>
              </li>
            ))}
          </ul>
        )}
      </div>

      <div id={previewPanelId} role="tabpanel" aria-labelledby={previewTabId} hidden={tab !== 'preview'} className="min-h-32 px-3 py-2">
        {tab === 'preview' &&
          (preview?.markdown !== value ? (
            <Spinner label="Loading the preview" />
          ) : preview.html === null ? null : value.trim() === '' ? (
            <p className="text-sm text-muted">Nothing to preview yet.</p>
          ) : (
            <MarkdownContent html={preview.html} />
          ))}
        {/* In the page, empty, while the preview loads: a screen reader announces the failure (#1651) */}
        <p role="status" className="text-sm text-danger-text">
          {tab === 'preview' && preview?.markdown === value && preview.html === null
            ? 'The preview is not available. Try again in a moment.'
            : null}
        </p>
      </div>

      {/* Under both panels: a person sends from the preview too */}
      {row && (
        <div
          ref={rowRef}
          className={cn(
            // Without a word and without a button, it takes no room. It is there, so that a screen reader says the word that comes
            'relative flex flex-wrap items-center gap-1 px-1',
            row.end || missing !== null || hint ? 'min-h-11 py-1' : tab === 'write' && 'little-room:min-h-11 little-room:py-1',
          )}
        >
          <p
            id={missingId}
            role="status"
            className="min-w-0 basis-full px-2 pt-1.5 text-sm font-bold empty:sr-only @xl:order-1 @xl:basis-auto @xl:pt-0"
          >
            {missing}
          </p>
          {hint && <p className="px-2 text-xs text-muted little-room:hidden">{hint}</p>}
          {tab === 'write' && toolsButton}
          {images && tab === 'write' && !toolsOpen && (
            <button
              type="button"
              aria-label="Add images"
              title="Add images"
              disabled={isLocked}
              onClick={() => fileInputRef.current?.click()}
              className={cn(ROW_BUTTON, 'little-room:flex disabled:cursor-not-allowed disabled:opacity-50')}
            >
              <FaImage aria-hidden="true" />
            </button>
          )}
          {/* Three buttons take two lines on a phone */}
          {row.end && <div className="order-2 ms-auto flex flex-wrap items-center justify-end gap-2 pe-1">{row.end}</div>}
        </div>
      )}
    </div>
  );
}

import { useState } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { stubPointer } from '@/test-utils/pointer';
import { activeEntryClasses } from './active-entry';
import type { ImageUploader, MentionSource } from './MarkdownEditor';
import type { MarkdownEditorProps } from './MarkdownEditor';
import { findMentionQuery, MarkdownEditor } from './MarkdownEditor';
import * as caret from './show-caret';

function Harness({
  renderPreview,
  mentions,
  images,
  initial = '',
  compact = false,
  invalid = false,
  readOnly = false,
  videos = true,
  row,
}: {
  renderPreview: (markdown: string, signal: AbortSignal) => Promise<string | null>;
  mentions?: MentionSource;
  images?: ImageUploader;
  initial?: string;
  compact?: boolean;
  invalid?: boolean;
  readOnly?: boolean;
  videos?: boolean;
  row?: MarkdownEditorProps['row'];
}) {
  const [value, setValue] = useState(initial);
  return (
    <>
      <label htmlFor="body">Body</label>
      <MarkdownEditor
        id="body"
        value={value}
        onChange={setValue}
        renderPreview={renderPreview}
        mentions={mentions}
        images={images}
        compact={compact}
        invalid={invalid}
        readOnly={readOnly}
        videos={videos}
        row={row}
      />
    </>
  );
}

describe('findMentionQuery', () => {
  it('finds the username being typed after an @', () => {
    expect(findMentionQuery('Hi @ad', 6)).toEqual({ start: 3, query: 'ad' });
    expect(findMentionQuery('@', 1)).toEqual({ start: 0, query: '' });
    expect(findMentionQuery('(@grace', 7)).toEqual({ start: 1, query: 'grace' });
  });

  it('ignores email addresses and finished mentions', () => {
    expect(findMentionQuery('me@ad', 5)).toBeNull();
    expect(findMentionQuery('@ada done', 9)).toBeNull();
  });
});

describe('MarkdownEditor', () => {
  it('formats the text with a keyboard shortcut and with the toolbar', async () => {
    render(<Harness renderPreview={vi.fn()} />);
    const textarea = screen.getByRole('textbox', { name: 'Body' });

    await userEvent.type(textarea, 'hi');
    textarea.focus();
    (textarea as HTMLTextAreaElement).setSelectionRange(0, 2);
    await userEvent.keyboard('{Control>}b{/Control}');
    expect(textarea).toHaveValue('**hi**');

    await userEvent.click(screen.getByRole('button', { name: 'Italic (Ctrl+I)' }));
    expect(textarea).toHaveValue('**_hi_**');
    expect(screen.getByRole('toolbar', { name: 'Formatting' })).toBeInTheDocument();
  });

  it('switches to the preview with the arrow keys and shows the rendered HTML', async () => {
    const renderPreview = vi.fn().mockResolvedValue('<p><strong>hi</strong></p>');
    render(<Harness renderPreview={renderPreview} />);
    await userEvent.type(screen.getByRole('textbox', { name: 'Body' }), '**hi**');

    const writeTab = screen.getByRole('tab', { name: 'Write' });
    expect(writeTab).toHaveAttribute('aria-selected', 'true');
    writeTab.focus();
    await userEvent.keyboard('{ArrowRight}');

    const previewTab = screen.getByRole('tab', { name: 'Preview' });
    expect(previewTab).toHaveAttribute('aria-selected', 'true');
    expect(previewTab).toHaveFocus();
    await waitFor(() => expect(screen.getByRole('tabpanel', { name: 'Preview' })).toContainHTML('<strong>hi</strong>'));
    expect(renderPreview).toHaveBeenCalledWith('**hi**', expect.any(AbortSignal));
    expect(screen.queryByRole('toolbar')).not.toBeInTheDocument();
  });

  it('shows the text again when it has an error, and leaves the preview to the person after that', async () => {
    const renderPreview = vi.fn().mockResolvedValue('<p>hi</p>');
    const { rerender } = render(<Harness renderPreview={renderPreview} initial="hi" />);
    const preview = screen.getByRole('tab', { name: 'Preview' });
    await userEvent.click(preview);

    rerender(<Harness renderPreview={renderPreview} initial="hi" invalid />);
    expect(screen.getByRole('textbox', { name: 'Body' })).toBeVisible();
    expect(screen.getByRole('tab', { name: 'Write' })).toHaveAttribute('aria-selected', 'true');

    await userEvent.click(preview);
    expect(preview).toHaveAttribute('aria-selected', 'true');
    rerender(<Harness renderPreview={renderPreview} initial="hi" />);
    expect(preview).toHaveAttribute('aria-selected', 'true');
  });

  it('says when the preview fails', async () => {
    render(<Harness renderPreview={vi.fn().mockResolvedValue(null)} />);
    await userEvent.type(screen.getByRole('textbox', { name: 'Body' }), 'x');
    await userEvent.click(screen.getByRole('tab', { name: 'Preview' }));

    expect(await screen.findByText(/The preview is not available/)).toBeInTheDocument();
  });

  it('suggests members after @ and inserts the chosen one with the keyboard', async () => {
    const search = vi.fn().mockResolvedValue([
      { username: 'ada', name: 'Ada Lovelace' },
      { username: 'adam', name: 'Adam Smith' },
    ]);
    render(<Harness renderPreview={vi.fn()} mentions={{ search }} />);
    // The textarea keeps its role (#1651)
    const textarea = screen.getByRole('textbox', { name: 'Body' });
    expect(textarea).toHaveAttribute('aria-autocomplete', 'list');
    expect(textarea).not.toHaveAttribute('aria-controls');

    await userEvent.type(textarea, 'Thanks @ad');
    const listbox = await screen.findByRole('listbox', { name: 'Members to mention' });
    expect(search).toHaveBeenCalledWith('ad', expect.any(AbortSignal));
    expect(textarea).toHaveAttribute('aria-controls', listbox.id);
    expect(screen.getByRole('option', { name: /@ada Ada Lovelace/ })).toHaveAttribute('aria-selected', 'true');

    await userEvent.keyboard('{ArrowDown}');
    expect(screen.getByRole('option', { name: /@adam/ })).toHaveAttribute('aria-selected', 'true');
    expect(textarea).toHaveAttribute('aria-activedescendant', `${listbox.id}-1`);
    // The member that Enter takes has an outline, not only a fill (#1602)
    expect(screen.getByRole('option', { name: /@adam/ })).toHaveClass(...activeEntryClasses.split(' '));
    expect(screen.getByRole('option', { name: /@adam/ })).toHaveAttribute('data-focus');
    expect(screen.getByRole('option', { name: /@ada Ada Lovelace/ })).not.toHaveAttribute('data-focus');

    await userEvent.keyboard('{Enter}');
    expect(textarea).toHaveValue('Thanks @adam ');
    expect(listbox).not.toBeVisible();
  });

  it('closes the suggestions with Escape', async () => {
    render(<Harness renderPreview={vi.fn()} mentions={{ search: vi.fn().mockResolvedValue([{ username: 'ada', name: 'Ada' }]) }} />);
    const textarea = screen.getByRole('textbox', { name: 'Body' });
    await userEvent.type(textarea, '@a');
    await screen.findByRole('option');

    await userEvent.keyboard('{Escape}');
    expect(textarea).not.toHaveAttribute('aria-controls');
    expect(textarea).not.toHaveAttribute('aria-activedescendant');
    expect(textarea).toHaveValue('@a');
  });

  it('clears the timer of the mention list when the editor goes away (#1554)', () => {
    vi.useFakeTimers();
    try {
      const { unmount } = render(<Harness renderPreview={vi.fn()} />);
      fireEvent.blur(screen.getByLabelText('Body'));
      expect(vi.getTimerCount()).toBe(1);

      unmount();
      expect(vi.getTimerCount()).toBe(0);
    } finally {
      vi.useRealTimers();
    }
  });

  it('starts one timer for two blurs in a row', () => {
    vi.useFakeTimers();
    try {
      render(<Harness renderPreview={vi.fn()} />);
      const textarea = screen.getByLabelText('Body');
      fireEvent.blur(textarea);
      fireEvent.blur(textarea);
      expect(vi.getTimerCount()).toBe(1);
    } finally {
      vi.useRealTimers();
    }
  });

  it('asks for the alt text, uploads the image and inserts it', async () => {
    URL.createObjectURL = vi.fn(() => 'blob:preview');
    URL.revokeObjectURL = vi.fn();
    const upload = vi.fn().mockResolvedValue({ url: '/storage/uploads/a.webp' });
    const images: ImageUploader = { upload, maxSizeBytes: 1000, acceptedTypes: ['image/png'] };
    const { container } = render(<Harness renderPreview={vi.fn()} images={images} />);
    await userEvent.type(screen.getByRole('textbox', { name: 'Body' }), 'Look:');

    const shown = vi.spyOn(Element.prototype, 'scrollIntoView');
    const file = new File(['png'], 'shot.png', { type: 'image/png' });
    await userEvent.upload(container.querySelector('input[type=file]') as HTMLInputElement, file);

    const panel = screen.getByRole('group', { name: 'Add an image' });
    const alt = screen.getByRole('textbox', { name: 'Image description (alt text)' });
    await waitFor(() => expect(alt).toHaveFocus());
    // Its buttons are in the window too, above the keyboard of a phone (#1581)
    expect(shown.mock.contexts.slice(-2)).toEqual([panel, alt]);
    expect(shown).toHaveBeenLastCalledWith({ block: 'nearest', behavior: 'instant' });
    // Two rows where the long words have no room in one
    expect(screen.getByRole('button', { name: 'Remove the image' }).parentElement).toHaveClass('flex-wrap-reverse');
    await userEvent.click(screen.getByRole('button', { name: 'Insert the image' }));
    expect(await screen.findByText('Describe the image for people who cannot see it.')).toBeInTheDocument();
    expect(upload).not.toHaveBeenCalled();

    await userEvent.type(alt, 'A [[chart]{Enter}');
    expect(upload).toHaveBeenCalledWith(file, 'A [chart]');
    expect(screen.getByRole('textbox', { name: 'Body' })).toHaveValue('Look:\n![A chart](/storage/uploads/a.webp)\n');
    expect(panel).not.toBeInTheDocument();
  });

  it('refuses files of the wrong type or size before uploading', async () => {
    const images: ImageUploader = { upload: vi.fn(), maxSizeBytes: 2, acceptedTypes: ['image/png'] };
    const { container } = render(<Harness renderPreview={vi.fn()} images={images} />);
    const input = container.querySelector('input[type=file]') as HTMLInputElement;

    await userEvent.upload(input, new File(['too big'], 'big.png', { type: 'image/png' }));
    expect(screen.getByRole('alert')).toHaveTextContent(/too large/);
    expect(screen.queryByRole('group', { name: 'Add an image' })).not.toBeInTheDocument();
  });

  const png = (name: string) => new File(['png'], name, { type: 'image/png' });
  const uploader = (upload: ImageUploader['upload']): ImageUploader => ({ upload, maxSizeBytes: 1000, acceptedTypes: ['image/png'] });
  const mockPreviews = () => {
    let count = 0;
    URL.createObjectURL = vi.fn(() => `blob:preview-${++count}`);
    URL.revokeObjectURL = vi.fn();
  };

  it('takes several images at a time, each with its description, and writes them one per line (#1207)', async () => {
    mockPreviews();
    const upload = vi.fn<ImageUploader['upload']>((file) =>
      Promise.resolve({ url: `/storage/uploads/${file.name.replace('.png', '.webp')}` }),
    );
    const { container } = render(<Harness renderPreview={vi.fn()} images={uploader(upload)} />);
    await userEvent.type(screen.getByRole('textbox', { name: 'Body' }), 'Our trip:');

    await userEvent.upload(container.querySelector('input[type=file]') as HTMLInputElement, [png('a.png'), png('b.png'), png('c.png')]);

    const panel = screen.getByRole('group', { name: 'Add 3 images' });
    const first = screen.getByRole('textbox', { name: 'Description of image 1 of 3 (alt text)' });
    await waitFor(() => expect(first).toHaveFocus());

    // Without every description, nothing is uploaded, and the focus goes to the first one that is missing
    await userEvent.type(first, 'The harbour');
    await userEvent.click(screen.getByRole('button', { name: 'Insert the 3 images' }));
    expect(screen.getAllByText('Describe the image for people who cannot see it.')).toHaveLength(2);
    expect(upload).not.toHaveBeenCalled();
    await waitFor(() => expect(screen.getByRole('textbox', { name: 'Description of image 2 of 3 (alt text)' })).toHaveFocus());

    await userEvent.type(screen.getByRole('textbox', { name: 'Description of image 2 of 3 (alt text)' }), 'The market');
    await userEvent.type(screen.getByRole('textbox', { name: 'Description of image 3 of 3 (alt text)' }), 'The beach');

    // The beach goes first: the arrow button moves it and keeps the focus
    await userEvent.click(screen.getByRole('button', { name: 'Move image 3 up' }));
    expect(screen.getByRole('button', { name: 'Move image 2 up' })).toHaveFocus();
    await userEvent.click(screen.getByRole('button', { name: 'Move image 2 up' }));
    const top = screen.getByRole('button', { name: 'Move image 1 up' });
    expect(top).toHaveFocus();
    expect(top).toHaveAttribute('aria-disabled', 'true');
    expect(screen.getByRole('textbox', { name: 'Description of image 1 of 3 (alt text)' })).toHaveValue('The beach');

    await userEvent.click(screen.getByRole('button', { name: 'Insert the 3 images' }));

    await waitFor(() => expect(panel).not.toBeInTheDocument());
    expect(upload.mock.calls.map(([file, alt]) => [file.name, alt])).toEqual([
      ['c.png', 'The beach'],
      ['a.png', 'The harbour'],
      ['b.png', 'The market'],
    ]);
    expect(screen.getByRole('textbox', { name: 'Body' })).toHaveValue(
      'Our trip:\n![The beach](/storage/uploads/c.webp)\n![The harbour](/storage/uploads/a.webp)\n![The market](/storage/uploads/b.webp)\n',
    );
  });

  it('keeps 10 images per insert, lets the member remove one, and goes back to the short form for one image (#1207)', async () => {
    mockPreviews();
    const { container } = render(<Harness renderPreview={vi.fn()} images={uploader(vi.fn())} />);
    const input = container.querySelector('input[type=file]') as HTMLInputElement;

    await userEvent.upload(
      input,
      Array.from({ length: 12 }, (_, index) => png(`${index}.png`)),
    );
    expect(screen.getByRole('group', { name: 'Add 10 images' })).toBeInTheDocument();
    expect(screen.getByRole('alert')).toHaveTextContent('You can add 10 images at a time: the others were left out.');

    for (let count = 10; count > 1; count--) {
      await userEvent.click(screen.getByRole('button', { name: `Remove image ${count}` }));
    }
    expect(screen.getByRole('group', { name: 'Add an image' })).toBeInTheDocument();
    expect(screen.getByRole('textbox', { name: 'Image description (alt text)' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Move image 1 up' })).toBeNull();

    // More images join the ones that wait
    await userEvent.upload(input, png('more.png'));
    expect(screen.getByRole('group', { name: 'Add 2 images' })).toBeInTheDocument();
  });

  it('keeps the images when an upload fails, and uploads only the failed one again (#1207)', async () => {
    mockPreviews();
    const upload = vi
      .fn()
      .mockResolvedValueOnce({ url: '/storage/uploads/a.webp' })
      .mockResolvedValueOnce({ error: 'The image could not be read.' })
      .mockResolvedValueOnce({ url: '/storage/uploads/b.webp' });
    const { container } = render(<Harness renderPreview={vi.fn()} images={uploader(upload)} />);

    await userEvent.upload(container.querySelector('input[type=file]') as HTMLInputElement, [png('a.png'), png('b.png')]);
    // The editor gives the focus to the first description a moment after the files are chosen
    await waitFor(() => expect(screen.getByRole('textbox', { name: 'Description of image 1 of 2 (alt text)' })).toHaveFocus());
    await userEvent.type(screen.getByRole('textbox', { name: 'Description of image 1 of 2 (alt text)' }), 'First');
    await userEvent.type(screen.getByRole('textbox', { name: 'Description of image 2 of 2 (alt text)' }), 'Second');
    await userEvent.click(screen.getByRole('button', { name: 'Insert the 2 images' }));

    expect(await screen.findByText('The image could not be read.')).toBeInTheDocument();
    expect(screen.getByText('Uploaded')).toBeInTheDocument();
    expect(screen.getByRole('textbox', { name: 'Body' })).toHaveValue('');

    await userEvent.click(screen.getByRole('button', { name: 'Insert the 2 images' }));
    await waitFor(() =>
      expect(screen.getByRole('textbox', { name: 'Body' })).toHaveValue(
        '![First](/storage/uploads/a.webp)\n![Second](/storage/uploads/b.webp)\n',
      ),
    );
    expect(upload).toHaveBeenCalledTimes(3);
  });

  it('goes on without the image when there is no room, and keeps the text (#1909)', async () => {
    mockPreviews();
    const upload = vi.fn().mockResolvedValue({ error: 'This community has no room for this image.', noRoom: { href: null } });
    const { container } = render(<Harness renderPreview={vi.fn()} images={uploader(upload)} />);
    await userEvent.type(screen.getByRole('textbox', { name: 'Body' }), 'My text');
    await userEvent.upload(container.querySelector('input[type=file]') as HTMLInputElement, png('a.png'));
    const alt = screen.getByRole('textbox', { name: 'Image description (alt text)' });
    await waitFor(() => expect(alt).toHaveFocus());
    await userEvent.type(alt, 'First{Enter}');

    expect(await screen.findByRole('alert')).toHaveTextContent(
      'This community has no room for this image. Your text can go without the image.',
    );
    expect(screen.queryByRole('link', { name: /See what takes the room/ })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Insert the image' })).not.toBeInTheDocument();
    await waitFor(() => expect(screen.getByRole('button', { name: 'Go on without the image' })).toHaveFocus());
    // Ctrl+Enter in the text goes to the words of the refusal, never to the button that drops the image (#1581)
    expect(document.querySelector('[data-waits] [data-goes-on]')).toBe(screen.getByRole('alert'));
    await userEvent.keyboard('{Enter}');

    expect(screen.queryByRole('group', { name: 'Add an image' })).not.toBeInTheDocument();
    expect(screen.getByRole('textbox', { name: 'Body' })).toHaveValue('My text');
    expect(screen.getByRole('textbox', { name: 'Body' })).toHaveFocus();
  });

  it('sends no other image when there is no room, and inserts the ones that are uploaded (#1909)', async () => {
    mockPreviews();
    const upload = vi
      .fn()
      .mockResolvedValueOnce({ url: '/storage/uploads/a.webp' })
      .mockResolvedValueOnce({ error: 'No room for this image.', noRoom: { href: '/community/garden/settings/storage' } });
    const { container } = render(<Harness renderPreview={vi.fn()} images={uploader(upload)} />);
    await userEvent.upload(container.querySelector('input[type=file]') as HTMLInputElement, [png('a.png'), png('b.png'), png('c.png')]);
    const field = (number: number) => screen.getByRole('textbox', { name: `Description of image ${number} of 3 (alt text)` });
    await waitFor(() => expect(field(1)).toHaveFocus());
    await userEvent.type(field(1), 'First');
    await userEvent.type(field(2), 'Second');
    await userEvent.type(field(3), 'Third{Enter}');

    expect(await screen.findByRole('link', { name: 'See what takes the room (in a new tab)' })).toHaveAttribute(
      'href',
      '/community/garden/settings/storage',
    );
    expect(upload).toHaveBeenCalledTimes(2);
    // On a small phone the words take a second line
    for (const name of ['Go on without the images', 'Insert the image that is uploaded']) {
      expect(screen.getByRole('button', { name })).toHaveClass('max-w-full', 'whitespace-normal', 'h-auto');
    }
    await userEvent.click(screen.getByRole('button', { name: 'Insert the image that is uploaded' }));

    expect(screen.getByRole('textbox', { name: 'Body' })).toHaveValue('![First](/storage/uploads/a.webp)\n');
    expect(URL.revokeObjectURL).toHaveBeenCalledTimes(3);
  });

  it('leaves the focus in the text of a person who writes while the image finds no room (#1909)', async () => {
    mockPreviews();
    let refuse: () => void = () => undefined;
    const upload = vi.fn<ImageUploader['upload']>(
      () => new Promise((resolve) => (refuse = () => resolve({ error: 'No room for this image.', noRoom: { href: null } }))),
    );
    const { container } = render(<Harness renderPreview={vi.fn()} images={uploader(upload)} />);
    await userEvent.upload(container.querySelector('input[type=file]') as HTMLInputElement, png('a.png'));
    const alt = screen.getByRole('textbox', { name: 'Image description (alt text)' });
    await waitFor(() => expect(alt).toHaveFocus());
    await userEvent.type(alt, 'First{Enter}');
    await userEvent.click(screen.getByRole('textbox', { name: 'Body' }));
    await userEvent.keyboard('Hello');
    refuse();
    expect(await screen.findByRole('alert')).toHaveTextContent('No room for this image.');
    await userEvent.keyboard(' my friends');

    expect(screen.getByRole('textbox', { name: 'Body' })).toHaveValue('Hello my friends');
    expect(screen.getByRole('textbox', { name: 'Image description (alt text)' })).toHaveValue('First');
  });

  it('writes the uploaded images at the caret when the text changed after the refusal (#1909)', async () => {
    mockPreviews();
    const upload = vi
      .fn()
      .mockResolvedValueOnce({ url: '/storage/uploads/a.webp' })
      .mockResolvedValueOnce({ error: 'No room for this image.', noRoom: { href: null } });
    const { container } = render(<Harness renderPreview={vi.fn()} images={uploader(upload)} initial="One two" />);
    await userEvent.upload(container.querySelector('input[type=file]') as HTMLInputElement, [png('a.png'), png('b.png')]);
    const field = (number: number) => screen.getByRole('textbox', { name: `Description of image ${number} of 2 (alt text)` });
    await waitFor(() => expect(field(1)).toHaveFocus());
    await userEvent.type(field(1), 'First');
    await userEvent.type(field(2), 'Second{Enter}');
    await screen.findByRole('alert');
    const body = screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Body' });
    const text = 'A new beginning. One two';
    fireEvent.change(body, { target: { value: text } });
    body.setSelectionRange(text.length, text.length);
    await userEvent.click(screen.getByRole('button', { name: 'Insert the image that is uploaded' }));

    expect(body).toHaveValue(`${text}\n![First](/storage/uploads/a.webp)\n`);
  });

  it('refuses more images than a text can hold (#1207)', async () => {
    mockPreviews();
    const upload = vi.fn();
    const initial = Array.from({ length: 19 }, (_, index) => `![Image ${index}](/storage/uploads/${index}.webp)`).join('\n');
    const { container } = render(<Harness renderPreview={vi.fn()} images={uploader(upload)} initial={initial} />);

    await userEvent.upload(container.querySelector('input[type=file]') as HTMLInputElement, [png('a.png'), png('b.png')]);
    // The editor gives the focus to the first description a moment after the files are chosen
    await waitFor(() => expect(screen.getByRole('textbox', { name: 'Description of image 1 of 2 (alt text)' })).toHaveFocus());
    await userEvent.type(screen.getByRole('textbox', { name: 'Description of image 1 of 2 (alt text)' }), 'First');
    await userEvent.type(screen.getByRole('textbox', { name: 'Description of image 2 of 2 (alt text)' }), 'Second');
    await userEvent.click(screen.getByRole('button', { name: 'Insert the 2 images' }));

    expect(screen.getByText('A text holds 20 images at most: there is room for 1 more. Remove 1.')).toBeInTheDocument();
    expect(upload).not.toHaveBeenCalled();
  });

  it('keeps the text that the member writes while the images upload (#1207)', async () => {
    mockPreviews();
    let finish: (result: { url: string }) => void = () => undefined;
    const upload = vi.fn(() => new Promise<{ url: string }>((resolve) => (finish = resolve)));
    const { container } = render(<Harness renderPreview={vi.fn()} images={uploader(upload)} initial="Before" />);
    const body = screen.getByRole('textbox', { name: 'Body' });

    await userEvent.upload(container.querySelector('input[type=file]') as HTMLInputElement, png('a.png'));
    const alt = screen.getByRole('textbox', { name: 'Image description (alt text)' });
    await waitFor(() => expect(alt).toHaveFocus());
    await userEvent.type(alt, 'A chart{Enter}');
    await waitFor(() => expect(upload).toHaveBeenCalledTimes(1));

    // The upload runs: the member goes on with the text
    await userEvent.type(body, ' and after', { initialSelectionStart: 6 });
    expect(body).toHaveValue('Before and after');
    finish({ url: '/storage/uploads/a.webp' });

    await waitFor(() => expect(body).toHaveValue('Before and after\n![A chart](/storage/uploads/a.webp)\n'));
  });

  it('changes nothing while its form is on its way, and an image that is uploaded waits (#1595)', async () => {
    mockPreviews();
    let finish: (result: { url: string }) => void = () => undefined;
    const upload = vi.fn(() => new Promise<{ url: string }>((resolve) => (finish = resolve)));
    const editor = (readOnly: boolean) => (
      <Harness renderPreview={vi.fn()} images={uploader(upload)} initial="Before" readOnly={readOnly} />
    );
    const { container, rerender } = render(editor(false));
    const body = screen.getByRole('textbox', { name: 'Body' });
    await userEvent.upload(container.querySelector('input[type=file]') as HTMLInputElement, png('a.png'));
    const alt = screen.getByRole('textbox', { name: 'Image description (alt text)' });
    await waitFor(() => expect(alt).toHaveFocus());
    await userEvent.type(alt, 'A chart{Enter}');
    await waitFor(() => expect(upload).toHaveBeenCalledTimes(1));

    rerender(editor(true));
    await act(async () => finish({ url: '/storage/uploads/a.webp' }));
    fireEvent.drop(body, { dataTransfer: { files: [png('b.png')], types: ['Files'] } });
    const insert = screen.getByRole('button', { name: 'Insert the image' });
    await userEvent.click(insert);
    expect(body).toHaveValue('Before');

    // The server refused: the next press puts the image in the text, and nothing goes to the server twice
    rerender(editor(false));
    await userEvent.click(insert);
    await waitFor(() => expect(body).toHaveValue('![A chart](/storage/uploads/a.webp)\nBefore'));
    expect(upload).toHaveBeenCalledTimes(1);
  });

  it('takes no video while its form is on its way (#1595)', async () => {
    const { rerender } = render(<Harness renderPreview={vi.fn()} initial="Watch this:" />);
    await userEvent.click(screen.getByRole('button', { name: 'Add a video' }));
    const address = screen.getByRole('textbox', { name: 'Video address (YouTube or Vimeo)' });
    await userEvent.type(address, 'https://youtu.be/dQw4w9WgXcQ');

    rerender(<Harness renderPreview={vi.fn()} initial="Watch this:" readOnly />);
    await userEvent.type(address, '{Enter}');
    expect(screen.getByRole('textbox', { name: 'Body' })).toHaveValue('Watch this:');
    expect(address).toBeInTheDocument();
  });

  it('keeps a dropped file that is not an image out of the browser, and cancels the images with Escape (#1207)', async () => {
    mockPreviews();
    render(<Harness renderPreview={vi.fn()} images={uploader(vi.fn())} />);
    const body = screen.getByRole('textbox', { name: 'Body' });

    // Without preventDefault, the browser opens the file in place of the page
    const pdf = new File(['pdf'], 'notes.pdf', { type: 'application/pdf' });
    expect(fireEvent.drop(body, { dataTransfer: { files: [pdf], types: ['Files'] } })).toBe(false);
    expect(screen.getByRole('alert')).toHaveTextContent('Choose a JPEG, PNG, WebP or GIF image.');

    fireEvent.drop(body, { dataTransfer: { files: [png('a.png'), png('b.png')], types: ['Files'] } });
    expect(screen.getByRole('group', { name: 'Add 2 images' })).toBeInTheDocument();

    // Escape on a button of the panel cancels the images and stays in the editor (a dialog around it stays open)
    const onDocumentKeyDown = vi.fn();
    document.addEventListener('keydown', onDocumentKeyDown);
    screen.getByRole('button', { name: 'Move image 2 up' }).focus();
    await userEvent.keyboard('{Escape}');
    document.removeEventListener('keydown', onDocumentKeyDown);

    expect(screen.queryByRole('group', { name: 'Add 2 images' })).toBeNull();
    expect(onDocumentKeyDown).not.toHaveBeenCalled();
    expect(body).toHaveFocus();
  });

  it('keeps the images with Escape once one has a description, and the address of a video: the focus goes to the text (#1581)', async () => {
    mockPreviews();
    render(<Harness renderPreview={vi.fn()} images={uploader(vi.fn())} />);
    const body = screen.getByRole('textbox', { name: 'Body' });
    // Two images, and one description only
    fireEvent.drop(body, { dataTransfer: { files: [png('a.png'), png('b.png')], types: ['Files'] } });
    const description = screen.getByRole('textbox', { name: /^Description of image 1/ });
    await waitFor(() => expect(description).toHaveFocus());
    await userEvent.type(description, 'A bee');
    const onDocumentKeyDown = vi.fn();
    document.addEventListener('keydown', onDocumentKeyDown);
    fireEvent.keyDown(description, { key: 'Escape' });
    expect(description).toBeInTheDocument();
    expect(description).toHaveValue('A bee');
    expect(body).toHaveFocus();
    await userEvent.click(screen.getByRole('button', { name: 'Remove the images' }));

    await userEvent.click(screen.getByRole('button', { name: 'Add a video' }));
    const address = screen.getByRole('textbox', { name: /^Video address/ });
    await userEvent.type(address, 'https://youtu.be/x');
    onDocumentKeyDown.mockClear();
    fireEvent.keyDown(address, { key: 'Escape' });
    expect(onDocumentKeyDown).not.toHaveBeenCalled();
    document.removeEventListener('keydown', onDocumentKeyDown);
    // A box that is gone keeps its value too: it is in the page
    expect(address).toBeInTheDocument();
    expect(address).toHaveValue('https://youtu.be/x');
    expect(body).toHaveFocus();
  });

  it('adds a YouTube or Vimeo video alone on its line, and refuses other addresses (#1206)', async () => {
    render(<Harness renderPreview={vi.fn().mockResolvedValue('')} />);
    const textarea = screen.getByRole('textbox', { name: 'Body' });
    await userEvent.type(textarea, 'Watch this:');

    await userEvent.click(screen.getByRole('button', { name: 'Add a video' }));
    const address = screen.getByRole('textbox', { name: 'Video address (YouTube or Vimeo)' });
    expect(address).toHaveFocus();

    await userEvent.type(address, 'https://example.com/video{Enter}');
    expect(screen.getByRole('alert')).toHaveTextContent('Enter the address of a YouTube or Vimeo video.');

    await userEvent.clear(address);
    await userEvent.type(address, 'https://youtu.be/dQw4w9WgXcQ{Enter}');

    expect(screen.queryByRole('group', { name: 'Add a video' })).not.toBeInTheDocument();
    expect(textarea).toHaveValue('Watch this:\n\nhttps://youtu.be/dQw4w9WgXcQ\n');
    await waitFor(() => expect(textarea).toHaveFocus());
  });

  it('cancels the video with Escape and gives the focus back to the text (#1206)', async () => {
    render(<Harness renderPreview={vi.fn().mockResolvedValue('')} />);

    await userEvent.click(screen.getByRole('button', { name: 'Add a video' }));
    await userEvent.keyboard('{Escape}');

    expect(screen.queryByRole('group', { name: 'Add a video' })).not.toBeInTheDocument();
    expect(screen.getByRole('textbox', { name: 'Body' })).toHaveFocus();
  });
});

describe('the look of the field (#1581)', () => {
  it('has the font and the size of the published text, 16 px at least, with every pointer', () => {
    for (const compact of [false, true]) {
      const { unmount } = render(<Harness renderPreview={vi.fn()} compact={compact} />);
      const field = screen.getByRole('textbox', { name: 'Body' });

      expect(field).toHaveClass('text-base');
      expect(field.className).not.toMatch(/font-mono|text-(sm|xs)/);
      // The copy that gives the height has the same letters
      expect(field.parentElement?.className ?? '').not.toMatch(/font-mono|text-(sm|xs)/);
      unmount();
    }
  });

  it('shows the marks behind "Formatting help" only: what a person types, and what people read', async () => {
    const { container } = render(<Harness renderPreview={vi.fn()} mentions={{ search: vi.fn() }} />);
    expect(container.textContent).not.toContain('Markdown');
    const button = screen.getByRole('button', { name: 'Formatting help' });
    expect(button).toHaveAttribute('aria-expanded', 'false');
    expect(screen.queryByRole('table')).not.toBeInTheDocument();

    await userEvent.click(button);
    expect(button).toHaveAttribute('aria-expanded', 'true');
    expect(button).toHaveFocus();
    expect(screen.getByText(/An empty line ends a list or a quote/)).toBeInTheDocument();
    const table = screen.getByRole('table', { name: 'Formatting help' });
    expect(document.getElementById(button.getAttribute('aria-controls') ?? '')).toContainElement(table);
    expect(
      within(table)
        .getAllByRole('columnheader')
        .map((cell) => cell.textContent),
    ).toEqual(['You type', 'People read']);
    expect(within(table).getByRole('row', { name: '**strong words** strong words' })).toContainHTML('<strong>strong words</strong>');
    // The second column is what people read: no mark is in it
    for (const row of within(table).getAllByRole('row').slice(1)) {
      expect(row.lastElementChild?.textContent).not.toMatch(/[*_`>[\]]/);
    }
    expect(screen.getByText(/^The marks do not show in the published text\. Look with Preview\./)).toBeVisible();
    expect(within(table).getByRole('row', { name: /^@ada/ })).toBeInTheDocument();
    expect(within(table).getByRole('row', { name: /YouTube or Vimeo/ })).toBeInTheDocument();

    await userEvent.click(button);
    expect(screen.queryByRole('table')).not.toBeInTheDocument();
  });

  it('promises no name and no video where they do not work: the text of a lock screen', async () => {
    render(<Harness renderPreview={vi.fn()} videos={false} />);
    await userEvent.click(screen.getByRole('button', { name: 'Formatting help' }));

    expect(screen.queryByRole('row', { name: /YouTube or Vimeo/ })).not.toBeInTheDocument();
    expect(screen.queryByRole('row', { name: /^@ada/ })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Add a video' })).not.toBeInTheDocument();
  });

  it('closes the help with Escape, from its button and from the text, and not the reply or the dialog around it', async () => {
    const onKeyDown = vi.fn();
    render(
      <div onKeyDown={onKeyDown}>
        <Harness renderPreview={vi.fn()} />
      </div>,
    );
    const button = screen.getByRole('button', { name: 'Formatting help' });
    const field = screen.getByRole('textbox', { name: 'Body' });
    for (const place of [button, field]) {
      await userEvent.click(button);
      place.focus();
      await userEvent.keyboard('{Escape}');

      expect(button).toHaveAttribute('aria-expanded', 'false');
      expect(place).toHaveFocus();
      expect(onKeyDown).not.toHaveBeenCalled();
    }
    // Nothing is open: the key is for what is around
    await userEvent.keyboard('{Escape}');
    expect(onKeyDown).toHaveBeenCalledOnce();
  });

  it('has no help beside the preview, which shows the published text', async () => {
    render(<Harness renderPreview={vi.fn().mockResolvedValue('<p>hi</p>')} initial="hi" />);
    await userEvent.click(screen.getByRole('button', { name: 'Formatting help' }));
    await userEvent.click(screen.getByRole('tab', { name: 'Preview' }));

    expect(screen.queryByRole('button', { name: 'Formatting help' })).not.toBeInTheDocument();
    expect(screen.queryByRole('table')).not.toBeInTheDocument();
  });
});

// jsdom has no layout: the classes of the variant `compact-editor` are what a test can see
describe('MarkdownEditor with compact (#1582)', () => {
  const FOLDED = 'compact-editor:not-focus-within:hidden';
  const tools = () => screen.getByRole('tablist', { name: 'Editor mode' }).parentElement;
  const help = () => screen.getByRole('button', { name: 'Formatting help' });
  const toggle = () => screen.getByRole('button', { name: 'Formatting and preview' });

  it('folds the tabs, the toolbar and the help behind a button where it has little room', async () => {
    render(<Harness renderPreview={vi.fn()} compact />);

    expect(toggle()).toHaveAttribute('aria-expanded', 'false');
    expect(toggle()).toHaveAttribute('aria-controls', tools()?.id);
    expect(toggle()).toHaveAttribute('title', 'Formatting and preview');
    // With more room, the button is not there and nothing is folded
    expect(toggle()).toHaveClass('hidden', 'compact-editor:flex');
    expect(tools()).toHaveClass(FOLDED);
    expect(tools()).toContainElement(help());
    // An icon with its name in the tooltip
    expect(within(help()).getByText('Formatting help')).toHaveClass('compact-editor:sr-only');
    expect(help()).toHaveAttribute('title', 'Formatting help');
    await userEvent.click(help());
    const table = screen.getByRole('region', { name: 'Formatting help' });
    expect(table).toHaveClass(FOLDED);
    // It scrolls in itself, for a key too: the text stays under it
    expect(table).toHaveClass('compact-editor:max-h-[18dvh]', 'compact-editor:overflow-y-auto');
    expect(table).toHaveAttribute('tabindex', '0');

    await userEvent.click(toggle());
    expect(toggle()).toHaveAttribute('aria-expanded', 'true');
    expect(tools()).not.toHaveClass(FOLDED);
    expect(table).not.toHaveClass(FOLDED);

    await userEvent.click(toggle());
    expect(tools()).toHaveClass(FOLDED);
  });

  it('keeps the tabs of an open preview: they are the way back to the text', async () => {
    render(<Harness renderPreview={vi.fn().mockResolvedValue('<p>hi</p>')} compact />);

    // The preview was opened with much room, then the window got narrow
    await userEvent.click(screen.getByRole('tab', { name: 'Preview' }));
    expect(tools()).not.toHaveClass(FOLDED);

    await userEvent.click(screen.getByRole('tab', { name: 'Write' }));
    expect(tools()).toHaveClass(FOLDED);
  });

  it('keeps the text in view under the help that opens', () => {
    render(<Harness renderPreview={vi.fn()} compact />);
    const field = screen.getByRole('textbox', { name: 'Body' });
    act(() => field.focus());
    const shown = vi.spyOn(Element.prototype, 'scrollIntoView');
    vi.useFakeTimers();
    fireEvent.click(help(), { detail: 1 });
    act(() => vi.advanceTimersByTime(500));
    expect(shown.mock.contexts).toHaveLength(6);
    expect(shown.mock.contexts.at(-1)).toBe(field);
    vi.useRealTimers();
  });

  it('gives the field a height that follows its text, up to a limit', () => {
    render(<Harness renderPreview={vi.fn()} compact />);

    const field = screen.getByRole('textbox', { name: 'Body' });
    expect(field).toHaveClass(
      'compact-editor:field-sizing-content',
      'compact-editor:min-h-(--field-min)',
      'compact-editor:max-h-(--field-max)',
    );
    // The same limits for the field and for the copy of its text
    expect(field.parentElement).toHaveClass('[--field-min:2.75rem]', '[--field-max:min(10rem,40dvh)]');
    // The open tools take room: the field gives it
    fireEvent.click(toggle());
    expect(field.parentElement).toHaveClass('[--field-max:min(10rem,22dvh)]');
  });

  it('has a copy of its text for the height, for a browser that cannot do it alone', async () => {
    render(<MarkdownEditor id="empty" value="" onChange={vi.fn()} renderPreview={vi.fn()} placeholder="Write a message" compact />);
    expect(screen.getByPlaceholderText('Write a message').parentElement).toHaveAttribute('data-text', 'Write a message');

    render(<Harness renderPreview={vi.fn()} compact />);
    const field = screen.getByRole('textbox', { name: 'Body' });
    const around = field.parentElement;

    // styles.css gives the class its layout, with the same letters as the field
    expect(around).toHaveClass('compact-editor:grows-with-copy', 'text-base');
    await userEvent.type(field, 'One{Enter}Two');
    expect(around).toHaveAttribute('data-text', 'One\nTwo');
  });

  it('changes nothing for an editor that is not compact', () => {
    const { container } = render(<Harness renderPreview={vi.fn()} />);

    expect(screen.queryByRole('button', { name: 'Formatting and preview' })).not.toBeInTheDocument();
    expect(container.innerHTML).not.toMatch(/compact-editor|little-room/);
  });
});

/**
 * jsdom has no layout: the button "Formatting and preview" takes room only where the test says so
 */
const giveLittleRoom = () => {
  const box = screen.getByRole('button', { name: 'Formatting and preview' });
  vi.spyOn(box, 'getClientRects').mockReturnValue([new DOMRect()] as unknown as DOMRectList);
};

describe('MarkdownEditor with a row under its text (#1581)', () => {
  const FOLDED = 'little-room:not-focus-within:hidden';
  const field = () => screen.getByRole('textbox', { name: 'Body' });
  const tools = () => screen.getByRole('tablist', { name: 'Editor mode' }).parentElement;
  const toggle = () => screen.getByRole('button', { name: 'Formatting and preview' });
  const images = { upload: vi.fn(), maxSizeBytes: 1000, acceptedTypes: ['image/png'] };
  const show = (props: Partial<Parameters<typeof Harness>[0]> = {}) =>
    render(
      <Harness renderPreview={vi.fn().mockResolvedValue('<p>hi</p>')} row={{ end: <button type="button">Comment</button> }} {...props} />,
    );

  afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
  });

  it('folds the tabs, the toolbar and the help where there is little room, and has their button under the text', async () => {
    const { container } = show({ images });
    // The place of the variant is the box itself: no form can forget it
    expect(container.querySelector('.\\@container')).toContainElement(field());
    expect(tools()).toHaveClass(FOLDED);
    expect(toggle()).toHaveClass('hidden', 'little-room:flex', 'size-11');
    // Buttons that a finger can press
    expect(screen.getByRole('button', { name: 'Formatting help' })).toHaveClass('max-md:min-h-11');
    expect(toggle()).toHaveAttribute('aria-controls', tools()?.id);
    // After the text, in the order of the keyboard
    expect(field().compareDocumentPosition(toggle())).toBe(Node.DOCUMENT_POSITION_FOLLOWING);

    await userEvent.click(toggle());
    expect(toggle()).toHaveAttribute('aria-expanded', 'true');
    expect(tools()).not.toHaveClass(FOLDED);
    await userEvent.click(toggle());
    expect(tools()).toHaveClass(FOLDED);
    expect(container.innerHTML).not.toContain('compact-editor');
  });

  it('grows with its text up to a limit, lower while the tools are open, and starts higher for a long text', async () => {
    const { unmount } = show({ initial: 'One' });
    const around = field().parentElement;
    // With much room a person makes it higher with the mouse
    expect(field()).toHaveClass('resize-y', 'little-room:resize-none');
    expect(field()).toHaveClass('little-room:field-sizing-content', 'little-room:min-h-(--field-min)', 'little-room:max-h-(--field-max)');
    expect(around).toHaveClass('little-room:grows-with-copy', '[--field-min:2.75rem]', '[--field-max:min(12rem,40dvh)]');
    expect(around).toHaveAttribute('data-text', 'One');
    await userEvent.click(toggle());
    expect(around).toHaveClass('[--field-min:4rem]', '[--field-max:min(12rem,22dvh)]');
    unmount();

    show({ row: { tall: true } });
    expect(field().parentElement).toHaveClass('[--field-min:min(8rem,30dvh)]', '[--field-max:min(20rem,40dvh)]');
  });

  it('adds images from the row while the tools are folded, and has the button once', async () => {
    show({ images });
    const chosen = vi.spyOn(HTMLInputElement.prototype, 'click').mockImplementation(() => undefined);
    const buttons = screen.getAllByRole('button', { name: 'Add images' });
    expect(buttons).toHaveLength(2);
    expect(buttons[0]?.closest('[role="toolbar"]')).not.toBeNull();
    expect(buttons[1]).toHaveClass('hidden', 'little-room:flex');
    await userEvent.click(buttons[1] as HTMLElement);
    expect(chosen).toHaveBeenCalledOnce();

    await userEvent.click(toggle());
    expect(screen.getAllByRole('button', { name: 'Add images' })).toHaveLength(1);
  });

  it('closes the names with Escape before the help', async () => {
    show({ mentions: { search: vi.fn().mockResolvedValue([{ username: 'ada', name: 'Ada' }]) } });
    const button = screen.getByRole('button', { name: 'Formatting help' });
    await userEvent.click(button);
    await userEvent.type(field(), '@ad');
    await screen.findByRole('option');
    await userEvent.keyboard('{Escape}');
    expect(screen.queryByRole('option')).toBeNull();
    expect(button).toHaveAttribute('aria-expanded', 'true');
    await userEvent.keyboard('{Escape}');
    expect(button).toHaveAttribute('aria-expanded', 'false');
  });

  it('leaves its help open for the keys of an input method, which composes a word', async () => {
    show();
    const button = screen.getByRole('button', { name: 'Formatting help' });
    await userEvent.click(button);
    fireEvent.keyDown(field(), { key: 'Escape', isComposing: true });
    expect(button).toHaveAttribute('aria-expanded', 'true');
  });

  it('takes no image from the row while its form is on its way', () => {
    show({ images, readOnly: true });
    screen.getAllByRole('button', { name: 'Add images' }).forEach((button) => expect(button).toBeDisabled());
  });

  it('comes in view with its row when the keyboard of a phone opens, and moves nothing without a row', () => {
    const height = window.innerHeight;
    stubPointer('coarse');
    const shown = vi.spyOn(Element.prototype, 'scrollIntoView').mockImplementation(() => undefined);
    const openKeyboard = () => {
      act(() => field().focus());
      window.innerHeight = 400;
      fireEvent(window, new Event('resize'));
      window.innerHeight = height;
    };
    const { container, unmount } = show();
    openKeyboard();
    // The box, not the field alone: the button that sends is in it
    expect(shown.mock.contexts).toEqual([container.querySelector('.\\@container')]);
    unmount();
    shown.mockClear();
    // The chat calls it for its whole form
    render(<Harness renderPreview={vi.fn()} compact />);
    openKeyboard();
    expect(shown).not.toHaveBeenCalled();
    vi.unstubAllGlobals();
  });

  it('gives the focus to "Formatting help" when Escape closes a help that has the focus: the one of a chat', async () => {
    render(<Harness renderPreview={vi.fn()} compact />);
    const button = screen.getByRole('button', { name: 'Formatting help' });
    await userEvent.click(button);
    screen.getByRole('region', { name: 'Formatting help' }).focus();
    await userEvent.keyboard('{Escape}');
    expect(button).toHaveAttribute('aria-expanded', 'false');
    expect(button).toHaveFocus();
  });

  it('gives Escape in the preview to what is around: the help is not on the screen there', async () => {
    const around = vi.fn();
    render(
      <div onKeyDown={around}>
        <Harness renderPreview={vi.fn().mockResolvedValue('<p>hi</p>')} initial="hi" />
      </div>,
    );
    await userEvent.click(screen.getByRole('button', { name: 'Formatting help' }));
    await userEvent.click(screen.getByRole('tab', { name: 'Preview' }));
    await userEvent.keyboard('{Escape}');
    expect(around).toHaveBeenCalledOnce();
  });

  it('closes its help before the form hears Escape: the edit of a message would ask to discard it', async () => {
    const onKeyDown = vi.fn();
    render(<MarkdownEditor id="a" value="hi" onChange={vi.fn()} renderPreview={vi.fn()} onKeyDown={onKeyDown} compact />);
    await userEvent.click(screen.getByRole('button', { name: 'Formatting help' }));
    screen.getByRole('textbox').focus();
    await userEvent.keyboard('{Escape}');
    expect(onKeyDown).not.toHaveBeenCalled();
    await userEvent.keyboard('{Escape}');
    expect(onKeyDown).toHaveBeenCalledOnce();
  });

  it('keeps the buttons that send beside the preview, and no row without them', async () => {
    const { unmount } = show({ images, initial: 'hi' });
    await userEvent.click(screen.getByRole('tab', { name: 'Preview' }));
    expect(screen.getByRole('button', { name: 'Comment' })).toBeVisible();
    expect(screen.queryByRole('button', { name: 'Formatting and preview' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Add images' })).not.toBeInTheDocument();
    unmount();

    // A post has its buttons in its dialog: the row is for a phone only, and not beside the preview
    show({ row: {} });
    const row = toggle().parentElement;
    expect(row).toHaveClass('little-room:min-h-11');
    expect(row).not.toHaveClass('min-h-11');
    await userEvent.click(screen.getByRole('tab', { name: 'Preview' }));
    expect(row?.className).not.toContain('min-h-11');
  });

  it('says what is missing in the row, also to a screen reader, and for the field', () => {
    const { rerender } = render(
      <MarkdownEditor id="a" value="" onChange={vi.fn()} renderPreview={vi.fn()} aria-describedby="b" row={{}} />,
    );
    // In the page before its words, else nobody hears them
    const said = toggle().parentElement?.querySelector('[role="status"]');
    expect(said).toBeEmptyDOMElement();
    expect(said).toHaveClass('empty:sr-only');
    expect(screen.getByRole('textbox')).toHaveAttribute('aria-describedby', 'b');

    const words = 'Add a title to publish.';
    rerender(<MarkdownEditor id="a" value="x" onChange={vi.fn()} renderPreview={vi.fn()} aria-describedby="b" row={{ missing: words }} />);
    expect(said).toHaveTextContent(words);
    expect(said?.parentElement).toHaveClass('min-h-11');
    expect(screen.getByRole('textbox')).toHaveAttribute('aria-describedby', `b ${said?.id}`);
    expect(screen.getByRole('textbox')).toHaveAccessibleDescription(words);
    // The words take a line of the row: the margin that brings the row in view has it
    expect(screen.getByRole('textbox')).toHaveClass('scroll-mb-24');
  });

  it.each([
    ['with a row', { row: {} }],
    ['in a chat', { row: undefined, compact: true }],
  ])('gives the focus to the tools that a key opens, and Escape gives it back: %s', async (_case, props) => {
    const around = vi.fn();
    render(
      <div onKeyDown={around}>
        <Harness renderPreview={vi.fn()} {...props} />
      </div>,
    );
    giveLittleRoom();
    toggle().focus();
    await userEvent.keyboard('{Enter}');
    expect(screen.getByRole('tab', { name: 'Write' })).toHaveFocus();
    around.mockClear();
    await userEvent.keyboard('{Escape}');
    expect(toggle()).toHaveAttribute('aria-expanded', 'false');
    expect(toggle()).toHaveFocus();

    // From the text, the focus stays in the text. One thing closes at a time: the help, the tools, then what is around
    await userEvent.click(toggle());
    await userEvent.click(screen.getByRole('button', { name: 'Formatting help' }));
    field().focus();
    await userEvent.keyboard('{Escape}');
    expect(screen.queryByRole('table')).not.toBeInTheDocument();
    expect(toggle()).toHaveAttribute('aria-expanded', 'true');
    await userEvent.keyboard('{Escape}');
    expect(toggle()).toHaveAttribute('aria-expanded', 'false');
    expect(field()).toHaveFocus();
    expect(around).not.toHaveBeenCalled();
    await userEvent.keyboard('{Escape}');
    expect(around).toHaveBeenCalledOnce();
  });

  it('gives Escape to what is around while its tools show anyway: a wide box, or a help that is folded', async () => {
    const around = vi.fn();
    render(
      <div onKeyDown={around}>
        <Harness renderPreview={vi.fn()} row={{}} />
      </div>,
    );
    await userEvent.click(toggle());
    field().focus();
    await userEvent.keyboard('{Escape}');
    expect(around).toHaveBeenCalledOnce();

    // The help was open, the tools are not, and the window got narrow
    await userEvent.click(toggle());
    await userEvent.click(screen.getByRole('button', { name: 'Formatting help' }));
    giveLittleRoom();
    field().focus();
    await userEvent.keyboard('{Escape}');
    expect(around).toHaveBeenCalledTimes(2);
  });

  it('leaves the focus in the text for a press with a finger: the keyboard of a phone stays open', async () => {
    show({ images });
    await userEvent.click(field());
    for (const button of [
      toggle(),
      screen.getByRole('button', { name: 'Bold (Ctrl+B)' }),
      screen.getByRole('button', { name: 'Formatting help' }),
    ]) {
      await userEvent.click(button);
      expect(field()).toHaveFocus();
    }
    // "Bold" gives the focus back itself: the press must not take it away first, or the keyboard closes and opens
    expect(fireEvent.mouseDown(screen.getByRole('button', { name: 'Bold (Ctrl+B)' }))).toBe(false);
    // A person who is not in the text presses a button as any other one
    field().blur();
    await userEvent.click(toggle());
    expect(toggle()).toHaveFocus();
  });

  it('stays in the window while its text grows, and after the text went out', async () => {
    const shown = vi.spyOn(Element.prototype, 'scrollIntoView');
    const { rerender } = render(<MarkdownEditor id="a" value="" onChange={vi.fn()} renderPreview={vi.fn()} row={{}} />);
    const type = (value: string) => rerender(<MarkdownEditor id="a" value={value} onChange={vi.fn()} renderPreview={vi.fn()} row={{}} />);
    const text = screen.getByRole('textbox');
    // The row takes two lines where the text of the browser is larger: it comes first, and the text for sure
    const row = document.getElementById(text.id)?.closest('[role="tabpanel"]')?.parentElement?.lastElementChild;
    // Not for a person who is somewhere else
    type('One');
    expect(shown).not.toHaveBeenCalled();

    text.focus();
    // With much room the field has its own height
    type('One, two');
    expect(shown).not.toHaveBeenCalled();
    type('');
    expect(shown.mock.contexts).toEqual([row, text]);
    giveLittleRoom();
    type('One');
    expect(shown.mock.contexts).toEqual([row, text, row, text]);
    // No further than it needs, and at once: the page scrolls smoothly by default
    expect(shown).toHaveBeenLastCalledWith({ block: 'nearest', behavior: 'instant' });
    // The row is in this margin
    expect(text).toHaveClass('scroll-mb-16');
  });

  it('keeps the button beside a chat in the window while its text grows', () => {
    const shown = vi.spyOn(Element.prototype, 'scrollIntoView');
    const field = (value: string) => <MarkdownEditor id="a" value={value} onChange={vi.fn()} renderPreview={vi.fn()} compact />;
    const { rerender } = render(field(''));
    const text = screen.getByRole('textbox');
    text.focus();
    rerender(field('One'));
    expect(shown).not.toHaveBeenCalled();
    giveLittleRoom();
    rerender(field('One\nTwo'));
    expect(shown.mock.contexts).toEqual([text]);
    expect(text).toHaveClass('scroll-mb-3');
  });

  it('stays in the window when the tools or the help open and close above the text', async () => {
    show();
    act(() => field().focus());
    const shown = vi.spyOn(Element.prototype, 'scrollIntoView');
    vi.useFakeTimers();
    const press = (name: string) => {
      shown.mockClear();
      fireEvent.click(screen.getByRole('button', { name }), { detail: 1 });
      act(() => vi.advanceTimersByTime(500));
      return shown.mock.contexts;
    };
    expect(press('Formatting and preview')).toEqual([field(), field()]);
    expect(shown).toHaveBeenLastCalledWith({ block: 'nearest', behavior: 'instant' });
    // The help that opens is what the person asked for: it wins over the text, and its button closes it
    const button = screen.getByRole('button', { name: 'Formatting help' });
    const help = [field(), document.getElementById(button.getAttribute('aria-controls') ?? ''), button];
    expect(press('Formatting help')).toEqual([...help, ...help]);
    // It scrolls in itself where there is little room, for a key too
    const table = screen.getByRole('region', { name: 'Formatting help' });
    expect(table).toHaveClass('little-room:max-h-[25dvh]', 'little-room:overflow-y-auto');
    expect(table).toHaveAttribute('tabindex', '0');
    expect(press('Formatting help')).toEqual([field(), field()]);
    act(() => field().blur());
    shown.mockClear();
    fireEvent.click(toggle(), { detail: 1 });
    act(() => vi.advanceTimersByTime(500));
    expect(shown).not.toHaveBeenCalled();
  });

  it('brings the reason in view that comes under the text, for a person who writes', () => {
    const editor = (missing: string | null) => (
      <MarkdownEditor id="a" value="Hello" onChange={vi.fn()} renderPreview={vi.fn()} row={{ missing }} />
    );
    const { rerender } = render(editor(null));
    const shown = vi.spyOn(Element.prototype, 'scrollIntoView');
    rerender(editor('Add a title to publish.'));
    expect(shown).not.toHaveBeenCalled();
    rerender(editor(null));
    screen.getByRole('textbox').focus();
    rerender(editor('Add a title to publish.'));
    expect(shown.mock.contexts).toEqual([screen.getByText('Add a title to publish.')]);
  });

  it('brings that reason in view when the focus comes to the text a moment after it: the person left the title', () => {
    vi.useFakeTimers();
    try {
      const editor = (missing: string | null) => (
        <MarkdownEditor id="a" value="" onChange={vi.fn()} renderPreview={vi.fn()} row={{ missing }} />
      );
      const { rerender } = render(editor(null));
      rerender(editor('Add a text to publish.'));
      screen.getByRole('textbox').focus();
      const shown = vi.spyOn(Element.prototype, 'scrollIntoView');
      vi.advanceTimersByTime(60);
      expect(shown.mock.contexts).toEqual([screen.getByText('Add a text to publish.')]);
      // The reason went away: nothing moves any more
      rerender(editor(null));
      shown.mockClear();
      vi.advanceTimersByTime(1000);
      expect(shown).not.toHaveBeenCalled();
    } finally {
      vi.useRealTimers();
    }
  });

  it('brings the box of a video in view when it opens, with its error, and when the reason comes under it', async () => {
    const editor = (missing: string | null) => (
      <MarkdownEditor id="a" value="" onChange={vi.fn()} renderPreview={vi.fn()} row={{ missing }} />
    );
    const { rerender } = render(editor(null));
    const shown = vi.spyOn(Element.prototype, 'scrollIntoView');
    await userEvent.click(screen.getByRole('button', { name: 'Add a video' }));
    const box = screen.getByRole('group', { name: 'Add a video' });
    const address = screen.getByRole('textbox', { name: 'Video address (YouTube or Vimeo)' });
    await waitFor(() => expect(shown.mock.contexts).toEqual([box, address, box, address]));
    expect(screen.getByRole('button', { name: 'Remove the video' }).parentElement).toHaveClass('flex-wrap-reverse');

    shown.mockClear();
    await userEvent.type(address, 'a video{Enter}');
    await waitFor(() => expect(shown.mock.contexts).toEqual([box, address, box, address]));

    shown.mockClear();
    rerender(editor('Insert the video or remove it, then send.'));
    expect(shown.mock.contexts).toEqual([screen.getByText('Insert the video or remove it, then send.'), address]);
  });

  it('shows the line with the caret when the tools take room from the text, and after a mark', async () => {
    const seen = vi.spyOn(caret, 'showCaret');
    render(<Harness renderPreview={vi.fn()} row={{}} />);
    await userEvent.type(field(), 'Hello');
    seen.mockClear();
    await userEvent.click(toggle());
    expect(seen).toHaveBeenCalledExactlyOnceWith(field());
    await userEvent.click(screen.getByRole('button', { name: 'Bold (Ctrl+B)' }));
    expect(seen).toHaveBeenCalledTimes(2);
    // Not for a person who is somewhere else
    field().blur();
    await userEvent.click(toggle());
    expect(seen).toHaveBeenCalledTimes(2);
  });

  it('keeps the button of the tools while it has the focus, also in a window that got higher', () => {
    show();
    expect(toggle()).toHaveClass('hidden', 'focus:flex');
  });

  it('puts the tools in a second line only where a larger text needs it', () => {
    show({ images });
    const toolbar = screen.getByRole('toolbar', { name: 'Formatting' });
    expect(toolbar).toHaveClass('flex-wrap', 'max-sm:w-full', 'max-sm:[&>button]:basis-6', 'max-sm:[&>button]:grow');
    expect(toolbar).not.toHaveClass('max-sm:flex-nowrap');
  });

  it('keeps the name that the arrows chose in view', async () => {
    const people = ['ada', 'adam', 'adele'].map((username) => ({ username, name: username }));
    show({ mentions: { search: vi.fn().mockResolvedValue(people) } });
    const shown = vi.spyOn(Element.prototype, 'scrollIntoView');
    await userEvent.type(field(), '@ad');
    // The first name too, when the list opens
    await waitFor(() => expect(shown.mock.contexts.at(-1)).toBe(screen.getByRole('option', { name: '@ada ada' })));
    await userEvent.keyboard('{ArrowUp}');
    expect(shown.mock.contexts.at(-1)).toBe(screen.getByRole('option', { name: '@adele adele' }));
    expect(shown).toHaveBeenLastCalledWith({ block: 'nearest', behavior: 'instant' });
  });

  it('shows its text again when it goes out from the preview, with the focus in it', async () => {
    const Sends = ({ focuses = false }: { focuses?: boolean }) => {
      const [value, setValue] = useState('hi');
      return (
        <>
          <input aria-label="Title" />
          <label htmlFor="body">Body</label>
          <MarkdownEditor
            id="body"
            value={value}
            onChange={setValue}
            renderPreview={() => Promise.resolve('<p>hi</p>')}
            row={{
              end: (
                <button
                  type="button"
                  onClick={() => {
                    setValue(value === 'hi' ? 'hi!' : '');
                    if (focuses) {
                      screen.getByRole('textbox', { name: 'Title' }).focus();
                    }
                  }}
                >
                  Comment
                </button>
              ),
            }}
          />
        </>
      );
    };
    const { unmount } = render(<Sends />);
    await userEvent.click(screen.getByRole('tab', { name: 'Preview' }));
    // Another text keeps the preview
    await userEvent.click(screen.getByRole('button', { name: 'Comment' }));
    expect(screen.getByRole('tab', { name: 'Preview' })).toHaveAttribute('aria-selected', 'true');
    await userEvent.click(screen.getByRole('button', { name: 'Comment' }));
    expect(screen.getByRole('tab', { name: 'Write' })).toHaveAttribute('aria-selected', 'true');
    expect(field()).toHaveFocus();
    // The arrows of the tabs keep the focus on the tab, also with an empty text
    screen.getByRole('tab', { name: 'Write' }).focus();
    await userEvent.keyboard('{ArrowRight}{ArrowLeft}');
    expect(screen.getByRole('tab', { name: 'Write' })).toHaveFocus();
    unmount();

    // Safari gives a pressed button no focus: nothing has it
    const { unmount: leave } = render(<Sends />);
    await userEvent.click(screen.getByRole('tab', { name: 'Preview' }));
    await userEvent.click(screen.getByRole('button', { name: 'Comment' }));
    act(() => (document.activeElement as HTMLElement).blur());
    fireEvent.click(screen.getByRole('button', { name: 'Comment' }));
    expect(field()).toHaveFocus();
    leave();

    // The focus went somewhere else meanwhile: it stays there
    render(<Sends focuses />);
    await userEvent.click(screen.getByRole('tab', { name: 'Preview' }));
    await userEvent.click(screen.getByRole('button', { name: 'Comment' }));
    await userEvent.click(screen.getByRole('button', { name: 'Comment' }));
    expect(field()).toBeVisible();
    expect(screen.getByRole('textbox', { name: 'Title' })).toHaveFocus();
  });
});

describe('what waits in the box and is not in the text (#1581)', () => {
  const png = (name: string) => new File(['x'], name, { type: 'image/png' });
  const show = (upload = vi.fn()) => {
    const onWaits = vi.fn();
    const { container, unmount } = render(
      <MarkdownEditor
        id="a"
        value="hi"
        onChange={vi.fn()}
        renderPreview={vi.fn()}
        images={{ upload, maxSizeBytes: 1000, acceptedTypes: ['image/png'] }}
        onWaits={onWaits}
      />,
    );
    const add = (...files: File[]) => userEvent.upload(container.querySelector('input[type=file]') as HTMLInputElement, files);
    return { add, onWaits, unmount };
  };

  it('has words for one image and for several, until they are removed', async () => {
    const { add, onWaits } = show();
    expect(onWaits).not.toHaveBeenCalled();
    await add(png('a.png'));
    expect(onWaits).toHaveBeenLastCalledWith('Insert the image or remove it');
    await add(png('b.png'));
    expect(onWaits).toHaveBeenLastCalledWith('Insert the images or remove them');
    await userEvent.click(screen.getByRole('button', { name: 'Remove the images' }));
    expect(onWaits).toHaveBeenLastCalledWith(null);
    await add(png('a.png'));
    await userEvent.click(screen.getByRole('button', { name: 'Remove the image' }));
    expect(onWaits).toHaveBeenLastCalledWith(null);
  });

  it('names the way on when there is no room for an image', async () => {
    const { add, onWaits } = show(vi.fn().mockResolvedValue({ error: 'No room', noRoom: { href: null } }));
    await add(png('a.png'), png('b.png'));
    await waitFor(() => expect(screen.getByRole('textbox', { name: /^Description of image 1/ })).toHaveFocus());
    for (const field of screen.getAllByRole('textbox', { name: /^Description/ })) {
      await userEvent.type(field, 'A tree');
    }
    await userEvent.click(screen.getByRole('button', { name: 'Insert the 2 images' }));
    await screen.findByRole('button', { name: 'Go on without the images' });
    expect(onWaits).toHaveBeenLastCalledWith('Go on without the images');
    await userEvent.click(screen.getByRole('button', { name: 'Go on without the images' }));
    await add(png('a.png'));
    await userEvent.type(screen.getByRole('textbox', { name: /^Image description/ }), 'A tree');
    await userEvent.click(screen.getByRole('button', { name: 'Insert the image' }));
    await screen.findByRole('button', { name: 'Go on without the image' });
    expect(onWaits).toHaveBeenLastCalledWith('Go on without the image');
  });

  it('has words for the address of a video, not for an empty box, and none once the box is gone', async () => {
    const { onWaits, unmount } = show();
    await userEvent.click(screen.getByRole('button', { name: 'Add a video' }));
    expect(onWaits).not.toHaveBeenCalled();
    const address = screen.getByRole('textbox', { name: /^Video address/ });
    await userEvent.type(address, 'x');
    expect(onWaits).toHaveBeenLastCalledWith('Insert the video or remove it');
    await userEvent.click(screen.getByRole('button', { name: 'Remove the video' }));
    expect(onWaits).toHaveBeenLastCalledWith(null);

    await userEvent.click(screen.getByRole('button', { name: 'Add a video' }));
    await userEvent.type(screen.getByRole('textbox', { name: /^Video address/ }), 'https://youtu.be/dQw4w9WgXcQ');
    await userEvent.click(screen.getByRole('button', { name: 'Insert the video' }));
    expect(onWaits).toHaveBeenLastCalledWith(null);

    await userEvent.click(screen.getByRole('button', { name: 'Add a video' }));
    await userEvent.type(screen.getByRole('textbox', { name: /^Video address/ }), 'x');
    unmount();
    expect(onWaits).toHaveBeenLastCalledWith(null);
  });

  it('keeps the address of a video when the person presses "Add a video" again, with the focus in it', async () => {
    render(<Harness renderPreview={vi.fn()} />);
    const add = screen.getByRole('button', { name: 'Add a video' });
    await userEvent.click(add);
    const box = screen.getByRole('textbox', { name: /^Video address/ });
    await userEvent.type(box, 'https://youtu.be/x');
    await userEvent.click(add);
    expect(box).toHaveValue('https://youtu.be/x');
    expect(box).toHaveFocus();
  });

  it('puts a video where the caret is, when the person wrote on while its address waited', async () => {
    render(<Harness renderPreview={vi.fn()} initial="Hello world" />);
    const field = screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Body' });
    field.focus();
    field.setSelectionRange(11, 11);
    await userEvent.click(screen.getByRole('button', { name: 'Add a video' }));
    await userEvent.type(screen.getByRole('textbox', { name: /^Video address/ }), 'https://youtu.be/dQw4w9WgXcQ{Escape}');
    fireEvent.change(field, { target: { value: 'My big garden says: Hello world' } });
    field.setSelectionRange(31, 31);
    await userEvent.click(screen.getByRole('button', { name: 'Insert the video' }));
    expect(field).toHaveValue('My big garden says: Hello world\n\nhttps://youtu.be/dQw4w9WgXcQ\n');
  });
});

import { beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { CourseMaterial } from '@knowii/common';
import { AppDataProvider, formatFileSize, isCourseMaterialFileName, knowiiApiClient } from '@knowii/common';
import type { CourseMaterialTarget } from './CourseMaterials';
import { CourseMaterials } from './CourseMaterials';

const material = (cuid: string, title: string, overrides: Partial<CourseMaterial> = {}): CourseMaterial => ({
  cuid,
  kind: 'link',
  title,
  position: 0,
  page_cuid: null,
  url: `https://example.com/${cuid}`,
  file_name: null,
  mime_type: null,
  size_bytes: null,
  created_at: new Date('2026-11-14T10:00:00Z'),
  updated_at: new Date('2026-11-14T10:00:00Z'),
  ...overrides,
});

const pdf = material('f1', 'Cheat sheet', {
  kind: 'file',
  url: null,
  file_name: 'cheat-sheet.pdf',
  mime_type: 'application/pdf',
  size_bytes: 3 * 1024 * 1024,
  position: 0,
});
const template = material('l1', 'Template vault', { position: 1 });
const ofSection = material('s1', 'Section slides', { page_cuid: 'sec' });
const ofLesson = material('p1', 'Lesson notes', { page_cuid: 'lesson' });

const outline = [
  { pageCuid: null, label: 'Whole course' },
  { pageCuid: 'sec', label: 'Basics' },
];

function renderMaterials(canManage: boolean, targets: CourseMaterialTarget[] = outline) {
  render(
    <AppDataProvider>
      <CourseMaterials communityCuid="c1" spaceCuid="sp1" targets={targets} canManage={canManage} />
    </AppDataProvider>,
  );
}

describe('CourseMaterials', () => {
  beforeEach(() => {
    vi.restoreAllMocks();
    Element.prototype.scrollIntoView = vi.fn();
    vi.spyOn(knowiiApiClient.communities.materials, 'list').mockResolvedValue({
      ok: true,
      message: '',
      data: [template, pdf, ofSection, ofLesson],
    });
  });

  it('shows the materials of each target in their order, with a download link for files (#1336)', async () => {
    renderMaterials(false);

    const course = await screen.findByRole('list', { name: 'Whole course' });
    const items = within(course).getAllByRole('listitem');
    expect(items).toHaveLength(2);
    const download = within(items[0] as HTMLElement).getByRole('link', { name: /Cheat sheet/ });
    expect(download).toHaveAttribute('href', '/api/v1/communities/c1/spaces/sp1/materials/f1/download');
    expect(download).toHaveAttribute('download', 'cheat-sheet.pdf');
    expect(within(items[0] as HTMLElement).getByText('cheat-sheet.pdf · 3.0 MB')).toBeInTheDocument();

    const link = within(items[1] as HTMLElement).getByRole('link', { name: /Template vault/ });
    expect(link).toHaveAttribute('href', 'https://example.com/l1');
    expect(link).toHaveAttribute('target', '_blank');
    expect(link).toHaveAttribute('rel', 'noopener noreferrer');

    expect(within(screen.getByRole('list', { name: 'Basics' })).getByText('Section slides')).toBeInTheDocument();
    // The materials of a lesson are on its page, not here
    expect(screen.queryByText('Lesson notes')).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Add a material/ })).not.toBeInTheDocument();
  });

  it('shows nothing to a member when there is no material, and the controls to a manager (#1336)', async () => {
    const list = vi.spyOn(knowiiApiClient.communities.materials, 'list').mockResolvedValue({ ok: true, message: '', data: [] });
    renderMaterials(false);
    await waitFor(() => expect(list).toHaveBeenCalled());
    expect(screen.queryByRole('region', { name: 'Materials' })).not.toBeInTheDocument();

    renderMaterials(true);
    expect(await screen.findByRole('region', { name: 'Materials' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Add a material to Whole course' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Add a material to Basics' })).toBeInTheDocument();
  });

  it('never makes a link of an address that is not http or https (#1336, front-end rule 5)', async () => {
    vi.spyOn(knowiiApiClient.communities.materials, 'list').mockResolvedValue({
      ok: true,
      message: '',
      data: [material('x', 'Trap', { url: 'javascript:alert(1)' })],
    });
    renderMaterials(false);

    expect(await screen.findByText('Trap')).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: /Trap/ })).not.toBeInTheDocument();
  });

  it('adds a link to a section after it checks the address (#1336)', async () => {
    const created = material('n1', 'Reading list', { page_cuid: 'sec', position: 1 });
    const addLink = vi.spyOn(knowiiApiClient.communities.materials, 'addLink').mockResolvedValue({ ok: true, message: '', data: created });
    renderMaterials(true);

    await userEvent.click(await screen.findByRole('button', { name: 'Add a material to Basics' }));
    const dialog = await screen.findByRole('dialog', { name: 'Add a material to Basics' });
    await userEvent.click(within(dialog).getByRole('radio', { name: 'Link' }));
    await userEvent.type(within(dialog).getByLabelText('Title'), 'Reading list');
    await userEvent.type(within(dialog).getByLabelText('Address'), 'example.com/list');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Add' }));

    expect(await within(dialog).findByText('Use an address that starts with http:// or https://')).toBeInTheDocument();
    expect(addLink).not.toHaveBeenCalled();

    await userEvent.clear(within(dialog).getByLabelText('Address'));
    await userEvent.type(within(dialog).getByLabelText('Address'), 'https://example.com/list');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Add' }));

    await waitFor(() =>
      expect(addLink).toHaveBeenCalledWith('c1', 'sp1', 'sec', { title: 'Reading list', url: 'https://example.com/list' }),
    );
    expect(await within(screen.getByRole('list', { name: 'Basics' })).findByText('Reading list')).toBeInTheDocument();
  });

  it('sends a form once, keeps the focus in its field, and changes and closes nothing while it is sent', async () => {
    const refused = { ok: false as const, status: 400, message: 'Invalid', errors: { url: ['We do not accept this address'] } };
    let answer: (value: typeof refused) => void = () => undefined;
    const pending = () => new Promise<typeof refused>((resolve) => (answer = resolve));
    const addLink = vi.spyOn(knowiiApiClient.communities.materials, 'addLink').mockImplementation(pending);
    const update = vi.spyOn(knowiiApiClient.communities.materials, 'update').mockImplementation(pending);
    renderMaterials(true);

    await userEvent.click(await screen.findByRole('button', { name: 'Add a material to Basics' }));
    const dialog = await screen.findByRole('dialog', { name: 'Add a material to Basics' });
    await userEvent.click(within(dialog).getByRole('radio', { name: 'Link' }));
    await userEvent.type(within(dialog).getByLabelText('Title'), 'Reading list');
    const address = within(dialog).getByLabelText('Address');
    await userEvent.type(address, 'https://example.com/list');
    // Enter in the field: jsdom does not know the submit button of the footer, which is outside the form
    fireEvent.submit(address.closest('form') as HTMLFormElement);

    await waitFor(() => expect(addLink).toHaveBeenCalledOnce());
    expect(address).toHaveFocus();
    // A browser takes the focus from a disabled field, jsdom does not
    expect(address).toBeEnabled();
    expect(within(dialog).getByLabelText('Title')).toBeEnabled();
    expect(within(dialog).getByRole('radiogroup')).toHaveAttribute('aria-busy', 'true');
    expect(within(dialog).getByRole('button', { name: /Add$/ })).toHaveAttribute('aria-busy', 'true');
    // Enter again, and a click outside
    fireEvent.submit(address.closest('form') as HTMLFormElement);
    await userEvent.click(document.querySelector('[class*="bg-black/70"]') as HTMLElement);
    expect(dialog).toBeInTheDocument();
    expect(address).toHaveFocus();
    await userEvent.keyboard('more');
    await userEvent.click(within(dialog).getByRole('radio', { name: 'File' }));
    expect(within(dialog).getByRole('radio', { name: 'Link' })).toBeChecked();
    expect(address).toHaveValue('https://example.com/list');

    answer(refused);
    expect(await within(dialog).findByText('We do not accept this address')).toBeInTheDocument();
    expect(addLink).toHaveBeenCalledOnce();
    // The dialog holds words that are nowhere else (#1589)
    await userEvent.click(within(dialog).getByRole('button', { name: 'Cancel' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Discard' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());

    await userEvent.click(screen.getByRole('button', { name: 'Edit "Template vault"' }));
    const title = within(await screen.findByRole('dialog', { name: 'Edit the material' })).getByLabelText('Title');
    await userEvent.type(title, ' 2');
    fireEvent.submit(title.closest('form') as HTMLFormElement);
    await waitFor(() => expect(update).toHaveBeenCalledOnce());
    expect(title).toHaveFocus();
    expect(title).toBeEnabled();
    expect(screen.getByRole('button', { name: /Save$/ })).toHaveAttribute('aria-busy', 'true');
    fireEvent.submit(title.closest('form') as HTMLFormElement);
    await userEvent.click(document.querySelector('[class*="bg-black/70"]') as HTMLElement);
    expect(title).toBeInTheDocument();
    expect(title).toHaveFocus();
    await userEvent.keyboard('more');
    expect(title).toHaveValue('Template vault 2');
    answer(refused);
    expect(await screen.findByText('We do not accept this address')).toBeInTheDocument();
    expect(update).toHaveBeenCalledOnce();
    expect(title).toHaveFocus();
  });

  it('adds a file to a lesson: the name of the file is the first title, and a wrong type is refused (#1336)', async () => {
    vi.spyOn(knowiiApiClient.communities.materials, 'list').mockResolvedValue({ ok: true, message: '', data: [] });
    const created = material('n2', 'Workbook', { kind: 'file', url: null, file_name: 'Workbook.pdf', size_bytes: 10, page_cuid: 'lesson' });
    const addFile = vi.spyOn(knowiiApiClient.communities.materials, 'addFile').mockResolvedValue({ ok: true, message: '', data: created });
    renderMaterials(true, [{ pageCuid: 'lesson' }]);

    await userEvent.click(await screen.findByRole('button', { name: 'Add a material' }));
    const dialog = await screen.findByRole('dialog', { name: 'Add a material' });
    const input = within(dialog).getByLabelText('File', { selector: 'input[type="file"]' });

    await userEvent.upload(input, new File(['x'], 'movie.mp4', { type: 'video/mp4' }), { applyAccept: false });
    await userEvent.click(within(dialog).getByRole('button', { name: 'Add' }));
    expect(await within(dialog).findByText('This type of file is not accepted')).toBeInTheDocument();
    expect(addFile).not.toHaveBeenCalled();

    const file = new File(['%PDF-1.4'], 'Workbook.pdf', { type: 'application/pdf' });
    await userEvent.clear(within(dialog).getByLabelText('Title'));
    await userEvent.upload(input, file);
    expect(within(dialog).getByLabelText('Title')).toHaveValue('Workbook');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Add' }));

    await waitFor(() => expect(addFile).toHaveBeenCalledWith('c1', 'sp1', 'lesson', { title: 'Workbook', file }));
    expect(await screen.findByRole('link', { name: /Workbook/ })).toBeInTheDocument();
  });

  it.each([
    ['the community has no room for the file (#1909)', 409, 'This file needs 48 KB, and this community has 12 KB left.'],
    ['the server cannot store files (#1943)', 503, 'We cannot store files at the moment. Your text is safe. Try again in a few minutes.'],
  ])('keeps the form open with the sentence of the server when %s', async (_, status, message) => {
    vi.spyOn(knowiiApiClient.communities.materials, 'list').mockResolvedValue({ ok: true, message: '', data: [] });
    vi.spyOn(knowiiApiClient.communities.materials, 'addFile').mockResolvedValue({ ok: false, status, message, errors: {} });
    renderMaterials(true, [{ pageCuid: 'lesson' }]);

    await userEvent.click(await screen.findByRole('button', { name: 'Add a material' }));
    const dialog = await screen.findByRole('dialog', { name: 'Add a material' });
    const file = new File(['%PDF-1.4'], 'Workbook.pdf', { type: 'application/pdf' });
    await userEvent.upload(within(dialog).getByLabelText('File', { selector: 'input[type="file"]' }), file);
    await userEvent.click(within(dialog).getByRole('button', { name: 'Add' }));

    expect(await within(dialog).findByRole('alert')).toHaveTextContent(message);
    expect(within(dialog).getByLabelText('Title')).toHaveValue('Workbook');
  });

  it('says what no field shows, also when another field has an error (#1589)', async () => {
    vi.spyOn(knowiiApiClient.communities.materials, 'update').mockResolvedValue({
      ok: false,
      status: 400,
      message: 'The title is too long. (and 1 more error)',
      errors: { title: ['The title is too long.'], position: ['The order changed.'] },
    });
    renderMaterials(true);
    await userEvent.click(await screen.findByRole('button', { name: 'Edit "Template vault"' }));
    const dialog = within(await screen.findByRole('dialog', { name: 'Edit the material' }));
    await userEvent.type(dialog.getByLabelText('Title'), ' 2');
    await userEvent.click(dialog.getByRole('button', { name: 'Save' }));

    expect(await dialog.findByText('The title is too long.')).toBeInTheDocument();
    expect(dialog.getByText('The order changed.')).toBeInTheDocument();
  });

  it('asks before the words of a dialog go, and never without a change (#1589)', async () => {
    renderMaterials(true);
    for (const [open, name] of [
      ['Add a material to Basics', 'Add a material to Basics'],
      ['Edit "Template vault"', 'Edit the material'],
    ] as const) {
      await userEvent.click(await screen.findByRole('button', { name: open }));
      await screen.findByRole('dialog', { name });
      await userEvent.click(screen.getByRole('button', { name: 'Cancel' }));
      await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());

      await userEvent.click(screen.getByRole('button', { name: open }));
      await userEvent.type(within(await screen.findByRole('dialog', { name })).getByLabelText('Title'), ' 2');
      const event = new Event('beforeunload', { cancelable: true });
      window.dispatchEvent(event);
      expect(event.defaultPrevented).toBe(true);
      await userEvent.click(screen.getByRole('button', { name: 'Cancel' }));
      await userEvent.click(await screen.findByRole('button', { name: 'Discard' }));
      await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    }
  });

  it.each<[string, string, (dialog: ReturnType<typeof within>) => Promise<void>]>([
    [
      'the address of a new link',
      'Add a material to Whole course',
      async (dialog) => {
        await userEvent.type(dialog.getByLabelText('Address'), 'https://example.com/a');
      },
    ],
    [
      'the file of a new material',
      'Add a material to Basics',
      async (dialog) => {
        const input = dialog.getByLabelText('File', { selector: 'input[type="file"]' });
        await userEvent.upload(input, new File(['%PDF-1.4'], 'Workbook.pdf', { type: 'application/pdf' }));
        await userEvent.clear(dialog.getByLabelText('Title'));
      },
    ],
    [
      'a new address of a link',
      'Edit "Template vault"',
      async (dialog) => {
        await userEvent.type(dialog.getByLabelText('Address'), '/new');
      },
    ],
  ])('asks before one change alone goes: %s (#1589)', async (what, open, change) => {
    renderMaterials(true);
    await userEvent.click(await screen.findByRole('button', { name: open }));
    const dialog = within(await screen.findByRole('dialog'));
    if (what === 'the address of a new link') {
      await userEvent.click(dialog.getByRole('radio', { name: 'Link' }));
    }
    await change(dialog);
    await userEvent.click(dialog.getByRole('button', { name: 'Cancel' }));

    expect(await screen.findByRole('button', { name: 'Discard' })).toBeInTheDocument();
  });

  it('says an error of the address or of the file at its field (#1589)', async () => {
    const refusal = (name: string) => ({
      ok: false as const,
      status: 400,
      message: 'Choose another one.',
      errors: { [name]: ['Choose another one.'] },
    });
    vi.spyOn(knowiiApiClient.communities.materials, 'addLink').mockResolvedValue(refusal('url'));
    vi.spyOn(knowiiApiClient.communities.materials, 'addFile').mockResolvedValue(refusal('file'));
    renderMaterials(true);
    await userEvent.click(await screen.findByRole('button', { name: 'Add a material to Basics' }));
    const dialog = within(await screen.findByRole('dialog'));
    const file = dialog.getByLabelText('File', { selector: 'input[type="file"]' });
    await userEvent.upload(file, new File(['%PDF-1.4'], 'Workbook.pdf', { type: 'application/pdf' }));
    await userEvent.click(dialog.getByRole('button', { name: 'Add' }));
    expect(await dialog.findByText('Choose another one.')).toBeInTheDocument();
    expect(file).toHaveAttribute('aria-invalid', 'true');

    await userEvent.click(dialog.getByRole('radio', { name: 'Link' }));
    const address = dialog.getByLabelText('Address');
    await userEvent.type(address, 'https://example.com/a');
    await userEvent.click(dialog.getByRole('button', { name: 'Add' }));
    await waitFor(() => expect(address).toHaveAttribute('aria-invalid', 'true'));
    expect(dialog.getAllByText('Choose another one.')).toHaveLength(1);
  });

  it('moves, edits and deletes a material (#1336)', async () => {
    const reorder = vi.spyOn(knowiiApiClient.communities.materials, 'reorder').mockResolvedValue({
      ok: true,
      message: '',
      data: [
        { ...template, position: 0 },
        { ...pdf, position: 1 },
      ],
    });
    const update = vi
      .spyOn(knowiiApiClient.communities.materials, 'update')
      .mockResolvedValue({ ok: true, message: '', data: { ...template, position: 0, title: 'Starter vault' } });
    const remove = vi.spyOn(knowiiApiClient.communities.materials, 'delete').mockResolvedValue({ ok: true, message: '', data: undefined });
    renderMaterials(true, [{ pageCuid: null, label: 'Whole course' }]);

    // aria-disabled keeps the focus on the button when the material reaches the end of the list
    expect(await screen.findByRole('button', { name: 'Move "Cheat sheet" up' })).toHaveAttribute('aria-disabled', 'true');
    // 44 px on a phone
    for (const name of ['Move "Cheat sheet" up', 'Move "Cheat sheet" down', 'Edit "Cheat sheet"', 'Delete "Cheat sheet"']) {
      expect(screen.getByRole('button', { name })).toHaveClass('max-md:size-11');
    }
    await userEvent.click(screen.getByRole('button', { name: 'Move "Cheat sheet" down' }));
    await waitFor(() => expect(reorder).toHaveBeenCalledWith('c1', 'sp1', null, ['l1', 'f1']));
    await waitFor(() =>
      expect(
        within(screen.getByRole('list', { name: 'Whole course' }))
          .getAllByRole('link')
          .map((item) => item.textContent),
      ).toEqual(['Template vault (opens in a new tab)', 'Cheat sheet (download)']),
    );

    await userEvent.click(screen.getByRole('button', { name: 'Edit "Template vault"' }));
    const edit = await screen.findByRole('dialog', { name: 'Edit the material' });
    const title = within(edit).getByLabelText('Title');
    expect(title).toHaveValue('Template vault');
    await userEvent.clear(title);
    await userEvent.type(title, 'Starter vault');
    await userEvent.click(within(edit).getByRole('button', { name: 'Save' }));
    await waitFor(() => expect(update).toHaveBeenCalledWith('c1', 'sp1', 'l1', { title: 'Starter vault', url: 'https://example.com/l1' }));
    expect(await screen.findByRole('link', { name: /Starter vault/ })).toBeInTheDocument();

    await userEvent.click(screen.getByRole('button', { name: 'Delete "Cheat sheet"' }));
    const confirm = await screen.findByRole('dialog', { name: 'Delete "Cheat sheet"?' });
    await userEvent.click(within(confirm).getByRole('button', { name: 'Delete' }));
    await waitFor(() => expect(remove).toHaveBeenCalledWith('c1', 'sp1', 'f1'));
    await waitFor(() => expect(screen.queryByRole('link', { name: /Cheat sheet/ })).not.toBeInTheDocument());
  });

  it('gives the focus to the material that takes the place of a deleted one, in the same section (#1577)', async () => {
    vi.spyOn(knowiiApiClient.communities.materials, 'delete').mockResolvedValue({ ok: true, message: '', data: undefined });
    renderMaterials(true);
    await userEvent.click(await screen.findByRole('button', { name: 'Delete "Template vault"' }));
    await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Delete' }));

    // "Template vault" was the last of the course: the one before, not the first of the next section
    await waitFor(() => expect(screen.getByRole('link', { name: /Cheat sheet/ }).closest('li')).toHaveFocus());
  });

  it('takes the next material in the order of the page, not of the answer of the server (#1577)', async () => {
    const third = material('l3', 'Third link', { position: 2 });
    vi.spyOn(knowiiApiClient.communities.materials, 'list').mockResolvedValue({
      ok: true,
      message: '',
      data: [pdf, third, ofSection, template],
    });
    vi.spyOn(knowiiApiClient.communities.materials, 'delete').mockResolvedValue({ ok: true, message: '', data: undefined });
    renderMaterials(true);
    await userEvent.click(await screen.findByRole('button', { name: 'Delete "Cheat sheet"' }));
    await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Delete' }));

    await waitFor(() => expect(screen.getByRole('link', { name: /Template vault/ }).closest('li')).toHaveFocus());
  });

  it('gives the focus to the title after the delete of the only material (#1577)', async () => {
    vi.spyOn(knowiiApiClient.communities.materials, 'list').mockResolvedValue({ ok: true, message: '', data: [pdf] });
    vi.spyOn(knowiiApiClient.communities.materials, 'delete').mockResolvedValue({ ok: true, message: '', data: undefined });
    renderMaterials(true);
    const title = document.getElementById((await screen.findByRole('region')).getAttribute('aria-labelledby') ?? '');
    await userEvent.click(screen.getByRole('button', { name: 'Delete "Cheat sheet"' }));
    await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Delete' }));

    await waitFor(() => expect(title).toHaveFocus());
  });

  it('shows the refusal of the server in the question (#1577)', async () => {
    vi.spyOn(knowiiApiClient.communities.materials, 'delete').mockResolvedValue({
      ok: false,
      status: 403,
      message: 'Not allowed',
      errors: {},
    });
    renderMaterials(true);
    await userEvent.click(await screen.findByRole('button', { name: 'Delete "Cheat sheet"' }));
    const dialog = await screen.findByRole('dialog', { name: 'Delete "Cheat sheet"?' });
    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));

    expect(await within(dialog).findByRole('alert')).toHaveTextContent('Not allowed');
  });
});

describe('course material helpers', () => {
  it('formats sizes and checks file names (#1336)', () => {
    expect(formatFileSize(950)).toBe('950 B');
    expect(formatFileSize(12 * 1024)).toBe('12 KB');
    expect(formatFileSize(3.4 * 1024 * 1024)).toBe('3.4 MB');
    expect(isCourseMaterialFileName('Guide.PDF')).toBe(true);
    expect(isCourseMaterialFileName('archive.tar.zip')).toBe(true);
    expect(isCourseMaterialFileName('movie.mp4')).toBe(false);
    expect(isCourseMaterialFileName('noextension')).toBe(false);
  });
});

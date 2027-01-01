import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import type { MockInstance } from 'vitest';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axe from 'axe-core';
import type { Community, Space, SpaceLockScreen } from '@knowii/common';
import { AppDataProvider, knowiiApiClient, MAX_UPLOAD_SIZE_BYTES } from '@knowii/common';
import { LockScreenForm } from './LockScreenForm';
import { write } from '@/test-utils/write';

const inertia = vi.hoisted(() => ({ listeners: [] as unknown[] }));

vi.mock('@inertiajs/react', () => ({
  Link: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
  router: {
    on: (_type: string, callback: unknown) => {
      inertia.listeners.push(callback);
      return () => {
        inertia.listeners = inertia.listeners.filter((listener) => listener !== callback);
      };
    },
    visit: vi.fn(),
    reload: vi.fn(),
  },
}));

beforeAll(() => {
  Object.defineProperty(globalThis, 'route', {
    value: (name: string, params?: Record<string, string>) => `/${name}${params ? `/${Object.values(params).join('/')}` : ''}`,
    writable: true,
  });
});

// jsdom has no scrolling: the focus helper scrolls the focused field into view
Element.prototype.scrollIntoView = () => undefined;

const AXE_OPTIONS = { rules: { 'color-contrast': { enabled: false }, region: { enabled: false } } };

const community = { cuid: 'c1', name: 'Atlas Garden', slug: 'atlas', visibility: 'private', is_member: true } as Community;

const now = new Date();
const space: Space = {
  cuid: 's1',
  name: 'Advanced course',
  slug: 'advanced-course',
  description: '',
  emoji: '',
  type: 'course',
  visibility: 'groups',
  posting_policy: 'members',
  position: 0,
  space_group_cuid: 'g1',
  show_locked: false,
  locked: false,
  created_at: now,
  updated_at: now,
};

const lockedShape: SpaceLockScreen['space'] = {
  cuid: 's1',
  name: 'Advanced course',
  slug: 'advanced-course',
  emoji: '',
  type: 'course',
  space_group_cuid: 'g1',
  locked: true,
};

// A space without a lock screen, as its writers read it
const empty: SpaceLockScreen = {
  space: lockedShape,
  title: 'Advanced course',
  body_html: '',
  image: null,
  ways_in: [],
  body: '',
  image_upload_cuid: null,
  show_locked: false,
  updated_at: null,
};

const full: SpaceLockScreen = {
  space: lockedShape,
  title: 'Join the advanced course',
  body_html: '<p>Six <strong>weeks</strong> of practice.</p>',
  image: { url: '/files/uploads/offer.jpg', width: 1200, height: 600, srcset: null, sizes: null, alt: 'Three members at work' },
  ways_in: ['One', 'Two', 'Three', 'Four', 'Five'].map((name) => ({
    name,
    text: '',
    url: `https://shop.example.com/${name.toLowerCase()}`,
  })),
  body: 'Six **weeks** of practice.',
  image_upload_cuid: 'up1',
  show_locked: true,
  updated_at: '2026-12-20T10:00:00.000000Z',
};

let preview: MockInstance<typeof knowiiApiClient.markdown.preview>;
let update: MockInstance<typeof knowiiApiClient.communities.spaces.lockScreen.update>;

beforeEach(() => {
  preview = vi.spyOn(knowiiApiClient.markdown, 'preview').mockImplementation((markdown) => Promise.resolve(`<p>${markdown}</p>`));
  update = vi.spyOn(knowiiApiClient.communities.spaces.lockScreen, 'update');
});

afterEach(() => {
  vi.restoreAllMocks();
  inertia.listeners = [];
});

function renderForm(lockScreen: SpaceLockScreen = empty, changes: { canShowLocked?: boolean; space?: Partial<Space> } = {}) {
  return render(
    <AppDataProvider>
      <main>
        <h1>Lock screen of Advanced course</h1>
        <LockScreenForm
          community={community}
          space={{ ...space, ...changes.space }}
          lockScreen={lockScreen}
          canShowLocked={changes.canShowLocked ?? true}
        />
      </main>
    </AppDataProvider>,
  );
}

const theSwitch = () => screen.getByRole('switch', { name: 'Show this space to members without access, with a lock' });
const previewOf = () => screen.getByRole('region', { name: 'Preview' });
// While it is busy, the spinner of the button says "Loading" before its name
const save = () => screen.getByRole('button', { name: /^(Loading ?)?Save$/ });

describe('the lock screen editor (#1421, design 6.4 to 6.6)', () => {
  it('a space without a lock screen: the switch off with its two sentences, empty fields, no way in, and the empty preview', async () => {
    const { container } = renderForm();

    expect(theSwitch()).toHaveAttribute('aria-checked', 'false');
    expect(theSwitch()).toHaveAccessibleDescription(
      'Members without access see the name Advanced course and the address .../space/advanced-course.',
    );
    expect(
      screen.getByText(
        'Every member of the community who cannot open this space reads this page. Write nothing that is only for the members inside.',
      ),
    ).toBeInTheDocument();
    const title = screen.getByRole('textbox', { name: 'Title' });
    expect(title).toHaveValue('');
    expect(title).toHaveAttribute('placeholder', 'Advanced course');
    expect(screen.getByText('No way in yet')).toBeInTheDocument();
    expect(screen.getByText('Without one, the lock screen tells members to ask the team.')).toBeInTheDocument();
    expect(screen.queryByRole('textbox', { name: 'Image description' })).toBeNull();

    // The preview is the lock screen of an empty lock screen, its headings under the h2 "Preview"
    const region = previewOf();
    expect(within(region).getByRole('heading', { level: 3, name: 'Advanced course' })).toBeInTheDocument();
    expect(within(region).getByText('This space is open to some members only.')).toBeInTheDocument();
    expect(within(region).getByRole('link', { name: 'the team of the community' })).toBeInTheDocument();
    expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
    // Nothing changed: the page does not ask before it is left
    expect(inertia.listeners).toHaveLength(0);

    expect((await axe.run(container, AXE_OPTIONS)).violations).toEqual([]);
  });

  it('a full lock screen: the switch on, its fields, the image with its description, five ways in, and "Add a way in" with its reason', () => {
    renderForm(full, { space: { show_locked: true } });

    expect(theSwitch()).toHaveAttribute('aria-checked', 'true');
    expect(screen.getByRole('textbox', { name: 'Title' })).toHaveValue('Join the advanced course');
    expect(screen.getByRole('textbox', { name: 'Image description' })).toHaveValue('Three members at work');
    expect(screen.getByRole('button', { name: 'Change the image' })).toBeInTheDocument();
    expect(screen.getAllByRole('group', { name: /^Way in \d$/ })).toHaveLength(5);
    expect(screen.getByRole('button', { name: 'Add a way in' })).toHaveAttribute('aria-disabled', 'true');
    expect(screen.getByText('You can add 5 ways in at most. Remove one to add another.')).toBeInTheDocument();

    const region = previewOf();
    expect(within(region).getByRole('heading', { level: 3, name: 'Join the advanced course' })).toBeInTheDocument();
    expect(within(region).getByRole('heading', { level: 4, name: 'Ways in' })).toBeInTheDocument();
    expect(within(region).getByRole('img', { name: 'Three members at work' })).toBeInTheDocument();
    expect(within(region).getAllByRole('link', { name: /\(opens in a new tab\)$/ })).toHaveLength(5);
  });

  it('a full lock screen has no automated violation (axe)', async () => {
    const { container } = renderForm(full, { space: { show_locked: true } });
    expect((await axe.run(container, AXE_OPTIONS)).violations).toEqual([]);
  });

  it('counts the characters of the title against its limit, an emoji as one, as the server counts them', async () => {
    renderForm(full);

    const title = screen.getByRole('textbox', { name: 'Title' });
    expect(title).toHaveAccessibleDescription('Empty: the name of the space. 24 of 100 characters.');
    // No limit of the browser: it counts UTF-16 units, and would cut a title of emoji at half of what the server takes
    expect(title).not.toHaveAttribute('maxlength');
    expect(screen.getByRole('textbox', { name: 'Image description' })).not.toHaveAttribute('maxlength');

    await userEvent.clear(title);
    await write(title, '🎓🎓');
    expect(title).toHaveAccessibleDescription('Empty: the name of the space. 2 of 100 characters.');
  });

  it('a space that cannot show locked: no switch, and the note that the text is a draft', async () => {
    const { container } = renderForm(empty, { canShowLocked: false, space: { visibility: 'members' } });

    expect(screen.queryByRole('switch')).toBeNull();
    expect(screen.getByRole('note')).toHaveTextContent(
      'Only a space for access groups can be shown with a lock. What you write here stays a draft.',
    );
    expect((await axe.run(container, AXE_OPTIONS)).violations).toEqual([]);
  });

  it('follows the form in the preview: the title, the text rendered by the server without video players, the ways in', async () => {
    renderForm();

    // No video plays there: the field offers none
    expect(screen.queryByRole('button', { name: 'Add a video' })).toBeNull();
    await write(screen.getByRole('textbox', { name: 'Title' }), 'Join us');
    expect(within(previewOf()).getByRole('heading', { level: 3, name: 'Join us' })).toBeInTheDocument();

    await write(screen.getByRole('textbox', { name: 'Text' }), 'Hello');
    await waitFor(() => expect(within(previewOf()).getByText('Hello')).toBeInTheDocument(), { timeout: 2000 });
    expect(preview).toHaveBeenLastCalledWith('Hello', expect.any(AbortSignal), 'c1', { videos: false });
    // The page now asks before it is left
    expect(inertia.listeners.length).toBeGreaterThan(0);
  });

  it('says when the preview of the text is not available', async () => {
    preview.mockResolvedValue(null);
    renderForm();

    await write(screen.getByRole('textbox', { name: 'Text' }), 'Hello');

    expect(
      await screen.findByText('The preview of the text is not available. Try again in a moment.', {}, { timeout: 2000 }),
    ).toBeInTheDocument();
    expect((await axe.run(document.body, AXE_OPTIONS)).violations).toEqual([]);

    // An empty text needs no preview: the failure goes, and the preview says what an empty lock screen says
    const calls = preview.mock.calls.length;
    await userEvent.clear(screen.getByRole('textbox', { name: 'Text' }));
    expect(screen.queryByText('The preview of the text is not available. Try again in a moment.')).toBeNull();
    expect(within(previewOf()).getByText('This space is open to some members only.')).toBeInTheDocument();
    expect(preview.mock.calls.length).toBe(calls);
  });

  it('the preview loading: the text waits for the server in the preview of the page', async () => {
    // The server does not answer yet
    preview.mockImplementation(() => new Promise(() => undefined));
    const { container } = renderForm(full);

    await write(screen.getByRole('textbox', { name: 'Text' }), ' More');
    await waitFor(() => expect(preview).toHaveBeenCalled(), { timeout: 2000 });
    // The preview of the page keeps the last good render while the next one loads, and says no failure
    expect(within(previewOf()).getByRole('heading', { level: 3, name: 'Join the advanced course' })).toBeInTheDocument();
    expect(screen.queryByText('The preview of the text is not available. Try again in a moment.')).toBeNull();
    expect((await axe.run(container, AXE_OPTIONS)).violations).toEqual([]);
  });

  it('the preview loading: the text waits for the server in the Preview tab of the editor', async () => {
    preview.mockImplementation(() => new Promise(() => undefined));
    const { container } = renderForm(full);

    await userEvent.click(screen.getByRole('tab', { name: 'Preview' }));
    expect(await screen.findByText('Loading the preview')).toBeInTheDocument();
    expect((await axe.run(container, AXE_OPTIONS)).violations).toEqual([]);
  });

  it('the image upload busy: "Choose an image" is busy and keeps the focus, "Remove the image" waits', async () => {
    const upload = vi.spyOn(knowiiApiClient.communities.uploads, 'image').mockImplementation(() => new Promise(() => undefined));
    const { container } = renderForm(full);

    const button = screen.getByRole('button', { name: 'Change the image' });
    button.focus();
    // The file of the picker that the button opened: the focus stays on the button, as in the browser
    fireEvent.change(container.querySelector('#lock-screen-image-file') as HTMLInputElement, {
      target: { files: [new File(['image'], 'offer.png', { type: 'image/png' })] },
    });

    await waitFor(() => expect(upload).toHaveBeenCalled());
    const busy = screen.getByRole('button', { name: /^(Loading ?)?Change the image$/ });
    expect(busy).toHaveAttribute('aria-busy', 'true');
    expect(busy).toHaveFocus();
    expect(screen.getByRole('button', { name: 'Remove the image' })).toBeDisabled();
    expect((await axe.run(container, AXE_OPTIONS)).violations).toEqual([]);
  });

  it('saves the switch and the lock screen with one PUT: "Save" is busy and keeps the focus, then "Saved"', async () => {
    let answer: (value: Awaited<ReturnType<typeof knowiiApiClient.communities.spaces.lockScreen.update>>) => void = () => undefined;
    update.mockImplementation(() => new Promise((resolve) => (answer = resolve)));
    renderForm();

    await userEvent.click(theSwitch());
    await write(screen.getByRole('textbox', { name: 'Title' }), 'Join us');
    await userEvent.click(screen.getByRole('button', { name: 'Add a way in' }));
    await write(within(screen.getByRole('group', { name: 'Way in 1' })).getByRole('textbox', { name: 'Name' }), 'Buy the course');
    await write(within(screen.getByRole('group', { name: 'Way in 1' })).getByRole('textbox', { name: 'Link' }), 'https://shop.example.com');
    save().focus();
    await userEvent.keyboard('{Enter}');

    await waitFor(() => expect(save()).toHaveAttribute('aria-busy', 'true'));
    expect(save()).toHaveFocus();
    expect((await axe.run(document.body, AXE_OPTIONS)).violations).toEqual([]);
    expect(update).toHaveBeenCalledWith('c1', 's1', {
      show_locked: true,
      title: 'Join us',
      body: null,
      image_upload_cuid: null,
      image_alt: null,
      ways_in: [{ name: 'Buy the course', text: '', url: 'https://shop.example.com' }],
    });

    answer({
      ok: true,
      message: 'Lock screen saved',
      data: {
        ...empty,
        title: 'Join us',
        show_locked: true,
        ways_in: [{ name: 'Buy the course', text: '', url: 'https://shop.example.com' }],
      },
    });

    expect(await screen.findByText('Saved')).toBeInTheDocument();
    expect(save()).not.toHaveAttribute('aria-busy', 'true');
    expect(save()).toHaveFocus();
    expect((await axe.run(document.body, AXE_OPTIONS)).violations).toEqual([]);
    // Saved: the page no longer asks before it is left
    await waitFor(() => expect(inertia.listeners).toHaveLength(0));
  });

  it('gives the focus to the button of the image when the server refuses the image', async () => {
    update.mockResolvedValue({
      ok: false,
      status: 400,
      message: 'The request is invalid',
      errors: { image_upload_cuid: ['This image is gone'] },
    });
    renderForm(full);
    await userEvent.click(save());

    expect(await screen.findByText('This image is gone')).toHaveAttribute('role', 'alert');
    await waitFor(() => expect(screen.getByRole('button', { name: 'Change the image' })).toHaveFocus());
  });

  it('shows the errors of the server next to their fields, as alerts, with the focus on the first one', async () => {
    update.mockResolvedValue({
      ok: false,
      status: 400,
      message: 'The request is invalid',
      errors: {
        show_locked: ['Only a space for access groups can be shown with a lock'],
        title: ['The title is too long'],
        'ways_in.1.url': ['Use an address that starts with http:// or https://'],
      },
    });
    const { container } = renderForm({ ...full, ways_in: full.ways_in.slice(0, 2) });

    save().focus();
    await userEvent.keyboard('{Enter}');

    const alerts = await screen.findAllByRole('alert');
    expect(alerts.map((alert) => alert.textContent)).toEqual(
      expect.arrayContaining([
        'Only a space for access groups can be shown with a lock',
        'The title is too long',
        'Use an address that starts with http:// or https://',
      ]),
    );
    const secondLink = within(screen.getByRole('group', { name: 'Way in 2' })).getByRole('textbox', { name: 'Link' });
    expect(secondLink).toHaveAttribute('aria-invalid', 'true');
    expect(secondLink).toHaveAccessibleDescription(/^Use an address that starts with http:\/\/ or https:\/\//);
    expect(screen.getByRole('textbox', { name: 'Title' })).toHaveAttribute('aria-invalid', 'true');
    // The switch comes before the fields
    await waitFor(() => expect(screen.getByRole('switch')).toHaveFocus());
    // The status names the fields, as the screen shows them
    expect(screen.getByText('Check 3 fields: the switch, Title, the link of way in 2.')).toBeInTheDocument();
    expect((await axe.run(container, AXE_OPTIONS)).violations).toEqual([]);
  });

  it('checks the fields before it sends: a link that is not http or https and a missing name, next to their fields', async () => {
    renderForm();

    await userEvent.click(screen.getByRole('button', { name: 'Add a way in' }));
    await write(within(screen.getByRole('group', { name: 'Way in 1' })).getByRole('textbox', { name: 'Link' }), 'shop.example.com');
    save().focus();
    await userEvent.keyboard('{Enter}');

    expect(await screen.findByText('Use an address that starts with http:// or https://')).toHaveAttribute('role', 'alert');
    expect(screen.getByText('Enter the name of the way in')).toHaveAttribute('role', 'alert');
    expect(screen.getByText('Check 2 fields: the name of way in 1, the link of way in 1.')).toBeInTheDocument();
    expect(update).not.toHaveBeenCalled();
    await waitFor(() => expect(within(screen.getByRole('group', { name: 'Way in 1' })).getAllByRole('textbox')[0]).toHaveFocus());
    expect((await axe.run(document.body, AXE_OPTIONS)).violations).toEqual([]);
  });

  it.each([
    ['a file that is not an image', new File(['%PDF'], 'offer.pdf', { type: 'application/pdf' }), 'Choose a JPEG, PNG, WebP or GIF image.'],
    [
      'an image over the limit',
      new File([new Uint8Array(MAX_UPLOAD_SIZE_BYTES + 1)], 'huge.png', { type: 'image/png' }),
      `The image is too large (maximum ${MAX_UPLOAD_SIZE_BYTES / (1024 * 1024)} MB).`,
    ],
  ])('refuses %s before any upload, with an alert next to the button', async (_what, file, message) => {
    const upload = vi.spyOn(knowiiApiClient.communities.uploads, 'image');
    const { container } = renderForm();

    await userEvent.upload(container.querySelector('#lock-screen-image-file') as HTMLInputElement, file, { applyAccept: false });

    const alert = await screen.findByText(message);
    expect(alert).toHaveAttribute('role', 'alert');
    // The button names the alert in its description
    expect(screen.getByRole('button', { name: 'Choose an image' }).getAttribute('aria-describedby')).toContain(alert.id);
    expect(upload).not.toHaveBeenCalled();
    expect((await axe.run(document.body, AXE_OPTIONS)).violations).toEqual([]);
  });

  it('shows the sentence of the server when the community has no room for the image (#1909)', async () => {
    const message = 'This community has no room for this image.';
    vi.spyOn(knowiiApiClient.communities.uploads, 'image').mockResolvedValue({ ok: false, status: 409, message, errors: {} });
    const { container } = renderForm();

    await userEvent.upload(
      container.querySelector('#lock-screen-image-file') as HTMLInputElement,
      new File(['x'], 'desk.png', { type: 'image/png' }),
    );

    expect(await screen.findByText(message)).toHaveAttribute('role', 'alert');
  });

  it('uploads a chosen image and sends its upload; "Remove the image" sends none and gives the focus to "Choose an image"', async () => {
    const upload = vi.spyOn(knowiiApiClient.communities.uploads, 'image').mockResolvedValue({
      ok: true,
      message: '',
      data: {
        cuid: 'up9',
        url: '/files/uploads/new.png',
        mime_type: 'image/png',
        width: 800,
        height: 400,
        size_bytes: 10,
        alt: 'x',
        created_at: now,
      },
    });
    update.mockResolvedValue({
      ok: true,
      message: '',
      data: {
        ...empty,
        image: { url: '/files/uploads/new.png', width: 800, height: 400, srcset: null, sizes: null, alt: 'A desk' },
        image_upload_cuid: 'up9',
      },
    });
    const { container } = renderForm();

    const file = new File(['image'], 'offer.png', { type: 'image/png' });
    await userEvent.upload(container.querySelector('#lock-screen-image-file') as HTMLInputElement, file);

    await waitFor(() => expect(upload).toHaveBeenCalledWith('c1', file, 'The image of a lock screen'));
    // Without a description the image is decorative: no role of its own
    await waitFor(() => expect(previewOf().querySelector('img')).toHaveAttribute('src', '/files/uploads/new.png'));
    await write(screen.getByRole('textbox', { name: 'Image description' }), 'A desk');
    await userEvent.click(save());
    await waitFor(() =>
      expect(update).toHaveBeenCalledWith('c1', 's1', expect.objectContaining({ image_upload_cuid: 'up9', image_alt: 'A desk' })),
    );

    await userEvent.click(screen.getByRole('button', { name: 'Remove the image' }));
    await waitFor(() => expect(screen.getByRole('button', { name: 'Choose an image' })).toHaveFocus());
  });
});

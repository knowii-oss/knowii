import { beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { router } from '@inertiajs/react';
import type * as Inertia from '@inertiajs/react';
import type { Community } from '@knowii/common';
import { AppDataProvider, COMMUNITY_VISIBILITY_DESCRIPTIONS, knowiiApiClient } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import CreateCommunityDialog from './CreateCommunityDialog';

vi.mock('ziggy-js', () => ({
  useRoute: () => (name: string, params?: Record<string, string>) => (params ? `/${name}/${Object.values(params).join('/')}` : `/${name}`),
}));
// The legal texts of the instance (#1653): a test sets the ones that exist, or removes the prop
const shared = vi.hoisted((): { legalPages?: string[] } => ({}));
vi.mock('@inertiajs/react', async (importOriginal) => ({
  ...(await importOriginal<typeof Inertia>()),
  usePage: () => ({ props: shared }),
}));

function renderDialog(sharedLimit: string | null = null) {
  const onHide = vi.fn();
  const onCommunityCreated = vi.fn();
  render(
    <AppDataProvider>
      <Toaster />
      <CreateCommunityDialog visible onHide={onHide} onCommunityCreated={onCommunityCreated} sharedLimit={sharedLimit} />
    </AppDataProvider>,
  );
  return { onHide, onCommunityCreated };
}

describe('CreateCommunityDialog', () => {
  beforeEach(() => {
    vi.restoreAllMocks();
    shared.legalPages = ['privacy-policy', 'terms-of-service', 'dpa'];
  });

  it('checks the name once after the typing pauses and says when it is available (#1136)', async () => {
    const check = vi
      .spyOn(knowiiApiClient.communities, 'isNameAvailable')
      .mockResolvedValue({ ok: true, message: '', data: { available: true } });
    renderDialog();

    await userEvent.type(screen.getByLabelText('Name'), 'Gardeners');

    expect(await screen.findByText('This name is available.')).toBeInTheDocument();
    expect(check).toHaveBeenCalledTimes(1);
    expect(check).toHaveBeenCalledWith({ name: 'Gardeners' }, expect.any(AbortSignal));
    expect(screen.getByRole('button', { name: 'Create the community' })).toBeEnabled();
  });

  it('blocks the creation while the name is taken (#1136)', async () => {
    vi.spyOn(knowiiApiClient.communities, 'isNameAvailable').mockResolvedValue({ ok: true, message: '', data: { available: false } });
    renderDialog();

    await userEvent.type(screen.getByLabelText('Name'), 'Knowledge Builders');

    expect(await screen.findByText('This name is already taken. Choose another one.')).toBeInTheDocument();
    expect(screen.getByLabelText('Name')).toHaveAttribute('aria-invalid', 'true');
    expect(screen.getByLabelText('Name')).toHaveAttribute('aria-describedby', 'name-status');
    expect(screen.getByRole('button', { name: 'Create the community' })).toBeDisabled();
  });

  it('does not check a name that breaks the rules, or the name of a personal community (#1136)', async () => {
    const check = vi
      .spyOn(knowiiApiClient.communities, 'isNameAvailable')
      .mockResolvedValue({ ok: true, message: '', data: { available: false } });
    renderDialog();

    await userEvent.type(screen.getByLabelText('Name'), 'ab');
    await userEvent.click(screen.getByRole('radio', { name: /Personal/ }));
    await userEvent.type(screen.getByLabelText('Name'), 'c');
    await new Promise((resolve) => setTimeout(resolve, 400));

    expect(check).not.toHaveBeenCalled();
    expect(screen.queryByText(/already taken/)).not.toBeInTheDocument();
    await waitFor(() => expect(screen.getByRole('button', { name: 'Create the community' })).toBeEnabled());
  });

  it('lets the user create the community when the check fails: the server checks again (#1136)', async () => {
    vi.spyOn(knowiiApiClient.communities, 'isNameAvailable').mockResolvedValue({ ok: false, status: 429, message: 'Too many', errors: {} });
    renderDialog();

    await userEvent.type(screen.getByLabelText('Name'), 'Gardeners');

    await waitFor(() => expect(screen.getByRole('button', { name: 'Create the community' })).toBeEnabled());
    expect(screen.queryByText('Checking the name…')).not.toBeInTheDocument();
  });

  it('tells a shared community that the owner accepts the DPA, and a personal one nothing (#1353)', async () => {
    renderDialog();

    expect(screen.getByText(/By creating a community, you accept the/)).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'data processing agreement' })).toHaveAttribute('href', '/dpa.show');

    await userEvent.click(screen.getByRole('radio', { name: /Personal/ }));

    expect(screen.queryByText(/you accept the/)).not.toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'data processing agreement' })).not.toBeInTheDocument();
  });

  it('hides the two lines about the agreement when the instance has no agreement text, and without the prop (#1653)', async () => {
    for (const legalPages of [['privacy-policy', 'terms-of-service'], [], undefined]) {
      if (legalPages) {
        shared.legalPages = legalPages;
      } else {
        delete shared.legalPages;
      }
      const { unmount } = render(
        <AppDataProvider>
          <CreateCommunityDialog visible onHide={vi.fn()} onCommunityCreated={vi.fn()} />
        </AppDataProvider>,
      );

      // A shared community is selected: the lines would show with the text
      expect(screen.getByRole('radio', { name: /Private/ })).toBeChecked();
      expect(screen.queryByText('You will hold the data of your members; this agreement says how.')).not.toBeInTheDocument();
      expect(screen.queryByText(/you accept the/)).not.toBeInTheDocument();
      expect(screen.queryByRole('link', { name: 'data processing agreement' })).not.toBeInTheDocument();

      await userEvent.click(screen.getByRole('radio', { name: /Public/ }));
      expect(screen.queryByText(/agreement/)).not.toBeInTheDocument();
      unmount();
    }
  });

  it('creates a shared community on an instance without an agreement text (#1653)', async () => {
    shared.legalPages = [];
    vi.spyOn(knowiiApiClient.communities, 'isNameAvailable').mockResolvedValue({ ok: true, message: '', data: { available: true } });
    const create = vi.spyOn(knowiiApiClient.communities, 'create').mockResolvedValue({
      ok: true,
      message: 'Community created',
      data: { cuid: 'c1', name: 'Gardeners', slug: 'gardeners', description: '', visibility: 'private' } as Community,
    });
    vi.spyOn(router, 'visit').mockImplementation(() => undefined);
    renderDialog();

    await userEvent.type(screen.getByLabelText('Name'), 'Gardeners');
    await waitFor(() => expect(screen.getByRole('button', { name: 'Create the community' })).toBeEnabled());
    const form = screen.getByLabelText('Name').closest('form');
    if (!form) {
      throw new Error('form not found');
    }
    fireEvent.submit(form);

    await waitFor(() => expect(create).toHaveBeenCalledWith({ name: 'Gardeners', description: '', visibility: 'private' }));
  });

  it('selects "Private" first and shows the approved text of the selected choice under the switch (#1576)', async () => {
    renderDialog();

    expect(screen.getByRole('radio', { name: /Private/ })).toBeChecked();
    const group = screen.getByRole('radiogroup', { name: 'Community visibility' });
    expect(group).toHaveAccessibleDescription(COMMUNITY_VISIBILITY_DESCRIPTIONS.private);

    await userEvent.click(screen.getByRole('radio', { name: /Public/ }));
    expect(group).toHaveAccessibleDescription(COMMUNITY_VISIBILITY_DESCRIPTIONS.public);
    expect(screen.queryByText(COMMUNITY_VISIBILITY_DESCRIPTIONS.private)).not.toBeInTheDocument();

    await userEvent.click(screen.getByRole('radio', { name: /Personal/ }));
    expect(group).toHaveAccessibleDescription(COMMUNITY_VISIBILITY_DESCRIPTIONS.personal);
  });

  it('says why the owner accepts the DPA, before the link (#1576)', () => {
    renderDialog();

    const line = screen.getByText('You will hold the data of your members; this agreement says how.');
    const link = screen.getByRole('link', { name: 'data processing agreement' });
    expect(line.compareDocumentPosition(link) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(line).not.toContainElement(link);
  });

  it('opens the new community after the create (#1576), and no message covers its first question (#1595)', async () => {
    vi.spyOn(knowiiApiClient.communities, 'isNameAvailable').mockResolvedValue({ ok: true, message: '', data: { available: true } });
    const community = { cuid: 'c1', name: 'Gardeners', slug: 'gardeners', description: '', visibility: 'private' } as Community;
    const create = vi.spyOn(knowiiApiClient.communities, 'create').mockResolvedValue({
      ok: true,
      message: 'Community created',
      data: community,
    });
    let finishVisit: () => void = () => undefined;
    const visit = vi.spyOn(router, 'visit').mockImplementation((_url, options) => {
      finishVisit = () => options?.onFinish?.({} as never);
    });
    const { onHide, onCommunityCreated } = renderDialog();

    await userEvent.type(screen.getByLabelText('Name'), 'Gardeners');
    await waitFor(() => expect(screen.getByRole('button', { name: 'Create the community' })).toBeEnabled());
    // Enter in the name field (jsdom has no implicit submission with a submit button outside the form)
    const nameField = screen.getByLabelText('Name');
    expect(nameField).toHaveFocus();
    const form = nameField.closest('form');
    if (!form) {
      throw new Error('form not found');
    }
    fireEvent.submit(form);

    await waitFor(() => expect(visit).toHaveBeenCalledWith('/communities.show/gardeners', expect.anything()));
    expect(create).toHaveBeenCalledWith({ name: 'Gardeners', description: '', visibility: 'private' });
    expect(onCommunityCreated).toHaveBeenCalledWith(community);
    // Busy until the page is there: the focus is on the busy button, not lost with the form
    const submit = screen.getByRole('button', { name: /Create the community/ });
    expect(submit).toHaveAttribute('aria-busy', 'true');
    expect(submit).toHaveFocus();
    expect(onHide).not.toHaveBeenCalled();

    finishVisit();

    await waitFor(() => expect(onHide).toHaveBeenCalledOnce());
    expect(screen.queryByText(/Community created/)).not.toBeInTheDocument();
  });

  describe('a create that is refused (#1595)', () => {
    const refuse = async (answer: { status: number; message: string; errors?: Record<string, string[]> }) => {
      vi.spyOn(knowiiApiClient.communities, 'isNameAvailable').mockResolvedValue({ ok: true, message: '', data: { available: true } });
      const create = vi.spyOn(knowiiApiClient.communities, 'create').mockResolvedValue({ ok: false, errors: {}, ...answer });
      const { onHide } = renderDialog();
      await userEvent.type(screen.getByLabelText('Name'), 'Gardeners');
      await userEvent.type(screen.getByLabelText('Description'), 'A place to grow');
      const button = () => screen.getByRole('button', { name: 'Create the community' });
      await waitFor(() => expect(button()).toBeEnabled());
      await userEvent.click(button());
      expect(await screen.findAllByText(answer.message)).toHaveLength(1);
      expect(onHide).not.toHaveBeenCalled();
      // The words stay, and the next try is one press away
      expect(screen.getByLabelText('Name')).toHaveValue('Gardeners');
      expect(screen.getByLabelText('Description')).toHaveValue('A place to grow');
      await waitFor(() => expect(button()).toBeEnabled());
      await userEvent.click(button());
      await waitFor(() => expect(create).toHaveBeenCalledTimes(2));
      await waitFor(() => expect(button()).toBeEnabled());
    };

    it('says it once at the field, keeps the words, and lets the person try again', async () => {
      await refuse({ status: 400, message: 'Choose another name.', errors: { name: ['Choose another name.'] } });
      expect(screen.getByLabelText('Name')).toHaveAttribute('aria-invalid', 'true');
    });

    it('says it once beside the form when no field shows it, and keeps the words', async () => {
      await refuse({ status: 500, message: 'We could not create the community. Try again.' });
    });
  });

  it('closes at once when only the visibility changed, and asks once there is text (#1563)', async () => {
    const { onHide } = renderDialog();

    await userEvent.click(screen.getByRole('radio', { name: /Public/ }));
    await userEvent.keyboard('{Escape}');
    expect(onHide).toHaveBeenCalledOnce();
    expect(screen.queryByText('Discard your text?')).not.toBeInTheDocument();
  });

  it('asks before Escape or "Cancel" lose the text (#1563)', async () => {
    const { onHide } = renderDialog();

    await userEvent.type(screen.getByLabelText('Description'), 'A place to grow');
    await userEvent.keyboard('{Escape}');
    expect(await screen.findByText('Discard your text?')).toBeInTheDocument();
    expect(onHide).not.toHaveBeenCalled();

    await userEvent.click(screen.getByRole('button', { name: 'Keep writing' }));
    await waitFor(() => expect(screen.queryByText('Discard your text?')).not.toBeInTheDocument());
    expect(screen.getByLabelText('Description')).toHaveValue('A place to grow');

    await userEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Discard' }));
    expect(onHide).toHaveBeenCalledOnce();
  });

  describe('the most shared communities that one account owns (ADR 0077)', () => {
    const LIMIT = 'You own 10 communities, which is the most that one account can own here.';

    it('says it before the person types, with the field that has the focus, and allows a personal community only', async () => {
      vi.spyOn(knowiiApiClient.communities, 'isNameAvailable').mockResolvedValue({ ok: true, message: '', data: { available: true } });
      renderDialog(LIMIT);

      const message = screen.getByText(`${LIMIT} You can still create a personal community.`);
      expect(message).toHaveAttribute('id', 'create-community-limit');
      expect(screen.getByLabelText('Name')).toHaveAccessibleDescription(expect.stringContaining(LIMIT));

      await userEvent.type(screen.getByLabelText('Name'), 'Gardeners');
      await screen.findByText('This name is available.');
      expect(screen.getByRole('button', { name: 'Create the community' })).toBeDisabled();

      await userEvent.click(screen.getByRole('radio', { name: /Personal/ }));
      await waitFor(() => expect(screen.getByRole('button', { name: 'Create the community' })).toBeEnabled());
    });

    it('shows the words of the server in the dialog when the page was older than the limit', async () => {
      vi.spyOn(knowiiApiClient.communities, 'isNameAvailable').mockResolvedValue({ ok: true, message: '', data: { available: true } });
      vi.spyOn(knowiiApiClient.communities, 'create').mockResolvedValue({
        ok: false,
        status: 400,
        message: LIMIT,
        errors: { visibility: [LIMIT] },
        isRule: true,
      });
      renderDialog();

      await userEvent.type(screen.getByLabelText('Name'), 'Gardeners');
      await waitFor(() => expect(screen.getByRole('button', { name: 'Create the community' })).toBeEnabled());
      await userEvent.click(screen.getByRole('button', { name: 'Create the community' }));

      const alert = await screen.findByRole('alert');
      expect(alert).toHaveTextContent(`${LIMIT} You can still create a personal community.`);
      expect(screen.getByRole('dialog')).toContainElement(alert);
      expect(screen.getByLabelText('Name')).toHaveValue('Gardeners');
      expect(screen.getByRole('button', { name: 'Create the community' })).toBeDisabled();
    });

    it('says nothing of it below the limit', () => {
      renderDialog();

      expect(screen.queryByText(/the most that one account can own here/)).toBeNull();
    });
  });
});

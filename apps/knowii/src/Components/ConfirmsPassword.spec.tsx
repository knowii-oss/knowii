import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { ReactElement, ReactNode } from 'react';
import { act, createEvent, fireEvent, render as renderOnly, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ActionProofState } from '@knowii/common';
import { AppDataProvider } from '@knowii/common';
import { Toaster } from '@/Components/ui';
import ConfirmsPassword from './ConfirmsPassword';
import { EXPIRED_FORM_ERROR } from './LostConnection';

const axiosGet = vi.fn();
const axiosPost = vi.fn();

const routerVisit = vi.fn();

vi.mock('ziggy-js', () => ({ useRoute: () => (name: string) => `/${name}` }));
const routerPost = vi.fn();
vi.mock('@inertiajs/react', () => ({
  router: { visit: (...args: unknown[]) => routerVisit(...args), post: (...args: unknown[]) => routerPost(...args) },
}));
vi.mock('axios', () => ({
  default: { get: (...args: unknown[]) => axiosGet(...args), post: (...args: unknown[]) => axiosPost(...args) },
}));

const onConfirm = vi.fn();

const withMessages = ({ children }: { children: ReactNode }) => (
  <AppDataProvider>
    {children}
    <Toaster />
  </AppDataProvider>
);
const render = (ui: ReactElement) => renderOnly(ui, { wrapper: withMessages });

function renderDialog() {
  render(<ConfirmsPassword onConfirm={onConfirm}>{(start) => <button onClick={start}>Turn on</button>}</ConfirmsPassword>);
}

async function typeThePassword(password: string) {
  await userEvent.click(screen.getByRole('button', { name: 'Turn on' }));
  await userEvent.type(await screen.findByLabelText('Password'), password);
  await userEvent.click(screen.getByRole('button', { name: 'Confirm' }));
}

beforeEach(() => {
  axiosGet.mockReset().mockResolvedValue({ data: { confirmed: false } });
  axiosPost.mockReset();
  routerVisit.mockReset();
  routerPost.mockReset();
  onConfirm.mockReset();
});

describe('ConfirmsPassword', () => {
  it('goes on without the dialog when the password was confirmed a moment ago', async () => {
    axiosGet.mockResolvedValue({ data: { confirmed: true } });
    renderDialog();

    await userEvent.click(screen.getByRole('button', { name: 'Turn on' }));

    expect(onConfirm).toHaveBeenCalledTimes(1);
    expect(screen.queryByLabelText('Password')).not.toBeInTheDocument();
  });

  it('goes on after the right password', async () => {
    axiosPost.mockResolvedValue({ data: {} });
    renderDialog();

    await typeThePassword('the-password');

    expect(axiosPost).toHaveBeenCalledWith('/password.confirm', { password: 'the-password' });
    expect(onConfirm).toHaveBeenCalledTimes(1);
  });

  it('shows the message of the server for a wrong password, and keeps the dialog open', async () => {
    axiosPost.mockRejectedValue({
      response: { status: 400, data: { errors: { password: ['This password does not match our records.'] } } },
    });
    renderDialog();

    await typeThePassword('a-wrong-password');

    expect(await screen.findByText('This password does not match our records.')).toBeInTheDocument();
    expect(screen.getByLabelText('Password')).toHaveFocus();
    expect(onConfirm).not.toHaveBeenCalled();
  });

  it.each([
    [500, 'We could not check the password. Try again.'],
    // Without an answer, there is no response
    [undefined, 'Could not reach the server. Check your connection, then try again.'],
    [419, 'This page was open for too long. Reload it, then try again.'],
    [429, 'Too many tries. Wait a minute, then try again.'],
  ])('says once that nobody looked at the password (%s), and keeps it', async (status, words) => {
    axiosPost.mockRejectedValue(status === undefined ? {} : { response: { status, data: { message: 'Server Error' } } });
    renderDialog();

    await typeThePassword('the-password');

    expect(await screen.findAllByText(words)).toHaveLength(1);
    expect(screen.getByLabelText('Password')).toHaveValue('the-password');
    expect(screen.getByLabelText('Password')).toHaveFocus();
    expect(onConfirm).not.toHaveBeenCalled();
  });

  it.each([
    ['the password', '/password.confirmation', { response: { status: 500 } }, 'We could not ask for your password. Try again.'],
    ['the password', '/password.confirmation', {}, 'Could not reach the server. Check your connection, then try again.'],
    ['the password', '/password.confirmation', { response: { status: 401 } }, 'You are signed out. Sign in, then try again.'],
    ['the code', '/two-factor.code.status', { response: { status: 500 } }, 'We could not ask for a code of your second factor. Try again.'],
  ])('says that the action did not start when the question of %s does not come (%s)', async (_question, broken, reason, words) => {
    let isBroken = true;
    axiosGet.mockImplementation((url: string) =>
      url === broken && isBroken ? Promise.reject(reason) : Promise.resolve({ data: { confirmed: true } }),
    );
    render(
      <ConfirmsPassword withSecondFactorCode onConfirm={onConfirm}>
        {(start) => <button onClick={start}>Turn on</button>}
      </ConfirmsPassword>,
    );

    await userEvent.click(screen.getByRole('button', { name: 'Turn on' }));

    expect(await screen.findByText(words)).toBeInTheDocument();
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    expect(onConfirm).not.toHaveBeenCalled();
    // The question comes at the next try: the message goes
    isBroken = false;
    await userEvent.click(screen.getByRole('button', { name: 'Turn on' }));
    await vi.waitFor(() => expect(onConfirm).toHaveBeenCalledOnce());
    expect(screen.queryByText(words)).not.toBeInTheDocument();
  });

  it('goes to the sign-in page when the session ended at its last wrong password (401)', async () => {
    axiosPost.mockRejectedValue({ response: { status: 401, data: { message: 'Too many wrong passwords. Sign in again.' } } });
    renderDialog();

    await typeThePassword('a-wrong-password');

    await vi.waitFor(() => expect(routerVisit).toHaveBeenCalledWith('/login'));
    await vi.waitFor(() => expect(screen.queryByLabelText('Password')).not.toBeInTheDocument());
    expect(onConfirm).not.toHaveBeenCalled();
  });

  it('asks for a code of the second factor after the password when the action needs one (ADR 0078)', async () => {
    axiosGet.mockImplementation((url: string) => Promise.resolve({ data: { confirmed: url === '/password.confirmation' } }));
    axiosPost.mockRejectedValueOnce({
      response: {
        status: 400,
        data: { errors: { code: ['This code is not correct. Enter the code that your app shows now, or a recovery code.'] } },
      },
    });
    axiosPost.mockResolvedValueOnce({ data: { confirmed: true } });
    render(
      <ConfirmsPassword withSecondFactorCode onConfirm={onConfirm}>
        {(start) => <button onClick={start}>Show recovery codes</button>}
      </ConfirmsPassword>,
    );

    await userEvent.click(screen.getByRole('button', { name: 'Show recovery codes' }));
    await userEvent.type(await screen.findByLabelText('Code'), '000000');
    await userEvent.click(screen.getByRole('button', { name: 'Confirm' }));

    expect(
      await screen.findByText('This code is not correct. Enter the code that your app shows now, or a recovery code.'),
    ).toBeInTheDocument();
    expect(screen.getByLabelText('Code')).toHaveFocus();
    expect(onConfirm).not.toHaveBeenCalled();

    await userEvent.clear(screen.getByLabelText('Code'));
    await userEvent.type(screen.getByLabelText('Code'), '123456');
    await userEvent.click(screen.getByRole('button', { name: 'Confirm' }));

    expect(axiosPost).toHaveBeenLastCalledWith('/two-factor.code.confirm', { code: '123456' });
    await vi.waitFor(() => expect(onConfirm).toHaveBeenCalledTimes(1));
  });

  it('goes on without a dialog when the code was confirmed a moment ago', async () => {
    axiosGet.mockResolvedValue({ data: { confirmed: true } });
    render(
      <ConfirmsPassword withSecondFactorCode onConfirm={onConfirm}>
        {(start) => <button onClick={start}>Turn off</button>}
      </ConfirmsPassword>,
    );

    await userEvent.click(screen.getByRole('button', { name: 'Turn off' }));

    await vi.waitFor(() => expect(onConfirm).toHaveBeenCalledTimes(1));
    expect(axiosGet).toHaveBeenCalledWith('/two-factor.code.status');
  });

  it('sends an account without a password to the provider for a new sign-in, and back to the page (ADR 0078)', async () => {
    const proof: ActionProofState = { kind: 'sign_in', label: 'Example account', proved_until: null, error: null, status: null };
    render(
      <ConfirmsPassword proof={proof} returnTo="api-tokens" onConfirm={onConfirm}>
        {(start) => <button onClick={start}>Create</button>}
      </ConfirmsPassword>,
    );

    await userEvent.click(screen.getByRole('button', { name: 'Create' }));

    const dialog = await screen.findByRole('dialog', { name: 'Confirm it is you' });
    expect(dialog).toHaveTextContent('confirm with Example account: sign in again when it asks you to');
    await userEvent.click(screen.getByRole('button', { name: 'Confirm with Example account' }));
    expect(routerPost).toHaveBeenCalledWith('/oidc.confirm', { return: 'api-tokens' }, expect.anything());
    // The dialog asked the server for the state of the proof first
    expect(axiosGet).toHaveBeenCalledWith('/action-proof.status');
    expect(onConfirm).not.toHaveBeenCalled();
  });

  it('asks for no new sign-in on the page of another account than the one of now, and says why (ADR 0107)', async () => {
    const proof: ActionProofState = { kind: 'sign_in_link', label: null, proved_until: null, error: null, status: null };
    axiosGet.mockRejectedValue({ response: { status: 401, data: { message: 'Another account.', metadata: { signed_in_as: 'Cem' } } } });
    render(
      <ConfirmsPassword proof={proof} onConfirm={onConfirm}>
        {(start) => <button onClick={start}>Turn on</button>}
      </ConfirmsPassword>,
    );

    await userEvent.click(screen.getByRole('button', { name: 'Turn on' }));

    expect(await screen.findAllByRole('alert')).toHaveLength(1);
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(onConfirm).not.toHaveBeenCalled();
  });

  it('stays on the page of another account than the one of now after the password, and sends nobody to the sign-in (ADR 0107)', async () => {
    axiosPost.mockRejectedValue({ response: { status: 401, data: { message: 'Another account.', metadata: { signed_in_as: 'Cem' } } } });
    renderDialog();

    await typeThePassword('the-password');

    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(routerVisit).not.toHaveBeenCalled();
    expect(onConfirm).not.toHaveBeenCalled();
  });

  it('sends a sign-in link to an account without a password and without a provider account, and says so', async () => {
    routerPost.mockImplementation((_url: string, _data: unknown, options: { onSuccess: (page: unknown) => void; onFinish: () => void }) => {
      // The words of the server: here a link went a moment ago
      options.onSuccess({
        props: { actionProof: { status: 'A link went to your address less than a minute ago: use that one.', error: null } },
      });
      options.onFinish();
    });
    const proof: ActionProofState = { kind: 'sign_in_link', label: null, proved_until: null, error: null, status: null };
    render(
      <ConfirmsPassword proof={proof} onConfirm={onConfirm}>
        {(start) => <button onClick={start}>Sign out of other browsers</button>}
      </ConfirmsPassword>,
    );

    await userEvent.click(screen.getByRole('button', { name: 'Sign out of other browsers' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Send me a link' }));

    expect(routerPost).toHaveBeenCalledWith('/login.link.confirm', { return: 'profile' }, expect.anything());
    expect(screen.getByRole('status')).toHaveTextContent('A link went to your address less than a minute ago: use that one.');
    expect(screen.queryByRole('button', { name: 'Send me a link' })).not.toBeInTheDocument();
    expect(onConfirm).not.toHaveBeenCalled();
  });

  it.each([
    ['that did not go', {}, 1],
    // The message of the application says it for every page (LostConnection)
    ['of a page that was open for too long', { [EXPIRED_FORM_ERROR]: 'This page was open for too long.' }, 0],
  ])('says once the failure of a link %s', async (_what, errors, count) => {
    routerPost.mockImplementation((_url: string, _data: unknown, options: { onError: (errors: object) => void; onFinish: () => void }) => {
      options.onError(errors);
      options.onFinish();
    });
    const proof: ActionProofState = { kind: 'sign_in_link', label: null, proved_until: null, error: null, status: null };
    render(
      <ConfirmsPassword proof={proof} onConfirm={onConfirm}>
        {(start) => <button onClick={start}>Create</button>}
      </ConfirmsPassword>,
    );
    await userEvent.click(screen.getByRole('button', { name: 'Create' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Send me a link' }));

    expect(screen.queryAllByText('We could not send the link. Try again.')).toHaveLength(count);
    expect(screen.queryAllByRole('alert')).toHaveLength(count);
    expect(screen.getByRole('button', { name: 'Send me a link' })).toBeInTheDocument();
  });

  describe('an error of the action itself', () => {
    // An answer whose steps show their error to the next step only, not to the run of the tests
    const answered = (confirmed: boolean) => ({
      then: (next: (response: object) => void) => {
        let thrown: unknown;
        try {
          next({ data: { confirmed } });
        } catch (error) {
          thrown = error;
        }
        return { catch: (failed: (error: unknown) => void) => (thrown === undefined ? undefined : failed(thrown)) };
      },
    });

    it.each([
      ['after a password that holds', false, true],
      ['after a code that holds', true, true],
      ['after the right password', false, false],
    ])('is not said as a failure of the question (%s)', async (_when, withSecondFactorCode, holds) => {
      axiosGet.mockImplementation(() => answered(holds));
      axiosPost.mockImplementation(() => answered(true));
      onConfirm.mockImplementation(() => {
        throw new Error('The action has a defect');
      });
      render(
        <ConfirmsPassword withSecondFactorCode={withSecondFactorCode} onConfirm={onConfirm}>
          {(start) => <button onClick={start}>Turn on</button>}
        </ConfirmsPassword>,
      );
      if (holds) {
        await userEvent.click(screen.getByRole('button', { name: 'Turn on' }));
      } else {
        await typeThePassword('the-password');
      }

      expect(onConfirm).toHaveBeenCalledOnce();
      expect(screen.queryByText(/We could not|Could not reach the server/)).not.toBeInTheDocument();
    });
  });

  it('goes on at once while the new sign-in of the session holds', async () => {
    const proof: ActionProofState = {
      kind: 'sign_in',
      label: 'Example account',
      proved_until: new Date(Date.now() + 60_000).toISOString(),
      error: null,
      status: null,
    };
    render(
      <ConfirmsPassword proof={proof} onConfirm={onConfirm}>
        {(start) => <button onClick={start}>Connect</button>}
      </ConfirmsPassword>,
    );

    await userEvent.click(screen.getByRole('button', { name: 'Connect' }));

    await vi.waitFor(() => expect(onConfirm).toHaveBeenCalledTimes(1));
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
  });

  it('asks the server again when the tab gets the focus back, and goes on after a link opened in another tab', async () => {
    const proof: ActionProofState = { kind: 'sign_in_link', label: null, proved_until: null, error: null, status: null };
    axiosGet.mockResolvedValue({ data: { kind: 'sign_in_link', proved_until: null } });
    render(
      <ConfirmsPassword proof={proof} onConfirm={onConfirm}>
        {(start) => <button onClick={start}>Connect</button>}
      </ConfirmsPassword>,
    );

    await userEvent.click(screen.getByRole('button', { name: 'Connect' }));
    expect(await screen.findByRole('button', { name: 'Send me a link' })).toBeInTheDocument();

    axiosGet.mockResolvedValue({ data: { kind: 'sign_in_link', proved_until: new Date(Date.now() + 60_000).toISOString() } });
    window.dispatchEvent(new Event('focus'));

    expect(await screen.findByText(/You confirmed it is you/)).toBeInTheDocument();
    expect(onConfirm).not.toHaveBeenCalled();
    await userEvent.click(screen.getByRole('button', { name: 'Continue' }));
    expect(onConfirm).toHaveBeenCalledTimes(1);
  });

  /**
   * An account without a password asks for a link, opens it in another tab, and comes back: the dialog offers "Continue"
   */
  async function proveWithALinkInAnotherTab(): Promise<HTMLButtonElement> {
    const proof: ActionProofState = { kind: 'sign_in_link', label: null, proved_until: null, error: null, status: null };
    axiosGet.mockResolvedValue({ data: { kind: 'sign_in_link', proved_until: null } });
    axiosPost.mockRejectedValue({ response: { status: 400, data: { errors: { password: ['The password is not correct.'] } } } });
    routerPost.mockImplementation((_url: string, _data: unknown, options: { onSuccess: (page: unknown) => void; onFinish: () => void }) => {
      options.onSuccess({ props: { actionProof: { status: 'We sent a link to your email address.', error: null } } });
      options.onFinish();
    });
    render(
      <ConfirmsPassword proof={proof} onConfirm={onConfirm}>
        {(start) => <button onClick={start}>Create</button>}
      </ConfirmsPassword>,
    );

    await userEvent.click(screen.getByRole('button', { name: 'Create' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Send me a link' }));
    axiosGet.mockResolvedValue({ data: { kind: 'sign_in_link', proved_until: new Date(Date.now() + 60_000).toISOString() } });
    window.dispatchEvent(new Event('focus'));

    return (await screen.findByRole('button', { name: 'Continue' })) as HTMLButtonElement;
  }

  it('goes on with "Continue" and sends nothing else: the button does not become the button of the password (#1775)', async () => {
    const goOn = await proveWithALinkInAnotherTab();

    const click = createEvent.click(goOn);
    fireEvent(goOn, click);
    // A browser runs the default action of a clicked button after the page has drawn the result of the click: here, the
    // dialog closing. As a browser, submit the form of the button when it has become a submit button by then
    if (!click.defaultPrevented && goOn.isConnected && goOn.type === 'submit') {
      goOn.form?.requestSubmit(goOn);
    }

    expect(onConfirm).toHaveBeenCalledTimes(1);
    expect(axiosPost).not.toHaveBeenCalled();
  });

  it('keeps its step on screen while it closes: no password field and no button of the password (#1775)', async () => {
    const goOn = await proveWithALinkInAnotherTab();

    fireEvent.click(goOn);

    // The dialog fades out: it still shows the step of the link
    expect(onConfirm).toHaveBeenCalledTimes(1);
    expect(screen.getByText('Continue')).toBeInTheDocument();
    expect(document.querySelector('#confirm-password')).toBeNull();
    expect(document.querySelector('button[type="submit"][form="confirm-password-form"]')).toBeNull();
  });

  it('starts again without the state of the link of before, also when it starts again while it closes', async () => {
    await proveWithALinkInAnotherTab();
    axiosGet.mockResolvedValue({ data: { kind: 'sign_in_link', proved_until: null } });

    // Closed, then started again at once, before the end of the fade
    fireEvent.click(screen.getByText('Close', { selector: 'button' }));
    fireEvent.click(screen.getByText('Create', { selector: 'button' }));

    expect(await screen.findByRole('button', { name: 'Send me a link' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Continue' })).not.toBeInTheDocument();
    expect(screen.queryByText('We sent a link to your email address.')).not.toBeInTheDocument();
    expect(screen.queryByText(/You confirmed it is you/)).not.toBeInTheDocument();

    // Closed until the end of the fade, then started again
    fireEvent.click(screen.getByText('Cancel', { selector: 'button' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    fireEvent.click(screen.getByText('Create', { selector: 'button' }));

    expect(await screen.findByRole('button', { name: 'Send me a link' })).toBeInTheDocument();
    expect(screen.queryByText('We sent a link to your email address.')).not.toBeInTheDocument();
  });

  describe('a click while the dialog closes does nothing', () => {
    const button = (name: string) => screen.getByText(name, { selector: 'button' });

    it('a second "Continue" goes on once only', async () => {
      await proveWithALinkInAnotherTab();

      fireEvent.click(button('Continue'));
      fireEvent.click(button('Continue'));

      expect(onConfirm).toHaveBeenCalledTimes(1);
    });

    it('"Continue" after "Close" does not go on', async () => {
      await proveWithALinkInAnotherTab();

      fireEvent.click(button('Close'));
      fireEvent.click(button('Continue'));

      expect(onConfirm).not.toHaveBeenCalled();
    });

    it('"Send me a link" after "Cancel" sends nothing', async () => {
      const proof: ActionProofState = { kind: 'sign_in_link', label: null, proved_until: null, error: null, status: null };
      axiosGet.mockResolvedValue({ data: { kind: 'sign_in_link', proved_until: null } });
      render(
        <ConfirmsPassword proof={proof} onConfirm={onConfirm}>
          {(start) => <button onClick={start}>Create</button>}
        </ConfirmsPassword>,
      );
      await userEvent.click(screen.getByRole('button', { name: 'Create' }));
      await screen.findByRole('button', { name: 'Send me a link' });

      fireEvent.click(button('Cancel'));
      fireEvent.click(button('Send me a link'));

      expect(routerPost).not.toHaveBeenCalled();
    });

    it('"Confirm" of the password after "Cancel" sends nothing', async () => {
      axiosPost.mockResolvedValue({ data: {} });
      renderDialog();
      await userEvent.click(screen.getByRole('button', { name: 'Turn on' }));
      await userEvent.type(await screen.findByLabelText('Password'), 'the-password');

      fireEvent.click(button('Cancel'));
      fireEvent.click(button('Confirm'));

      expect(axiosPost).not.toHaveBeenCalled();
      expect(onConfirm).not.toHaveBeenCalled();
    });

    it('a second "Confirm" of the code sends nothing more', async () => {
      axiosGet.mockImplementation((url: string) => Promise.resolve({ data: { confirmed: url === '/password.confirmation' } }));
      axiosPost.mockResolvedValue({ data: { confirmed: true } });
      render(
        <ConfirmsPassword withSecondFactorCode onConfirm={onConfirm}>
          {(start) => <button onClick={start}>Show recovery codes</button>}
        </ConfirmsPassword>,
      );
      await userEvent.click(screen.getByRole('button', { name: 'Show recovery codes' }));
      await userEvent.type(await screen.findByLabelText('Code'), '123456');

      fireEvent.click(button('Confirm'));
      // The answer of the server: the dialog closes, and it is still on screen
      await act(async () => {
        await Promise.resolve();
      });
      expect(onConfirm).toHaveBeenCalledTimes(1);
      fireEvent.click(button('Confirm'));

      expect(axiosPost).toHaveBeenCalledTimes(1);
      expect(onConfirm).toHaveBeenCalledTimes(1);
    });
  });

  it('shows the reason of a refused sign-in at the provider, with the way out', async () => {
    const proof: ActionProofState = {
      kind: 'sign_in',
      label: 'Example account',
      proved_until: null,
      error: 'The sign-in provider did not confirm a new sign-in. If it happens again, choose a password.',
      status: null,
    };
    render(
      <ConfirmsPassword proof={proof} onConfirm={onConfirm}>
        {(start) => <button onClick={start}>Connect</button>}
      </ConfirmsPassword>,
    );

    await userEvent.click(screen.getByRole('button', { name: 'Connect' }));

    expect(await screen.findByText(/If it happens again, choose a password/)).toBeInTheDocument();
  });
});

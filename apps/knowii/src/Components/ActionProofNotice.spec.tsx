import { describe, expect, it } from 'vitest';
import { render, screen } from '@testing-library/react';
import ActionProofNotice from './ActionProofNotice';

describe('ActionProofNotice (ADR 0078)', () => {
  it('holds the anchor of the proof and says nothing without a result', () => {
    const { container } = render(
      <ActionProofNotice proof={{ kind: 'password', label: null, proved_until: null, error: null, status: null }} />,
    );

    expect(container.querySelector('#confirm-it-is-you')).toBeEmptyDOMElement();
  });

  it('says why a proof was refused, as an alert, and leaves the answer to a request of a link to the dialog', () => {
    render(
      <ActionProofNotice
        proof={{
          kind: 'sign_in',
          label: 'Example account',
          proved_until: null,
          error: 'This sign-in was not new enough.',
          status: 'We sent a link.',
        }}
      />,
    );

    expect(screen.getByRole('alert')).toHaveTextContent('This sign-in was not new enough.');
    expect(screen.queryByRole('status')).not.toBeInTheDocument();
  });

  it('says until when the new sign-in of an account without a password holds, and nothing after it', () => {
    const until = new Date(Date.now() + 4 * 60 * 1000).toISOString();
    const { unmount } = render(
      <ActionProofNotice proof={{ kind: 'sign_in_link', label: null, proved_until: until, error: null, status: null }} />,
    );
    expect(screen.getByRole('status')).toHaveTextContent('You confirmed it is you. You can make changes that ask for it until');
    unmount();

    const past = new Date(Date.now() - 1000).toISOString();
    render(<ActionProofNotice proof={{ kind: 'sign_in_link', label: null, proved_until: past, error: null, status: null }} />);
    expect(screen.queryByRole('status')).not.toBeInTheDocument();
  });

  it('says nothing of the time for an account with a password: its confirmation is the password', () => {
    const until = new Date(Date.now() + 60_000).toISOString();
    render(<ActionProofNotice proof={{ kind: 'password', label: null, proved_until: until, error: null, status: null }} />);

    expect(screen.queryByRole('status')).not.toBeInTheDocument();
  });
});

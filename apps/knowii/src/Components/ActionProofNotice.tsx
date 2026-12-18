import { format } from 'date-fns';
import type { ActionProofState } from '@knowii/common';
import { useNow } from '@/Components/Events/event-state';

interface Props {
  proof?: ActionProofState | undefined;
}

/**
 * The result of a proof of a sensitive action (ADR 0078), on the page that the proof came back to: the reason of a refusal,
 * "we sent a link", or until when a new sign-in of an account without a password holds. The anchor `confirm-it-is-you` is
 * the address that the server gives for the proof (App\Support\ActionProof::SECTION_ANCHOR).
 */
export default function ActionProofNotice({ proof }: Props) {
  // The present, renewed every 15 seconds: the line goes when the proof ends
  const now = useNow(15_000).getTime();
  const until = proof && proof.kind !== 'password' && proof.proved_until !== null ? new Date(proof.proved_until) : null;
  const holds = until !== null && !Number.isNaN(until.getTime()) && until.getTime() > now;

  return (
    <div id="confirm-it-is-you" className="scroll-mt-24">
      {proof?.error && (
        <p role="alert" className="mb-6 text-sm font-medium text-danger-text">
          {proof.error}
        </p>
      )}
      {proof?.status && (
        <p role="status" className="mb-6 text-sm font-medium text-success">
          {proof.status}
        </p>
      )}
      {holds && until && (
        <p role="status" className="mb-6 text-sm font-medium text-success">
          You confirmed it is you. You can make changes that ask for it until{' '}
          <time dateTime={until.toISOString()}>{format(until, 'p')}</time>.
        </p>
      )}
    </div>
  );
}

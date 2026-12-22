import type { CaptureStatus as CaptureStatusValue } from '@knowii/common';
import { FaLink, FaTriangleExclamation } from 'react-icons/fa6';
import { cn } from '@/Components/ui';

interface Props {
  status: CaptureStatusValue;
  className?: string;
}

/**
 * Where the capture of a resource is (ADR 0018): nothing once it is captured, "Saving a copy of the page" while the
 * queued job runs, "Could not save a copy of the page" after the last try, "Link only" when the member who added it kept
 * only the link (#1294). The screens never say "capture" (#1594). A status region, so
 * screen readers hear the change.
 */
export function CaptureStatus({ status, className }: Props) {
  return (
    <span role="status" className={cn('inline-flex items-center gap-1 text-xs', className)}>
      {(status === 'pending' || status === 'capturing') && (
        <>
          <span
            aria-hidden="true"
            className="size-3 animate-spin rounded-full border-2 border-overlay/20 border-t-secondary motion-reduce:animate-none"
          />
          <span className="text-muted">Saving a copy of the page…</span>
        </>
      )}
      {status === 'failed' && (
        <>
          <FaTriangleExclamation aria-hidden="true" className="text-warning" />
          <span className="text-muted">Could not save a copy of the page</span>
        </>
      )}
      {status === 'skipped' && (
        <>
          <FaLink aria-hidden="true" className="text-muted" />
          <span className="text-muted">Link only</span>
        </>
      )}
    </span>
  );
}

import { useState } from 'react';
import type { PlanNotice } from '@knowii/common';

/**
 * The refusal of the server when the page is older than the end of a plan (#1910). It stays until the next try. It also goes when the
 * notice of the page goes (`isClosed`): the plan gives it again, so the refusal is not true any more.
 */
export function usePlanRefusal(isClosed: boolean) {
  const [refusal, setRefusal] = useState<PlanNotice | null>(null);
  const [wasClosed, setWasClosed] = useState(isClosed);
  if (wasClosed !== isClosed) {
    setWasClosed(isClosed);
    if (!isClosed) {
      setRefusal(null);
    }
  }
  return [refusal, setRefusal] as const;
}

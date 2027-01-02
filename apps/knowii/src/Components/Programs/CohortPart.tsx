import type { ReactNode } from 'react';
import { useId } from 'react';
import { Card } from '@/Components/ui';

/** One part of a page of a host (#2064): a card with its title */
export function CohortPart({ title, children }: { title: string; children: ReactNode }) {
  const id = useId();
  return (
    <Card aria-labelledby={id} className="@container flex flex-col gap-4 p-4 sm:p-5">
      <h2 id={id} className="text-xl font-extrabold md:text-xl">
        {title}
      </h2>
      {children}
    </Card>
  );
}

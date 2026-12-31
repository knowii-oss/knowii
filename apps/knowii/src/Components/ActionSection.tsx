import type { PropsWithChildren, ReactNode } from 'react';
import SectionTitle from '@/Components/SectionTitle';
import { Card } from '@/Components/ui';

interface Props {
  title: ReactNode;
  description: string;
}

export default function ActionSection({ title, description, children }: PropsWithChildren<Props>) {
  return (
    <div className="md:grid md:grid-cols-3 md:gap-6">
      <SectionTitle title={title} description={description} />

      <div className="mt-5 md:col-span-2 md:mt-0">
        <Card as="div" className="px-4 py-5 wrap-break-word sm:p-6 large-text:px-[12px]">
          {children}
        </Card>
      </div>
    </div>
  );
}

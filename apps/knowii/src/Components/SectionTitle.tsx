import type { ReactNode } from 'react';

interface Props {
  title: ReactNode;
  description: string | ReactNode;
}

export default function SectionTitle({ title, description }: Props) {
  return (
    <div className="md:col-span-1">
      <div className="px-4 wrap-anywhere sm:px-0 large-text:px-0">
        <h2 className="text-lg font-extrabold md:text-xl">{title}</h2>
        <div className="mt-2 text-sm text-muted">{description}</div>
      </div>
    </div>
  );
}

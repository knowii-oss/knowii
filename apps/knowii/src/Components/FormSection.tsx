import type { FormEventHandler, PropsWithChildren, ReactNode, Ref } from 'react';
import SectionTitle from '@/Components/SectionTitle';
import { Card, cn } from '@/Components/ui';

interface Props {
  title: string;
  description: string | ReactNode;
  renderActions?(): ReactNode;
  onSubmit: FormEventHandler;
  /**
   * The form: `useFocusOnRefusal` finds its fields there
   */
  formRef?: Ref<HTMLFormElement>;
}

export default function FormSection({ onSubmit, formRef, renderActions, title, description, children }: PropsWithChildren<Props>) {
  const hasActions = !!renderActions;

  return (
    <div className="md:grid md:grid-cols-3 md:gap-6">
      <SectionTitle title={title} description={description} />

      <div className="mt-5 md:col-span-2 md:mt-0">
        <Card as="div" className="overflow-hidden">
          <form ref={formRef} onSubmit={onSubmit}>
            <div className={cn('px-4 py-5 sm:p-6 large-text:px-[12px]')}>
              <div className="grid grid-cols-6 gap-6">{children}</div>
            </div>

            {hasActions && (
              <div className="flex flex-row items-center justify-end border-t border-border bg-overlay/5 px-4 py-3 sm:px-6 large-text:px-[12px]">
                {renderActions?.()}
              </div>
            )}
          </form>
        </Card>
      </div>
    </div>
  );
}

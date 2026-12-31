import type { ReactNode } from 'react';
import { DialogBackdrop, DialogPanel, DialogTitle, Transition } from '@headlessui/react';
import { FaXmark } from 'react-icons/fa6';
import { cn } from './cn';
import { PanelRoot } from './PanelRoot';
import { useReturnFocus } from './use-return-focus';

export interface DrawerProps {
  open: boolean;
  onClose: () => void;
  /**
   * Accessible name of the drawer, shown at the top
   */
  title: ReactNode;
  side?: 'left' | 'right';
  // The accessible name of the close button: "Close menu" for the navigation drawers
  closeLabel?: string;
  /**
   * A button beside the close button: what a person must reach while the drawer is over the page
   */
  action?: ReactNode;
  /**
   * The padding and the scroll of the content are its own
   */
  isBare?: boolean;
  children?: ReactNode;
  className?: string;
}

/**
 * Panel that slides in from the side of the screen (navigation menus). Modal: same keyboard behavior as the Dialog.
 */
export function Drawer({
  open,
  onClose,
  title,
  side = 'left',
  closeLabel = 'Close menu',
  action,
  isBare = false,
  children,
  className,
}: DrawerProps) {
  useReturnFocus(open);

  return (
    <Transition show={open}>
      <PanelRoot onClose={onClose} className="relative z-50">
        <DialogBackdrop
          transition
          className="fixed inset-0 bg-black/60 transition-opacity duration-200 ease-out data-closed:opacity-0 motion-reduce:transition-none"
        />
        <div className={cn('fixed inset-y-0 flex w-full sm:max-w-sm', side === 'left' ? 'left-0' : 'right-0')}>
          <DialogPanel
            transition
            className={cn(
              'flex h-full w-full flex-col border-border bg-surface text-primary shadow-2xl',
              side === 'left' ? 'border-r' : 'border-l',
              'transition duration-200 ease-out motion-reduce:transition-none',
              side === 'left' ? 'data-closed:-translate-x-full' : 'data-closed:translate-x-full',
              className,
            )}
          >
            <div className={cn('flex items-center border-b border-border', isBare ? 'gap-1 py-1 pr-1 pl-4' : 'gap-4 px-5 py-3.5')}>
              <DialogTitle className="mr-auto flex min-w-0 items-center gap-3 text-xl font-extrabold">{title}</DialogTitle>
              {action}
              <button
                type="button"
                onClick={onClose}
                aria-label={closeLabel}
                className="flex size-11 shrink-0 cursor-pointer items-center justify-center rounded-lg text-muted transition-colors hover:bg-overlay/10 hover:text-primary"
              >
                <FaXmark aria-hidden="true" className="size-6" />
              </button>
            </div>
            <div className={cn('flex min-h-0 grow flex-col', !isBare && 'overflow-y-auto px-5 py-4')}>{children}</div>
          </DialogPanel>
        </div>
      </PanelRoot>
    </Transition>
  );
}

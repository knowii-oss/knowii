import type { ReactNode } from 'react';
import { useRef } from 'react';
import { Menu, MenuButton, MenuItems, MenuSeparator, Portal } from '@headlessui/react';
import { activeEntryClasses } from './active-entry';
import { cn } from './cn';
import { useLandmarkPortalTarget } from './landmark-portal';

export interface DropdownMenuProps {
  /**
   * Content of the trigger button (for example an avatar)
   */
  trigger: ReactNode;
  /**
   * Accessible name of the trigger button
   */
  label: string;
  /**
   * The menu entries: DropdownMenuItem elements
   */
  children: ReactNode;
  /**
   * Header shown above the entries (not focusable). Not in a window under 30rem high: the entries come first there
   */
  header?: ReactNode;
  triggerClassName?: string;
  align?: 'start' | 'end';
}

/**
 * Menu of actions or links, built on the Headless UI Menu (keyboard: Enter/Space/arrows open it,
 * arrows move, Enter activates, Escape closes). The open menu renders in the landmark of the button (or in its dialog),
 * not on the body (#1651).
 */
export function DropdownMenu({ trigger, label, children, header, triggerClassName, align = 'end' }: DropdownMenuProps) {
  const buttonRef = useRef<HTMLButtonElement>(null);
  const menuTarget = useLandmarkPortalTarget(buttonRef);
  return (
    <Menu>
      <MenuButton ref={buttonRef} aria-label={label} className={cn('flex cursor-pointer items-center rounded-full', triggerClassName)}>
        {trigger}
      </MenuButton>
      {/* Portal.Group is the only export of the PortalGroup of Headless UI */}
      <Portal.Group target={menuTarget}>
        <MenuItems
          anchor={{ to: align === 'end' ? 'bottom end' : 'bottom start', gap: 8 }}
          transition
          className={cn(
            'z-50 min-w-[min(16rem,calc(100vw-1rem))] rounded-xl border border-border bg-surface-elevated p-1 text-primary shadow-2xl focus:outline-none',
            'origin-top transition duration-100 ease-out data-closed:scale-95 data-closed:opacity-0 motion-reduce:transition-none',
          )}
        >
          {header && (
            <div data-slot="menu-header" className="max-w-72 px-3 pt-2 pb-3 [@media(height<30rem)]:hidden">
              {header}
            </div>
          )}
          {header && <DropdownMenuSeparator className="mt-0 [@media(height<30rem)]:hidden" />}
          {children}
        </MenuItems>
      </Portal.Group>
    </Menu>
  );
}

/**
 * Classes of a menu entry. Give them to the element rendered inside a Headless UI <MenuItem>
 * (an Inertia <Link> or a <button>). An entry that deletes has a red icon, and its word in the text color: on the active entry
 * a red word would be too weak (#1602).
 */
export const dropdownMenuItemClasses = cn(
  'flex w-full cursor-pointer items-center gap-3 rounded-lg px-3 py-2 max-md:min-h-11 text-left text-sm font-medium text-primary',
  activeEntryClasses,
);

/**
 * The line between two groups of entries. A border: forced colors show no fill
 */
export function DropdownMenuSeparator({ className }: { className?: string }) {
  return <MenuSeparator className={cn('mx-1 my-1 border-t border-border', className)} />;
}

export { MenuItem as DropdownMenuItem } from '@headlessui/react';

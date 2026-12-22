import type { ReactNode } from 'react';
import { isCurrentUrl, NavItem } from '@/Components/ui';

export interface MainMenuEntry {
  label: string;
  href: string;
  icon: ReactNode;
  /**
   * exact (default): only this page is active. prefix: the pages below it are active too.
   */
  match?: 'exact' | 'prefix';
}

interface Props {
  entries: readonly MainMenuEntry[];
  /**
   * The URL of the open page (the Inertia page URL)
   */
  currentUrl: string;
  onNavigate: () => void;
}

/**
 * The entries of the main menu (#686). The entry of the open page has the look of every navigation (`NavItem`, #1579).
 */
export default function MainMenu({ entries, currentUrl, onNavigate }: Props) {
  return (
    <ul className="flex w-full flex-col gap-1">
      {entries.map((entry) => (
        <li key={entry.href}>
          <NavItem
            href={entry.href}
            preserveState={true}
            onClick={onNavigate}
            icon={entry.icon}
            current={isCurrentUrl(entry.href, currentUrl, entry.match)}
            className="px-3 py-3 text-base"
          >
            {entry.label}
          </NavItem>
        </li>
      ))}
    </ul>
  );
}

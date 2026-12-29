import { FaMoon, FaSun } from 'react-icons/fa';
import { DropdownMenuItem, dropdownMenuItemClasses, useTheme } from '@/Components/ui';

/**
 * The theme in the user menu (#1580): the entry says what a press does. A visitor has `ThemeToggle` in the header.
 */
export function ThemeMenuItem() {
  const { theme, toggleTheme } = useTheme();
  const Icon = theme === 'dark' ? FaSun : FaMoon;

  return (
    <DropdownMenuItem>
      <button type="button" onClick={toggleTheme} className={dropdownMenuItemClasses}>
        <span aria-hidden="true" className="inline-flex w-5 shrink-0 items-center justify-center">
          <Icon />
        </span>
        {theme === 'dark' ? 'Use the light theme' : 'Use the dark theme'}
      </button>
    </DropdownMenuItem>
  );
}

import type { BoundFunctions, queries } from '@testing-library/react';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

type Scope = Pick<BoundFunctions<typeof queries>, 'getByRole' | 'getAllByRole'>;

/**
 * The button "..." of an item: `menuButton('the comment by Ada')`. The first one of the page or of `scope`
 */
export const menuButton = (item: string, scope: Scope = screen) =>
  scope.getAllByRole('button', { name: `More actions for ${item}` })[0] as HTMLElement;

/**
 * Presses an entry of the menu "..." of an item: `chooseInMenu('the comment by Ada', 'Delete')`
 */
export async function chooseInMenu(item: string, entry: string, scope: Scope = screen) {
  await userEvent.click(menuButton(item, scope));
  await userEvent.click(await screen.findByRole('menuitem', { name: entry }));
}

/**
 * The entries of the menu "..." of an item, in their order. The menu is closed again after it
 */
export async function menuEntries(item: string, scope: Scope = screen): Promise<string[]> {
  await userEvent.click(menuButton(item, scope));
  await screen.findByRole('menu');
  const entries = screen.getAllByRole('menuitem').map((entry) => entry.textContent ?? '');
  await userEvent.keyboard('{Escape}');
  return entries;
}

import { screen, waitFor } from '@testing-library/react';
import { expect } from 'vitest';

/**
 * After a click on an option of a `Combobox`: the list closes, and Headless UI gives the focus back to the field of the list in the next
 * frame. A person never types before that frame, but a test does, and on a busy machine its words then go to the wrong field. The
 * frame of the list was asked for before this one, so it is over when this one comes, however late
 */
export async function choiceEnds(): Promise<void> {
  await new Promise((resolve) => requestAnimationFrame(resolve));
  await waitFor(() => expect(screen.queryByRole('listbox')).not.toBeInTheDocument());
}

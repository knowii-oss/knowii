import userEvent from '@testing-library/user-event';

/**
 * Puts a text in a field in one piece, after what it holds. For a large form: each letter of `userEvent.type` draws the whole form again,
 * and a test with many letters takes seconds on a busy machine. A test about the typing itself types
 */
export async function write(field: Element, text: string): Promise<void> {
  await userEvent.click(field);
  await userEvent.paste(text);
}

/**
 * Finds the element of a sentence that holds a text of a member (`sentence` of the toolkit): the text is in an element of its
 * own, so `getByText('Ada left')` does not see the whole. Use: `getByText(sentenceText('Ada left'))`
 */
export const sentenceText = (text: string) => (_content: string, element: Element | null) =>
  element?.textContent === text && ![...element.children].some((child) => child.textContent === text);

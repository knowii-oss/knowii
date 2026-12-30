import { screen, within } from '@testing-library/react';

/**
 * The labels (`Badge`) with exactly this word: the boxes, in the order of the page. jsdom has no colors: the class of the border
 * is what a test can see of the variant (#1602)
 */
export const badgesWith = (word: string, place: HTMLElement = document.body): HTMLElement[] =>
  within(place)
    .queryAllByText(word)
    .map((text) => text.parentElement)
    .filter((box): box is HTMLElement => box?.matches('.rounded-md.border.text-xs') ?? false);

/** The only label with this word */
export function badgeWith(word: string, place?: HTMLElement): HTMLElement {
  const [badge, ...others] = badgesWith(word, place);
  if (!badge || others.length > 0) {
    throw new Error(`Not one label "${word}" but ${others.length + (badge ? 1 : 0)}. On the page: ${screen.queryAllByText(word).length}`);
  }
  return badge;
}

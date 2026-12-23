import type { ReactNode } from 'react';
import { Children } from 'react';

/**
 * Whether these children render something: null, undefined, booleans and an empty text do not. A component or a fragment
 * counts as content, also when it renders nothing: give null instead.
 */
export function hasContent(children: ReactNode): boolean {
  return Children.toArray(children).some((child) => child !== '');
}

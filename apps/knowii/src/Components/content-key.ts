import { createContext, useContext } from 'react';

/**
 * The key of the content of the page: it changes when the address shows another space or another item (PageOfAddress).
 * Outside the application (a test of one page) it never changes
 */
export const ContentKeyContext = createContext(0);

export const useContentKey = (): number => useContext(ContentKeyContext);

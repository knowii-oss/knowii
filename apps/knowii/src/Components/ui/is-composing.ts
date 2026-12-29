import type { KeyboardEvent } from 'react';

/**
 * An input method composes a word (Japanese, Chinese): its keys are not for the field, nor for what is around it. Safari says so with
 * the key code 229 only, for the Enter that ends the word
 */
export const isComposing = ({ nativeEvent }: KeyboardEvent): boolean => nativeEvent.isComposing || nativeEvent.keyCode === 229;

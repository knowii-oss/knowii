/**
 * What the field says when the comment that it is about goes while a member writes
 */
export const GONE_WORDS = {
  answered: 'The comment that you answer is gone.',
  edited: 'Your comment is gone.',
  sendOrCopy: 'You can send your words as a new comment, or copy them.',
  copyOnly: 'You can copy your words.',
  stillInThread: 'Your words still go in this thread.',
  send: 'Comment',
  // The member comes back to the page later
  moved: 'A comment that you wrote about is gone. Your words are in the field below.',
} as const;

/**
 * The words of the button that copies a text that cannot go where it was written for
 */
export const COPY_WORDS = {
  button: 'Copy the words',
  copied: 'Words copied',
  failed: 'Could not copy the words',
  detail: 'Select the text, then copy it.',
} as const;

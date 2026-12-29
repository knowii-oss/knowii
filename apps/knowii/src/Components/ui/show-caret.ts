/**
 * Scrolls a text field to its caret. The browser does it for a key only, not for a field that gets lower, nor for a text that a
 * button writes. A copy of the text gives the place of the caret: a text field does not tell it.
 */
export function showCaret(field: HTMLTextAreaElement): void {
  const { font, letterSpacing, padding, paddingTop, direction } = getComputedStyle(field);
  const copy = document.createElement('div');
  Object.assign(copy.style, {
    position: 'absolute',
    top: '0',
    left: '0',
    visibility: 'hidden',
    boxSizing: 'border-box',
    width: `${field.clientWidth}px`,
    whiteSpace: 'pre-wrap',
    overflowWrap: 'break-word',
    font,
    letterSpacing,
    padding,
    direction,
  });
  const caret = document.createElement('span');
  copy.append(field.value.slice(0, field.selectionEnd), caret, field.value.slice(field.selectionEnd));
  document.body.append(copy);
  const top = caret.offsetTop;
  const bottom = top + caret.offsetHeight;
  copy.remove();

  const room = Number.parseFloat(paddingTop) || 0;
  if (bottom + room > field.scrollTop + field.clientHeight) {
    field.scrollTop = bottom + room - field.clientHeight;
  } else if (top - room < field.scrollTop) {
    field.scrollTop = top - room;
  }
}

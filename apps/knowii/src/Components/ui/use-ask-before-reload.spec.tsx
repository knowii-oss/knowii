import { afterEach, expect, it, vi } from 'vitest';
import { cleanup, render } from '@testing-library/react';
import { letThePageGo, useAskBeforeReload } from './use-ask-before-reload';

function Words({ when = true }: { when?: boolean }) {
  useAskBeforeReload(when);
  return null;
}

// The browsers of today need preventDefault(), the older ones a value: jsdom takes one for the other
const reload = () => {
  const event = new Event('beforeunload', { cancelable: true });
  const prevent = vi.spyOn(event, 'preventDefault');
  const value = vi.spyOn(event, 'returnValue', 'set');
  window.dispatchEvent(event);
  expect(value).toHaveBeenCalledTimes(prevent.mock.calls.length);
  return prevent.mock.calls.length > 0;
};

afterEach(cleanup);

it('asks while the page holds words, and never when the application itself leaves the page (#1595)', () => {
  const { rerender } = render(<Words />);
  expect(reload()).toBe(true);

  const stays = letThePageGo();
  expect(reload()).toBe(false);
  stays();
  expect(reload()).toBe(true);

  // Words that the person writes later on a page that stayed
  letThePageGo();
  rerender(<Words when={false} />);
  rerender(<Words />);
  expect(reload()).toBe(true);
});

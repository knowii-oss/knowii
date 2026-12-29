import { afterEach, expect, it, vi } from 'vitest';
import type { SendVerb } from './send-key';
import { sendKeyHint } from './send-key';

afterEach(() => {
  vi.restoreAllMocks();
});

it.each<[string, string, SendVerb, string]>([
  ['Windows', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36', 'send', 'Ctrl+Enter sends.'],
  ['Linux', 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0', 'save', 'Ctrl+Enter saves.'],
  ['Android', 'Mozilla/5.0 (Linux; Android 16; K) AppleWebKit/537.36', 'publish', 'Ctrl+Enter publishes.'],
  ['a Mac', 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15', 'publish', 'Cmd+Enter publishes.'],
  [
    'an iPhone',
    'Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15',
    'create the page',
    'Cmd+Enter creates the page.',
  ],
])('names the key of the device: %s', (_device, userAgent, verb, hint) => {
  vi.spyOn(navigator, 'userAgent', 'get').mockReturnValue(userAgent);
  expect(sendKeyHint(verb)).toBe(hint);
});

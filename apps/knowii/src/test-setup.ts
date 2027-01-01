import './zod-setup'; // First, as in main.tsx: the tests parse with the same Zod setting as the application (#1777)
import '@testing-library/jest-dom/vitest';
import { cleanup, configure } from '@testing-library/react';
import { afterEach, vi } from 'vitest';
// Only this module: importing all of @knowii/common here would load Inertia before the specs mock it
import { leaveAllPresenceChannels } from '../../../libs/common/src/lib/hooks/use-presence';
import { fakeEcho, resetFakeEcho } from './test-utils/fake-echo';
// No Inertia in this module either: it only holds the dates that the member cleared on the "Catch up" card (#1476)
import { resetCatchUpState } from './Components/Notifications/catch-up-state';
// It imports nothing: the texts that a chat and the comments keep in the memory of the tab (#1582, #1589)
import { forgetTypedTexts } from './typed-texts';

// The whole suite runs in parallel: a slow worker must not turn a late answer into a failure (the default is 1 second)
configure({ asyncUtilTimeout: 3000 });

// jsdom lacks the browser APIs that Headless UI uses for anchored popovers and transitions
class ResizeObserverStub {
  observe(): void {
    // Not needed in tests
  }
  unobserve(): void {
    // Not needed in tests
  }
  disconnect(): void {
    // Not needed in tests
  }
}

if (!('ResizeObserver' in globalThis)) {
  Object.defineProperty(globalThis, 'ResizeObserver', { value: ResizeObserverStub, writable: true });
}

if (!Element.prototype.getAnimations) {
  Element.prototype.getAnimations = () => [];
}

// jsdom has no layout, so no scrolling: a test that looks at a scroll puts its own function here
if (!('scrollIntoView' in Element.prototype)) {
  Object.defineProperty(Element.prototype, 'scrollIntoView', { value: () => undefined, writable: true, configurable: true });
}

// Components subscribe to Reverb through useSocket (#1180): a fake Echo, unless a test defines its own
if (!('Echo' in window)) {
  Object.defineProperty(window, 'Echo', { value: fakeEcho, writable: true, configurable: true });
}

afterEach(() => {
  // A test that ends in the middle does not give its clock to the next ones
  vi.useRealTimers();
  cleanup();
  forgetTypedTexts();
  // The presence channels stay joined a little after a page leaves them (#1187): never between two tests
  leaveAllPresenceChannels();
  resetFakeEcho();
  resetCatchUpState();
});

import { useRef } from 'react';
import { act, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { stubPointer } from '@/test-utils/pointer';
import { useFieldInView } from './use-field-in-view';

// The chat holds the rest of the rules (`ChatComposer.spec.tsx`): these are the ones of a dialog and of an older Safari

function Form({ isOn = true }: { isOn?: boolean }) {
  const form = useRef<HTMLDivElement>(null);
  const field = useRef<HTMLTextAreaElement>(null);
  useFieldInView(form, field, isOn);
  return (
    <div data-testid="dialog">
      <ul data-testid="list" />
      <div ref={form} data-testid="form">
        <textarea ref={field} />
      </div>
    </div>
  );
}

const HEIGHT = window.innerHeight;
let time = 0;
const place = { top: 0, bottom: 0 };

const open = (isOn?: boolean) => {
  render(<Form {...(isOn === undefined ? {} : { isOn })} />);
  const field = screen.getByRole('textbox');
  vi.spyOn(field, 'getBoundingClientRect').mockImplementation(() => place as DOMRect);
  act(() => field.focus());
  return vi.spyOn(Element.prototype, 'scrollIntoView').mockImplementation(() => undefined);
};
const resizeTo = (height: number) => {
  window.innerHeight = height;
  fireEvent(window, new Event('resize'));
};

// The page grows: what watches the height of the body runs
const watched = new Map<Element, () => void>();
const pageGrows = () => watched.get(document.body)?.();
const RealObserver = globalThis.ResizeObserver;

beforeEach(() => {
  globalThis.ResizeObserver = class {
    constructor(private readonly run: () => void) {}
    observe(element: Element) {
      watched.set(element, this.run);
    }
    unobserve(element: Element) {
      watched.delete(element);
    }
    disconnect() {
      watched.clear();
    }
  } as unknown as typeof ResizeObserver;
  stubPointer('coarse');
  window.innerHeight = 740;
  time = 1000;
  vi.spyOn(performance, 'now').mockImplementation(() => time);
  Object.assign(place, { top: 600, bottom: 660 });
});

afterEach(() => {
  globalThis.ResizeObserver = RealObserver;
  watched.clear();
  window.innerHeight = HEIGHT;
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

it('leaves the place of a person who scrolled a dialog away from the field, and not for a list beside it or the field itself', () => {
  const shown = open();
  place.top = 900;
  place.bottom = 960;
  fireEvent.scroll(screen.getByTestId('list'));
  fireEvent.scroll(screen.getByRole('textbox'));
  resizeTo(400);
  expect(shown.mock.contexts).toEqual([screen.getByTestId('form')]);

  shown.mockClear();
  time += 600;
  fireEvent.scroll(screen.getByTestId('dialog'));
  resizeTo(200);
  expect(shown).not.toHaveBeenCalled();
});

it('follows the part of the window that a person sees, where the keyboard goes over the page, and not a zoom with two fingers', () => {
  const seen = Object.assign(new EventTarget(), { height: 740, scale: 1 });
  vi.stubGlobal('visualViewport', seen);
  const shown = open();
  Object.assign(seen, { height: 370, scale: 2 });
  seen.dispatchEvent(new Event('resize'));
  expect(shown).not.toHaveBeenCalled();

  Object.assign(seen, { height: 400, scale: 1 });
  seen.dispatchEvent(new Event('resize'));
  expect(shown.mock.contexts).toEqual([screen.getByTestId('form')]);
});

it('brings the field and its buttons back when a comment of another person arrives above it, not for a person who is somewhere else', () => {
  const shown = open();
  const form = screen.getByTestId('form');
  pageGrows();
  expect(shown.mock.contexts).toEqual([form]);
  // No room for the buttons too
  vi.spyOn(form, 'offsetHeight', 'get').mockReturnValue(741);
  pageGrows();
  expect(shown.mock.contexts).toEqual([form, screen.getByRole('textbox')]);

  shown.mockClear();
  // The person reads something above
  Object.assign(place, { top: 900, bottom: 960 });
  fireEvent.scroll(window);
  pageGrows();
  expect(shown).not.toHaveBeenCalled();

  Object.assign(place, { top: 600, bottom: 660 });
  fireEvent.scroll(window);
  act(() => screen.getByRole('textbox').blur());
  pageGrows();
  expect(shown).not.toHaveBeenCalled();
});

it('leaves a high window of a mouse as it is when the page grows', () => {
  stubPointer('fine');
  const shown = open();
  pageGrows();
  expect(shown).not.toHaveBeenCalled();
});

it('listens to that part as long as the field is there', () => {
  const seen = Object.assign(new EventTarget(), { height: 740, scale: 1 });
  const [add, remove] = [vi.spyOn(seen, 'addEventListener'), vi.spyOn(seen, 'removeEventListener')];
  vi.stubGlobal('visualViewport', seen);
  render(<Form />).unmount();
  expect(add).toHaveBeenCalledOnce();
  expect(remove.mock.calls).toEqual(add.mock.calls);
  // Nor the height of the page
  expect(watched.size).toBe(0);
});

it('does nothing for a field that does not ask for it', () => {
  const shown = open(false);
  resizeTo(400);
  expect(shown).not.toHaveBeenCalled();
});

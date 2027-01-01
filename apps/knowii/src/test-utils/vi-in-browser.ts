/*
 * What the false room (false-room-api.ts) and the false live connection (fake-echo.ts) need of Vitest, for a page in a browser.
 * tools/test/large-text.mjs puts it in the place of `vitest`
 */
export const vi = {
  // It counts no calls: no case asks for them
  fn: <Args extends unknown[], Result>(does: (...args: Args) => Result) =>
    Object.assign((...args: Args) => does(...args), { mockClear: () => undefined }),
  spyOn: (on: Record<string, unknown>, name: string) => ({
    mockImplementation: (does: unknown) => {
      on[name] = does;
    },
  }),
};

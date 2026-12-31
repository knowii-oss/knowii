/*
 * What the false room (false-room-api.ts) needs of Vitest, for a page in a browser. tools/test/large-text.mjs puts it in the place of
 * `vitest`
 */
export const vi = {
  spyOn: (on: Record<string, unknown>, name: string) => ({
    mockImplementation: (does: unknown) => {
      on[name] = does;
    },
  }),
};

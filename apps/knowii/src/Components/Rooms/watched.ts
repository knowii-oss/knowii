/**
 * One value that components read with useSyncExternalStore, outside of React. The value is the same object until something changed
 */
export class Watched<S extends object> {
  readonly #listeners = new Set<() => void>();
  #value: S;

  constructor(value: S) {
    this.#value = value;
  }

  readonly getState = (): S => this.#value;

  readonly subscribe = (listener: () => void): (() => void) => {
    this.#listeners.add(listener);
    return () => {
      this.#listeners.delete(listener);
    };
  };

  protected set(change: Partial<S>): void {
    const isSame = (Object.keys(change) as (keyof S)[]).every((key) => Object.is(change[key], this.#value[key]));
    if (isSame) {
      return;
    }
    this.#value = { ...this.#value, ...change };
    [...this.#listeners].forEach((listener) => listener());
  }
}

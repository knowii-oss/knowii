// The press of a button comes just after the finger is up
const PRESS_MS = 50;
const UPS = ['pointerup', 'pointercancel', 'contextmenu'] as const;

/**
 * Nothing moves under a finger that is down: a new message would put the button of another one there (#1935)
 */
export class Finger {
  #isDown = false;
  #waiting: (() => void)[] = [];

  readonly down = ({ button }: { button: number }): void => {
    // Only the press that uses a button. Some browsers do not say when the press that opened their own menu is over
    if (button === 0 && !this.#isDown) {
      this.#isDown = true;
      UPS.forEach((name) => window.addEventListener(name, this.#up));
    }
  };

  readonly whenUp = (): Promise<void> => new Promise((goOn) => (this.#isDown ? this.#waiting.push(goOn) : goOn()));

  readonly #up = (): void => {
    UPS.forEach((name) => window.removeEventListener(name, this.#up));
    setTimeout(() => {
      this.#isDown = false;
      this.#waiting.splice(0).forEach((goOn) => goOn());
    }, PRESS_MS);
  };
}

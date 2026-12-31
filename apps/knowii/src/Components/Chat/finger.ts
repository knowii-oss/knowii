// The press of a button comes just after the finger is up
const PRESS_MS = 50;

/**
 * Nothing moves under a finger that is down: a new message would put the button of another one there (#1935)
 */
export class Finger {
  #isDown = false;
  #waiting: (() => void)[] = [];

  readonly down = (): void => {
    if (!this.#isDown) {
      this.#isDown = true;
      window.addEventListener('pointerup', this.#up);
      window.addEventListener('pointercancel', this.#up);
    }
  };

  readonly whenUp = (): Promise<void> => new Promise((goOn) => (this.#isDown ? this.#waiting.push(goOn) : goOn()));

  readonly #up = (): void => {
    window.removeEventListener('pointerup', this.#up);
    window.removeEventListener('pointercancel', this.#up);
    setTimeout(() => {
      this.#isDown = false;
      this.#waiting.splice(0).forEach((goOn) => goOn());
    }, PRESS_MS);
  };
}

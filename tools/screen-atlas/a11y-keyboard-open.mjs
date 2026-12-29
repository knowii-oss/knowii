// With the keyboard of a phone open, a person sees what they write and the button that sends it (#1581): the end of the text and the
// button are in the window, with the tools, the help and the names open. A keyboard makes the window lower: that is what this script
// does. It sends nothing. By hand, before the merge of a change of a writing field; it ends with an error when something is outside.
import path from 'node:path';
import { goto, ignore, launch, newContext, OUT, signIn } from './a11y-lib.mjs';

const SIZES = [
  { closed: [360, 740], open: [360, 400] },
  { closed: [320, 568], open: [320, 300] },
  { closed: [360, 740], open: [640, 400] },
  // The smallest window: a post has no room there
  { closed: [320, 568], open: [320, 200], not: ['post'] },
];
const G = '/community/atlas-garden/space';
const FORMS = {
  comment: { address: `${G}/garden-talk/post/my-tomatoes-have-yellow-leaves`, send: 'Comment' },
  post: { address: `${G}/garden-talk`, opens: /New post/, send: 'Publish' },
  chat: { address: `${G}/lounge`, send: 'Send' },
};
const LINES = Array.from({ length: 14 }, (_, line) => `Line ${line + 1} of what I saw on the balcony this week.`).join('\n');

/** What a person sees of an element: its top and its bottom are in the window, and nothing is over them */
const isShown = (locator) =>
  locator.evaluate((element) => {
    const { top, bottom, left, width } = element.getBoundingClientRect();
    const isOnTop = (y) => {
      const seen = document.elementFromPoint(left + width / 2, y);
      return seen !== null && (element.contains(seen) || (element.disabled && seen.contains(element)));
    };
    return top > -1 && bottom < innerHeight + 1 && isOnTop(top + 4) && isOnTop(bottom - 4);
  });
/** The last line of the text: the field can be higher than the window */
const isEndShown = (locator) =>
  locator.evaluate((field) => {
    const { bottom, left } = field.getBoundingClientRect();
    return bottom < innerHeight + 1 && document.elementFromPoint(left + 20, bottom - 12) === field;
  });

let outside = 0;
const browser = await launch();
// One sign-in for all: the server refuses many of them in a minute
const first = await newContext(browser);
await signIn(await first.newPage(), 'member');
const cookies = await first.cookies();
await first.close();
const walk = async (name, { closed, open }) => {
  const { address, opens, send } = FORMS[name];
  const context = await newContext(browser, { width: closed[0], height: closed[1], touch: true });
  await context.addCookies(cookies);
  const page = await context.newPage();
  await goto(page, address);
  if (opens) {
    await page.getByRole('button', { name: opens }).first().tap();
    await page.getByRole('dialog').waitFor({ state: 'attached' });
  }
  const place = opens ? page.getByRole('dialog') : page;
  const field = place.locator('textarea').last();
  const button = place.getByRole('button', { name: send, exact: true }).last();
  await field.tap();
  // `only`: what a person asked for, in a window that has no room for the text beside it
  const look = async (what, only) => {
    // A field moves until 400 ms after its tools
    await page.waitForTimeout(700);
    const found = {
      text: await isEndShown(field),
      button: await isShown(button),
      focus: await field.evaluate((element) => element === document.activeElement),
    };
    const isRight = only ? await isShown(only) : found.text && found.button && found.focus;
    outside += isRight ? 0 : 1;
    console.log(`${isRight ? 'ok     ' : 'OUTSIDE'} ${name} ${open.join(' x ')} ${what}${isRight ? '' : ` ${JSON.stringify(found)}`}`);
    await page.screenshot({ path: path.join(OUT, `keyboard-open-${name}-${open.join('x')}-${what}.png`) });
  };

  await page.setViewportSize({ width: open[0], height: open[1] });
  await look('empty');
  await field.pressSequentially('Mine get two hours of sun.');
  await look('text');
  await place.getByRole('button', { name: 'Formatting and preview' }).tap();
  await look('tools');
  const help = place.getByRole('button', { name: 'Formatting help' });
  await help.scrollIntoViewIfNeeded();
  await help.tap();
  await look('help', name === 'comment' && open[1] < 300 ? help : undefined);
  await page.keyboard.press('Escape');
  await page.keyboard.press('Escape');
  await field.fill(LINES);
  await look('long');
  // The names cover the button: the chosen one is what a person looks at
  const chosen = place.locator('[role=option][aria-selected=true]');
  for (const letter of ['a', 'e', 'm', 'o']) {
    if (!(await chosen.isVisible())) {
      await field.fill(`${LINES}\n@${letter}`);
      await chosen.waitFor({ timeout: 2000 }).catch(ignore);
    }
  }
  await page.waitForTimeout(300);
  const isRight = (await chosen.isVisible()) && (await isShown(chosen));
  outside += isRight ? 0 : 1;
  console.log(`${isRight ? 'ok     ' : 'OUTSIDE'} ${name} ${open.join(' x ')} names`);
  await context.close();
};
for (const size of SIZES) {
  await Promise.all(
    Object.keys(FORMS)
      .filter((name) => !size.not?.includes(name))
      .map((name) => walk(name, size)),
  );
}
await browser.close();
console.log(outside === 0 ? 'Everything is in the window.' : `${outside} outside the window.`);
process.exitCode = outside === 0 ? 0 : 1;

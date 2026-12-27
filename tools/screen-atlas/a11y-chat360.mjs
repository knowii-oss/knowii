// The edit of a chat message at 360 and 320 px: the height of the message log, the message in edit in it, and the form in view
import path from 'node:path';
import { launch, newContext, signIn, goto, OUT } from './a11y-lib.mjs';

const browser = await launch();
for (const [width, height] of [
  [360, 800],
  [320, 640],
  [1280, 720],
]) {
  const context = await newContext(browser, { width, height, reducedMotion: 'reduce' });
  const page = await context.newPage();
  await signIn(page, 'member');
  await goto(page, '/community/atlas-garden/space/lounge');
  await page.locator('role=button[name="More actions for the message by Marc Member"]').first().click();
  await page.locator('role=menuitem[name="Edit"]').click();
  await page.waitForTimeout(800);
  const m = await page.evaluate(() => {
    const log = document.querySelector('[role=log]');
    const ta = document.activeElement;
    const lr = log.getBoundingClientRect();
    const tr = ta.getBoundingClientRect();
    // The form is in the place of the message field: the message that it edits says "Editing"
    const item = [...log.querySelectorAll('article')].find((article) => article.textContent.includes('Editing'));
    const ir = item.getBoundingClientRect();
    const sec = log.closest('section').getBoundingClientRect();
    return {
      section: [Math.round(sec.top), Math.round(sec.height)],
      log: [Math.round(lr.top), Math.round(lr.height), 'scrollH', log.scrollHeight],
      editItem: [Math.round(ir.top), Math.round(ir.height)],
      textarea: [Math.round(tr.top), Math.round(tr.height), 'scrollH', ta.scrollHeight],
      textareaVisible: Math.round(Math.min(tr.bottom, innerHeight) - Math.max(tr.top, 0)),
      itemVisibleInLog: Math.round(Math.min(ir.bottom, lr.bottom) - Math.max(ir.top, lr.top)),
      docScroll: [document.documentElement.scrollWidth, document.documentElement.scrollHeight],
    };
  });
  console.log(width, JSON.stringify(m));
  await page.screenshot({ path: path.join(OUT, `chat-edit-${width}.png`) });
  await context.close();
}
await browser.close();

/* Two-step disconnect gate: the first click must NOT call the AJAX action.
   The word disables/enables the button; we never press the final button, so
   nothing is disconnected. node ui1-disconnect.js */
const { chromium } = require('playwright-core');
const BASE = 'http://localhost:8080';

(async () => {
  const b = await chromium.launch({ executablePath: 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe', headless: true });
  const ctx = await b.newContext({ viewport: { width: 1440, height: 900 }, locale: 'fa-IR' });
  const p = await ctx.newPage();
  const posts = [];
  const errs = [];
  p.on('request', (r) => { if (r.url().includes('admin-ajax.php') && r.method() === 'POST') posts.push((r.postData() || '').slice(0, 120)); });
  p.on('pageerror', (e) => errs.push('PAGEERROR: ' + String(e).slice(0, 160)));

  await p.goto(BASE + '/wp-login.php', { waitUntil: 'domcontentloaded' });
  await p.fill('#user_login', 'admin');
  await p.fill('#user_pass', 'admin');
  await Promise.all([p.waitForNavigation({ waitUntil: 'domcontentloaded' }), p.click('#wp-submit')]);
  await p.goto(BASE + '/wp-admin/admin.php?page=uniom-connect&tab=settings', { waitUntil: 'load' });
  await p.waitForTimeout(2500);

  const before = await p.evaluate(() => ({
    dialogHidden: document.querySelector('#uniom-disconnect-dialog').hidden,
    scrimHidden: document.querySelector('#uniom-disconnect-scrim').hidden,
    goDisabled: document.querySelector('#uniom-disconnect-go').disabled,
    word: document.querySelector('#uniom-disconnect').getAttribute('data-confirm-word'),
  }));

  await p.click('#uniom-disconnect');
  await p.waitForTimeout(400);
  const opened = await p.evaluate(() => ({
    dialogHidden: document.querySelector('#uniom-disconnect-dialog').hidden,
    scrimHidden: document.querySelector('#uniom-disconnect-scrim').hidden,
    goDisabled: document.querySelector('#uniom-disconnect-go').disabled,
    active: document.activeElement && document.activeElement.id,
  }));
  await p.screenshot({ path: 'C:\\Users\\systemsho\\Documents\\Uniom\\WordPress Plugin\\uniom-connect-wordpress\\ui-experiments\\real-ui\\_danger-open.png' });

  await p.fill('#uniom-disconnect-word', 'wrong');
  const afterWrong = await p.$eval('#uniom-disconnect-go', (n) => n.disabled);
  await p.fill('#uniom-disconnect-word', 'قطع');
  const afterWord = await p.$eval('#uniom-disconnect-go', (n) => n.disabled);

  // Esc closes without disconnecting.
  await p.keyboard.press('Escape');
  await p.waitForTimeout(200);
  const afterEsc = await p.evaluate(() => document.querySelector('#uniom-disconnect-dialog').hidden);

  // Second open + scrim click closes.
  await p.click('#uniom-disconnect');
  await p.waitForTimeout(200);
  await p.click('#uniom-disconnect-scrim', { position: { x: 5, y: 5 } });
  await p.waitForTimeout(200);
  const afterScrim = await p.evaluate(() => document.querySelector('#uniom-disconnect-dialog').hidden);

  console.log(JSON.stringify({
    before, opened, afterWrongDisabled: afterWrong, afterWordDisabled: afterWord, afterEsc, afterScrim,
    ajaxDuringTest: posts.length, posts, errs,
  }, null, 2));
  await b.close();
})();
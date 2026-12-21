/* Sender-chip "make default" round trip: promote another account, then put the
   original default back. node ui1-default.js <id-to-try> <id-to-restore> */
const { chromium } = require('playwright-core');
const BASE = 'http://localhost:8080';
const tryId = process.argv[2] || '4130';
const restoreId = process.argv[3] || '3545';

(async () => {
  const b = await chromium.launch({ executablePath: 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe', headless: true });
  const ctx = await b.newContext({ viewport: { width: 1440, height: 900 }, locale: 'fa-IR' });
  const p = await ctx.newPage();
  const errs = [];
  p.on('pageerror', (e) => errs.push('PAGEERROR: ' + String(e).slice(0, 160)));
  p.on('console', (m) => { if (m.type() === 'error' && !/Failed to load resource/.test(m.text())) errs.push(m.text().slice(0, 160)); });
  p.on('dialog', async (d) => { errs.push('DIALOG: ' + d.message().slice(0, 160)); await d.dismiss(); });

  await p.goto(BASE + '/wp-login.php', { waitUntil: 'domcontentloaded' });
  await p.fill('#user_login', 'admin');
  await p.fill('#user_pass', 'admin');
  await Promise.all([p.waitForNavigation({ waitUntil: 'domcontentloaded' }), p.click('#wp-submit')]);

  const chipName = async () => p.$eval('#uniom-sender .uniom-sender-name', (n) => n.textContent.trim());
  const chipState = async () => p.$eval('#uniom-sender .uniom-sender-state', (n) => n.textContent.trim() + '/' + n.getAttribute('data-health'));

  await p.goto(BASE + '/wp-admin/admin.php?page=uniom-connect&tab=overview', { waitUntil: 'load' });
  await p.waitForTimeout(2000);
  const before = { name: await chipName(), state: await chipState() };

  await p.click('#uniom-sender');
  await p.click(`[data-uniom-default="${tryId}"]`);
  await p.waitForTimeout(6000); // the action hits the Uniom API, then reloads
  const afterSwitch = { url: p.url(), name: await chipName(), state: await chipState() };

  await p.click('#uniom-sender');
  await p.click(`[data-uniom-default="${restoreId}"]`);
  await p.waitForTimeout(6000);
  const restored = { url: p.url(), name: await chipName(), state: await chipState() };

  console.log(JSON.stringify({ before, afterSwitch, restored, errs }, null, 2));
  await b.close();
})();
/* Proves the gated click reaches the existing handler, with the request
   aborted before it leaves the browser (no disconnect can happen).
   node ui1-disconnect-forward.js */
const { chromium } = require('playwright-core');
const BASE = 'http://localhost:8080';

(async () => {
  const b = await chromium.launch({ executablePath: 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe', headless: true });
  const ctx = await b.newContext({ viewport: { width: 1440, height: 900 }, locale: 'fa-IR' });
  const p = await ctx.newPage();

  const seen = [];
  let blocked = 0;
  await p.route('**/admin-ajax.php', async (route) => {
    const body = route.request().postData() || '';
    if (body.includes('action=unium_disconnect')) {
      blocked++;
      seen.push('BLOCKED unium_disconnect');
      return route.abort();   // never reaches the server
    }
    return route.continue();
  });
  p.on('dialog', async (d) => { seen.push('native confirm shown: ' + d.message().slice(0, 60)); await d.dismiss(); });

  await p.goto(BASE + '/wp-login.php', { waitUntil: 'domcontentloaded' });
  await p.fill('#user_login', 'admin');
  await p.fill('#user_pass', 'admin');
  await Promise.all([p.waitForNavigation({ waitUntil: 'domcontentloaded' }), p.click('#wp-submit')]);
  await p.goto(BASE + '/wp-admin/admin.php?page=uniom-connect&tab=settings', { waitUntil: 'load' });
  await p.waitForTimeout(2000);

  await p.click('#uniom-disconnect');
  await p.fill('#uniom-disconnect-word', 'قطع');
  await p.click('#uniom-disconnect-go');
  await p.waitForTimeout(1500);

  console.log(JSON.stringify({
    blocked,
    seen,
    stillOnSettings: p.url().includes('tab=settings'),
    dialogClosed: await p.$eval('#uniom-disconnect-dialog', (n) => n.hidden),
    connectedStill: await p.evaluate(() => !!document.querySelector('#uniom-sender')),
  }, null, 2));
  await b.close();
})();
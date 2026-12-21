/* Settings save round-trip: append one quick-reply line, hit Save settings,
   verify the AJAX answer, then put the original text back and save again.
   node ui1-save.js "<original>"   (original passed as a single string) */
const { chromium } = require('playwright-core');
const BASE = 'http://localhost:8080';
const original = process.argv[2] || '';

(async () => {
  const b = await chromium.launch({ executablePath: 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe', headless: true });
  const ctx = await b.newContext({ viewport: { width: 1440, height: 900 }, locale: 'fa-IR' });
  const p = await ctx.newPage();
  const posts = [];
  const errs = [];
  p.on('request', (r) => {
    if (r.url().includes('admin-ajax.php') && r.method() === 'POST') posts.push((r.postData() || '').slice(0, 60));
  });
  p.on('pageerror', (e) => errs.push('PAGEERROR: ' + String(e).slice(0, 160)));
  p.on('dialog', async (d) => { await d.dismiss(); });

  await p.goto(BASE + '/wp-login.php', { waitUntil: 'domcontentloaded' });
  await p.fill('#user_login', 'admin');
  await p.fill('#user_pass', 'admin');
  await Promise.all([p.waitForNavigation({ waitUntil: 'domcontentloaded' }), p.click('#wp-submit')]);
  await p.goto(BASE + '/wp-admin/admin.php?page=uniom-connect&tab=settings', { waitUntil: 'load' });
  await p.waitForTimeout(2000);

  const readValue = () => p.$eval('#uniom-quick-replies', (n) => n.value);
  const initial = await readValue();
  const marker = '\nUI1 probe line';

  await p.fill('#uniom-quick-replies', initial + marker);
  await p.click('#uniom-save-advanced');
  await p.waitForTimeout(2500);
  const statusAfterSave = await p.$eval('.uniom-actions .uniom-save-status', (n) => n.textContent.trim());

  await p.fill('#uniom-quick-replies', initial);
  await p.click('#uniom-save-advanced');
  await p.waitForTimeout(2500);
  const statusAfterRestore = await p.$eval('.uniom-actions .uniom-save-status', (n) => n.textContent.trim());

  console.log(JSON.stringify({
    initialLength: initial.length,
    statusAfterSave,
    statusAfterRestore,
    restoredEqualsOriginal: (await readValue()) === initial,
    posts,
    errs,
  }, null, 2));
  await b.close();
})();
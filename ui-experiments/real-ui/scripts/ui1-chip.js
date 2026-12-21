/* Sender-chip + anchor behaviour probe. node ui1-chip.js */
const { chromium } = require('playwright-core');
const BASE = 'http://localhost:8080';

(async () => {
  const b = await chromium.launch({ executablePath: 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe', headless: true });
  const ctx = await b.newContext({ viewport: { width: 1440, height: 900 }, locale: 'fa-IR' });
  const p = await ctx.newPage();
  const errs = [];
  p.on('console', (m) => { if (m.type() === 'error') errs.push(m.text().slice(0, 120)); });
  p.on('pageerror', (e) => errs.push('PAGEERROR: ' + String(e).slice(0, 160)));

  await p.goto(BASE + '/wp-login.php', { waitUntil: 'domcontentloaded' });
  await p.fill('#user_login', 'admin');
  await p.fill('#user_pass', 'admin');
  await Promise.all([p.waitForNavigation({ waitUntil: 'domcontentloaded' }), p.click('#wp-submit')]);

  const out = {};
  await p.goto(BASE + '/wp-admin/admin.php?page=uniom-connect&tab=overview', { waitUntil: 'load' });
  await p.waitForTimeout(2500);

  out.chip = await p.$eval('#uniom-sender', (n) => ({
    name: n.querySelector('.uniom-sender-name').textContent.trim(),
    handle: n.querySelector('.uniom-sender-handle').textContent.trim(),
    state: n.querySelector('.uniom-sender-state').textContent.trim(),
    health: n.querySelector('.uniom-sender-state').getAttribute('data-health'),
    expanded: n.getAttribute('aria-expanded'),
    tag: n.tagName,
  }));

  // click to open
  await p.click('#uniom-sender');
  await p.waitForTimeout(200);
  out.afterClick = await p.evaluate(() => ({
    expanded: document.querySelector('#uniom-sender').getAttribute('aria-expanded'),
    hidden: document.querySelector('#uniom-sender-pop').hidden,
    rows: Array.from(document.querySelectorAll('#uniom-sender-pop .uniom-pop-row')).map((r) => r.textContent.replace(/\s+/g, ' ').trim()),
  }));
  await p.screenshot({ path: 'C:\\Users\\systemsho\\Documents\\Uniom\\WordPress Plugin\\uniom-connect-wordpress\\ui-experiments\\real-ui\\_chip-open.png' });

  // Esc closes
  await p.keyboard.press('Escape');
  await p.waitForTimeout(150);
  out.afterEsc = await p.evaluate(() => document.querySelector('#uniom-sender').getAttribute('aria-expanded'));

  // keyboard open (Enter on the focused button) then outside click
  await p.focus('#uniom-sender');
  await p.keyboard.press('Enter');
  await p.waitForTimeout(150);
  out.afterEnter = await p.evaluate(() => document.querySelector('#uniom-sender').getAttribute('aria-expanded'));
  await p.mouse.click(20, 700);
  await p.waitForTimeout(150);
  out.afterOutside = await p.evaluate(() => document.querySelector('#uniom-sender').getAttribute('aria-expanded'));

  // tab order reaches the chip
  out.ariaControls = await p.evaluate(() => document.querySelector('#uniom-sender').getAttribute('aria-controls'));

  // anchor redirect
  await p.goto(BASE + '/wp-admin/admin.php?page=uniom-connect&tab=accounts', { waitUntil: 'load' });
  await p.waitForTimeout(2500);
  out.anchor = await p.evaluate(() => {
    const el = document.getElementById('uniom-accounts');
    const r = el ? el.getBoundingClientRect() : null;
    return {
      url: location.href,
      hash: location.hash,
      hasCard: !!el,
      top: r ? Math.round(r.top) : null,
      inViewport: r ? r.top > -50 && r.top < window.innerHeight : null,
    };
  });
  await p.screenshot({ path: 'C:\\Users\\systemsho\\Documents\\Uniom\\WordPress Plugin\\uniom-connect-wordpress\\ui-experiments\\real-ui\\_anchor-accounts.png' });

  out.errors = errs;
  console.log(JSON.stringify(out, null, 2));
  await b.close();
})();
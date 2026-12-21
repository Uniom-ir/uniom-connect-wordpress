/* Accounts manager inside Settings: cards render, add-account panel opens from
   the popover deep link, platform list loads. node ui1-accounts.js */
const { chromium } = require('playwright-core');
const BASE = 'http://localhost:8080';

(async () => {
  const b = await chromium.launch({ executablePath: 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe', headless: true });
  const ctx = await b.newContext({ viewport: { width: 1440, height: 900 }, locale: 'fa-IR' });
  const p = await ctx.newPage();
  const errs = [];
  p.on('pageerror', (e) => errs.push('PAGEERROR: ' + String(e).slice(0, 160)));
  p.on('dialog', async (d) => { await d.dismiss(); });

  await p.goto(BASE + '/wp-login.php', { waitUntil: 'domcontentloaded' });
  await p.fill('#user_login', 'admin');
  await p.fill('#user_pass', 'admin');
  await Promise.all([p.waitForNavigation({ waitUntil: 'domcontentloaded' }), p.click('#wp-submit')]);

  await p.goto(BASE + '/wp-admin/admin.php?page=uniom-connect&tab=settings', { waitUntil: 'load' });
  await p.waitForTimeout(4000);

  const cards = await p.evaluate(() => Array.from(document.querySelectorAll('#uniom-credentials-list .uniom-credential')).map((c) => ({
    id: c.getAttribute('data-credential-id'),
    selected: c.classList.contains('is-selected'),
    actions: Array.from(c.querySelectorAll('button')).map((b) => b.textContent.trim() + (b.hasAttribute('data-cred-test') ? '[test]' : '') + (b.hasAttribute('data-cred-select') ? '[use-this]' : '') + (b.hasAttribute('data-cred-delete') ? '[unlink]' : '') + (b.hasAttribute('data-cred-enable') ? '[enable]' : '')),
  })));

  const addPanel = await p.evaluate(() => {
    const d = document.querySelector('#uniom-add-account');
    return { exists: !!d, openBefore: d ? d.open : null };
  });

  // Deep link from the sender popover: #uniom-add-account should open the panel.
  await p.goto(BASE + '/wp-admin/admin.php?page=uniom-connect&tab=settings#uniom-add-account', { waitUntil: 'load' });
  await p.waitForTimeout(4000);
  const afterHash = await p.evaluate(() => {
    const d = document.querySelector('#uniom-add-account');
    const sel = document.querySelector('#uniom-link-platform');
    return {
      open: d ? d.open : null,
      platforms: sel ? sel.options.length : 0,
      platformLabels: sel ? Array.from(sel.options).slice(0, 6).map((o) => o.textContent.trim()) : [],
      inViewport: d ? d.getBoundingClientRect().top < window.innerHeight : null,
    };
  });

  console.log(JSON.stringify({ cards, addPanel, afterHash, errs }, null, 2));
  await b.close();
})();
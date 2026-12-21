const { chromium } = require('playwright-core');
(async () => {
  const b = await chromium.launch({ executablePath: 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe', headless: true });
  const ctx = await b.newContext({ viewport: { width: 1440, height: 900 }, locale: 'fa-IR' });
  const p = await ctx.newPage();
  p.on('console', (m) => console.log('CONSOLE', m.type(), m.text().slice(0, 160)));
  p.on('pageerror', (e) => console.log('PAGEERROR', String(e).slice(0, 200)));
  await p.goto('http://localhost:8080/wp-login.php', { waitUntil: 'domcontentloaded' });
  await p.fill('#user_login', 'admin');
  await p.fill('#user_pass', 'admin');
  await Promise.all([p.waitForNavigation({ waitUntil: 'domcontentloaded' }), p.click('#wp-submit')]);
  await p.goto('http://localhost:8080/wp-admin/admin.php?page=uniom-connect&tab=settings#uniom-add-account', { waitUntil: 'load' });
  for (const t of [200, 1000, 3000]) {
    await p.waitForTimeout(t);
    const s = await p.evaluate(() => {
      const d = document.getElementById('uniom-add-account');
      return {
        hash: location.hash,
        tag: d ? d.tagName : null,
        open: d ? d.open : null,
        openAttr: d ? d.hasAttribute('open') : null,
        scrollY: Math.round(window.scrollY),
        scripts: Array.from(document.scripts).map((x) => x.src).filter((x) => x.includes('uniom')).map((x) => x.split('/').pop()),
      };
    });
    console.log(t, JSON.stringify(s));
  }
  await b.close();
})();
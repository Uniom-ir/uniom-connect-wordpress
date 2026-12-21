const { chromium } = require('playwright-core');
(async () => {
  const b = await chromium.launch({ executablePath: 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe', headless: true });
  const ctx = await b.newContext({ viewport: { width: 390, height: 844 }, locale: 'fa-IR' });
  const p = await ctx.newPage();
  await p.goto('http://localhost:8080/wp-login.php', { waitUntil: 'domcontentloaded' });
  await p.fill('#user_login', 'admin');
  await p.fill('#user_pass', 'admin');
  await Promise.all([p.waitForNavigation({ waitUntil: 'domcontentloaded' }), p.click('#wp-submit')]);
  await p.goto('http://localhost:8080/wp-admin/admin.php?page=uniom-connect&tab=settings', { waitUntil: 'load' });
  await p.waitForTimeout(3500);

  const out = await p.evaluate(() => {
    const nav = document.querySelector('.uniom-ui-section-nav');
    const links = Array.from(nav.querySelectorAll('a')).map((a) => {
      const r = a.getBoundingClientRect();
      return { text: a.textContent.trim(), x: Math.round(r.x), y: Math.round(r.y), w: Math.round(r.width), visible: r.width > 0 && r.height > 0 };
    });
    const clipped = [];
    document.querySelectorAll('#uniom-dir-accounts, #uniom-dir-accounts *').forEach((el) => {
      if (el.scrollWidth > el.clientWidth + 1 && getComputedStyle(el).overflowX !== 'auto') {
        clipped.push({ cls: el.className, sw: el.scrollWidth, cw: el.clientWidth, text: (el.textContent || '').trim().slice(0, 40) });
      }
    });
    const dirRow = document.querySelector('#uniom-dir-accounts li');
    const rowBox = dirRow ? dirRow.getBoundingClientRect() : null;
    const card = document.querySelector('#uniom-messages .uniom-ui-span');
    const cardBox = card ? card.getBoundingClientRect() : null;
    return {
      links,
      clipped: clipped.slice(0, 8),
      dirRow: rowBox ? { x: Math.round(rowBox.x), right: Math.round(rowBox.right), w: Math.round(rowBox.width) } : null,
      dirCard: cardBox ? { x: Math.round(cardBox.x), right: Math.round(cardBox.right), w: Math.round(cardBox.width) } : null,
      docWidth: document.documentElement.clientWidth,
    };
  });
  console.log(JSON.stringify(out, null, 2));
  await b.close();
})();
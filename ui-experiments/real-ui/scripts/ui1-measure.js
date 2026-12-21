const { chromium } = require('playwright-core');
(async () => {
  const b = await chromium.launch({ executablePath: 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe', headless: true });
  for (const w of [1440, 900, 390]) {
    const ctx = await b.newContext({ viewport: { width: w, height: 900 }, locale: 'fa-IR' });
    const p = await ctx.newPage();
    await p.goto('http://localhost:8080/wp-login.php', { waitUntil: 'domcontentloaded' });
    await p.fill('#user_login', 'admin');
    await p.fill('#user_pass', 'admin');
    await Promise.all([p.waitForNavigation({ waitUntil: 'domcontentloaded' }), p.click('#wp-submit')]);
    await p.goto('http://localhost:8080/wp-admin/admin.php?page=uniom-connect&tab=overview', { waitUntil: 'load' });
    await p.waitForTimeout(2500);
    const r = await p.evaluate(() => {
      const k = document.querySelector('.uniom-ui-kpis');
      const cards = Array.from(k.children).map((c) => Math.round(c.getBoundingClientRect().width));
      const cs = getComputedStyle(k).gridTemplateColumns;
      const chip = document.querySelector('.uniom-sender').getBoundingClientRect();
      const refresh = document.querySelector('#uniom-refresh-connection').getBoundingClientRect();
      const head = document.querySelector('.uniom-header-actions').getBoundingClientRect();
      const rowTd = document.querySelector('.uniom-ui-table-rows td');
      return {
        kpiCols: cs,
        cardWidths: cards,
        chip: { x: Math.round(chip.x), y: Math.round(chip.y), w: Math.round(chip.width) },
        refresh: { x: Math.round(refresh.x), y: Math.round(refresh.y), w: Math.round(refresh.width) },
        headActions: { x: Math.round(head.x), w: Math.round(head.width) },
        rowsStacked: rowTd ? getComputedStyle(rowTd).display : null,
        docScroll: document.documentElement.scrollWidth,
      };
    });
    console.log(w, JSON.stringify(r));
    await ctx.close();
  }
  await b.close();
})();
/* Dumps every id inside .uniom-wrap for each admin tab — the before/after
   inventory for REPORT-UI1.md.  node ui1-ids.js <outfile> <tab,tab,...> */
const { chromium } = require('playwright-core');
const fs = require('fs');

const CHROME = 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
const BASE = 'http://localhost:8080';
const out = process.argv[2];
const tabs = (process.argv[3] || 'overview,events,inbox,reports,settings').split(',');

(async () => {
  const b = await chromium.launch({ executablePath: CHROME, headless: true });
  const ctx = await b.newContext({ viewport: { width: 1440, height: 900 } });
  const p = await ctx.newPage();
  await p.goto(BASE + '/wp-login.php', { waitUntil: 'domcontentloaded' });
  await p.fill('#user_login', 'admin');
  await p.fill('#user_pass', 'admin');
  await Promise.all([p.waitForNavigation({ waitUntil: 'domcontentloaded' }), p.click('#wp-submit')]);

  const data = {};
  for (const tab of tabs) {
    await p.goto(`${BASE}/wp-admin/admin.php?page=uniom-connect&tab=${tab}`, { waitUntil: 'load' });
    await p.waitForTimeout(3500); // let the accounts list + AJAX cards paint
    data[tab] = await p.evaluate(() => {
      const wrap = document.querySelector('.uniom-wrap');
      const root = wrap || document.body;
      const ids = Array.from(root.querySelectorAll('[id]')).map((el) => el.id).filter(Boolean);
      const wrapIds = ids.filter((x) => /^uniom-/.test(x));
      const others = ids.filter((x) => !/^uniom-/.test(x));
      return {
        total: ids.length,
        uniom: Array.from(new Set(wrapIds)).sort(),
        other: Array.from(new Set(others)).sort(),
        activeTab: Array.from(document.querySelectorAll('.uniom-tabs .nav-tab-active')).map((x) => x.textContent.trim()),
      };
    });
  }
  fs.writeFileSync(out, JSON.stringify(data, null, 2));
  await b.close();
  Object.keys(data).forEach((k) => console.log(k, '->', data[k].total, 'ids (', data[k].uniom.length, 'uniom /', data[k].other.length, 'other )'));
})();
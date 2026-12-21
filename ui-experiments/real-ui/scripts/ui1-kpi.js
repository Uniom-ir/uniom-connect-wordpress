/* Compares the overview KPI strip with the Reports "24 hours" strip. */
const { chromium } = require('playwright-core');
const BASE = 'http://localhost:8080';

(async () => {
  const b = await chromium.launch({ executablePath: 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe', headless: true });
  const ctx = await b.newContext({ viewport: { width: 1440, height: 900 }, locale: 'fa-IR' });
  const p = await ctx.newPage();
  await p.goto(BASE + '/wp-login.php', { waitUntil: 'domcontentloaded' });
  await p.fill('#user_login', 'admin');
  await p.fill('#user_pass', 'admin');
  await Promise.all([p.waitForNavigation({ waitUntil: 'domcontentloaded' }), p.click('#wp-submit')]);

  await p.goto(BASE + '/wp-admin/admin.php?page=uniom-connect&tab=overview', { waitUntil: 'load' });
  await p.waitForTimeout(2500);
  const overview = await p.evaluate(() => {
    const cards = Array.from(document.querySelectorAll('.uniom-ui-kpi'));
    const out = {};
    cards.forEach((c) => { out[c.querySelector('.uniom-ui-kpi-label').textContent.trim()] = c.querySelector('.uniom-ui-kpi-value').textContent.trim(); });
    return {
      kpis: out,
      bannerTitle: document.querySelector('.uniom-ui-banner-title').textContent.trim(),
      bannerText: document.querySelector('.uniom-ui-banner-text').textContent.trim(),
      bannerState: document.querySelector('.uniom-ui-banner').getAttribute('data-h'),
      checklist: !!document.querySelector('.uniom-ui-chk'),
      chip: document.querySelector('.uniom-sender-state').textContent.trim(),
    };
  });

  await p.goto(BASE + '/wp-admin/admin.php?page=uniom-connect&tab=reports', { waitUntil: 'load' });
  await p.waitForTimeout(3500);
  const reports = await p.evaluate(() => {
    const strip = document.querySelector('#uniom-report-kpis');
    return strip ? strip.textContent.replace(/\s+/g, ' ').trim() : null;
  });

  console.log(JSON.stringify({ overview, reportsStrip: reports }, null, 2));
  await b.close();
})();
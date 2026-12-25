/* UI-3 verification: all 5 tabs render, restored dashboard ids/cards, screenshot.
   NODE_PATH=<rtlb node_modules> node ui3-verify.js */
const { chromium } = require('playwright-core');
const fs = require('fs');
const BASE = 'http://localhost:8080';
const CHROME = 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
const ROOT = 'C:\\Users\\systemsho\\Documents\\Uniom\\WordPress Plugin\\uniom-connect-wordpress\\ui-experiments\\real-ui';

(async () => {
  const b = await chromium.launch({ executablePath: CHROME, headless: true });
  const ctx = await b.newContext({ viewport: { width: 1440, height: 900 }, locale: 'fa-IR' });
  const p = await ctx.newPage();
  const consoleErrors = [];
  const pageErrors = [];
  const failedUrls = [];
  p.on('console', (m) => { if (m.type() === 'error') consoleErrors.push(m.text().slice(0, 160)); });
  p.on('pageerror', (e) => pageErrors.push(String(e).slice(0, 200)));
  p.on('requestfailed', (r) => failedUrls.push(r.url().slice(0, 100) + ' :: ' + (r.failure() ? r.failure().errorText : '')));
  p.on('response', (r) => { if (r.status() >= 400) failedUrls.push('HTTP ' + r.status() + ' ' + r.url().slice(0, 100)); });

  await p.goto(BASE + '/wp-login.php', { waitUntil: 'domcontentloaded' });
  await p.fill('#user_login', 'admin');
  await p.fill('#user_pass', 'admin');
  await Promise.all([p.waitForNavigation({ waitUntil: 'domcontentloaded' }), p.click('#wp-submit')]);

  const out = { tabs: {} };
  const tabs = ['overview', 'events', 'inbox', 'reports', 'settings'];
  for (const tab of tabs) {
    await p.goto(`${BASE}/wp-admin/admin.php?page=uniom-connect&tab=${tab}`, { waitUntil: 'load' });
    await p.waitForTimeout(2500);
    const errBefore = consoleErrors.length;
    const info = await p.evaluate(() => {
      const wrap = document.querySelector('.uniom-wrap');
      const ids = wrap ? Array.from(wrap.querySelectorAll('[id]')).map((e) => e.id).filter((x) => /^uniom-/.test(x)) : [];
      return {
        hasWrap: !!wrap,
        critical: /critical error|Fatal error/i.test(document.body.innerText),
        activeTab: Array.from(document.querySelectorAll('.uniom-tabs .nav-tab-active')).map((x) => x.textContent.trim()),
        tabLabels: Array.from(document.querySelectorAll('.uniom-tabs .nav-tab')).map((x) => x.textContent.trim()),
        uniomIds: Array.from(new Set(ids)).sort(),
        chip: !!document.querySelector('.uniom-sender-chip, .uniom-chip, .uniom-sender-state'),
        h2: Array.from(document.querySelectorAll('.uniom-content h2')).map((x) => x.textContent.trim()),
        hasKpi: !!document.querySelector('.uniom-ui-kpi'),
        hasBanner: !!document.querySelector('.uniom-ui-banner'),
        hasGrid: !!document.querySelector('.uniom-content .uniom-grid'),
        overflowX: document.documentElement.scrollWidth - document.documentElement.clientWidth,
      };
    });
    info.consoleErrorsDuring = consoleErrors.slice(errBefore);
    out.tabs[tab] = info;
    if (tab === 'overview') {
      await p.screenshot({ path: ROOT + '\\fa\\dashboard__1440.png', fullPage: false });
    }
  }

  // Legacy alias dashboard -> overview.
  await p.goto(`${BASE}/wp-admin/admin.php?page=uniom-connect&tab=dashboard`, { waitUntil: 'load' });
  await p.waitForTimeout(1200);
  out.dashboardAlias = { url: p.url(), activeTab: await p.$$eval('.uniom-tabs .nav-tab-active', (els) => els.map((e) => e.textContent.trim())) };

  out.expectedOldIds = ['uniom-connection-body', 'uniom-kv-identity', 'uniom-kv-platform', 'uniom-refresh-connection', 'uniom-test-chat', 'uniom-test-result', 'uniom-test-send', 'uniom-usage-card'];
  out.dashboardMissingOldIds = out.expectedOldIds.filter((x) => out.tabs.overview.uniomIds.indexOf(x) === -1);
  out.consoleErrors = consoleErrors;
  out.pageErrors = pageErrors;
  out.failedUrls = failedUrls;
  fs.writeFileSync(ROOT + '\\scripts\\ui3-run.json', JSON.stringify(out, null, 2));
  console.log(JSON.stringify(out, null, 2));
  await b.close();
})();

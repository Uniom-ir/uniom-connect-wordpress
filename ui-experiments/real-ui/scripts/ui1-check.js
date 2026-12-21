/* UI-1 verification probe: renders every tab, reports console errors,
   PHP-error markers and horizontal overflow. Usage:
   node ui1-check.js [fa|en] [label]  */
const { chromium } = require('playwright-core');
const path = require('path');
const fs = require('fs');

const CHROME = 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
const BASE = 'http://localhost:8080';
const USER = { login: 'admin', pass: 'admin' };
const REPO = 'C:\\Users\\systemsho\\Documents\\Uniom\\WordPress Plugin\\uniom-connect-wordpress';
const locale = process.argv[2] === 'en' ? 'en-US' : 'fa-IR';
const label = process.argv[3] || (process.argv[2] === 'en' ? 'en' : 'fa');
const OUT = path.join(REPO, 'ui-experiments', 'real-ui', label);

const TABS = ['overview', 'events', 'inbox', 'reports', 'settings'];
const WIDTHS = [{ w: 1440, h: 900, tag: '1440' }, { w: 390, h: 844, tag: '390' }];

async function login(browser) {
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale });
  const page = await ctx.newPage();
  await page.goto(BASE + '/wp-login.php', { waitUntil: 'domcontentloaded' });
  await page.fill('#user_login', USER.login);
  await page.fill('#user_pass', USER.pass);
  await Promise.all([page.waitForNavigation({ waitUntil: 'domcontentloaded' }), page.click('#wp-submit')]);
  const cookies = await ctx.cookies();
  await ctx.close();
  return cookies;
}

(async () => {
  fs.mkdirSync(OUT, { recursive: true });
  const browser = await chromium.launch({ executablePath: CHROME, headless: true });
  const cookies = await login(browser);
  const report = { locale: label, generated: new Date().toISOString(), results: [] };

  for (const w of WIDTHS) {
    const ctx = await browser.newContext({ viewport: { width: w.w, height: w.h }, locale, deviceScaleFactor: 1 });
    await ctx.addCookies(cookies);
    const page = await ctx.newPage();
    let errors = [];
    page.on('console', (m) => { if (m.type() === 'error') errors.push(m.text().slice(0, 200)); });
    page.on('pageerror', (e) => errors.push('PAGEERROR: ' + String(e).slice(0, 200)));

    for (const tab of TABS) {
      const url = `${BASE}/wp-admin/admin.php?page=uniom-connect&tab=${tab}`;
      let row = { tab, width: w.w, url };
      try {
        const resp = await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 45000 });
        row.status = resp ? resp.status() : null;
        row.finalUrl = page.url();
      } catch (e) {
        row.error = 'nav: ' + e.message.slice(0, 140);
        report.results.push(row);
        continue;
      }
      await page.waitForTimeout(tab === 'inbox' ? 5000 : 2800);
      row.notices = await page.$$eval('.notice-error, .notice-warning.php-error, .error', (n) =>
        n.map((x) => x.textContent.trim().slice(0, 120)).filter((t) => /PHP|Fatal|Warning|Notice|Deprecated/i.test(t))
      ).catch(() => []);
      row.overflow = await page.evaluate(() => {
        const de = document.documentElement;
        const over = de.scrollWidth - de.clientWidth;
        const wide = [];
        document.querySelectorAll('.uniom-wrap *').forEach((el) => {
          const r = el.getBoundingClientRect();
          if (r.width > 0 && (r.right > de.clientWidth + 1 || r.left < -1) && getComputedStyle(el).position !== 'fixed') {
            wide.push(el.className && typeof el.className === 'string' ? el.className.slice(0, 60) : el.tagName);
          }
        });
        return { overflowPx: over, offenders: Array.from(new Set(wide)).slice(0, 6) };
      }).catch(() => null);
      row.consoleErrors = errors.splice(0);
      const file = `${tab}__${w.tag}.png`;
      try {
        await page.screenshot({ path: path.join(OUT, file), fullPage: true, timeout: 25000 });
        row.file = path.relative(REPO, path.join(OUT, file)).replace(/\\/g, '/');
      } catch (e) {
        row.shotError = e.message.slice(0, 120);
      }
      report.results.push(row);
    }
    await ctx.close();
  }

  // Redirect checks (no screenshots).
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale });
  await ctx.addCookies(cookies);
  const page = await ctx.newPage();
  for (const q of ['tab=accounts', 'tab=advanced', 'tab=logs', 'tab=dashboard']) {
    await page.goto(`${BASE}/wp-admin/admin.php?page=uniom-connect&${q}`, { waitUntil: 'load', timeout: 30000 });
    await page.waitForTimeout(900);
    report.results.push({
      redirect: q,
      finalUrl: page.url(),
      activeTab: await page.$$eval('.uniom-tabs .nav-tab', (a) => a.filter((x) => x.classList.contains('nav-tab-active')).map((x) => x.textContent.trim())).catch(() => []),
      accountCardTop: await page.evaluate(() => {
        const el = document.getElementById('uniom-accounts');
        if (!el) return null;
        const r = el.getBoundingClientRect();
        return { top: Math.round(r.top), scrollY: Math.round(window.scrollY), visible: r.top >= -10 && r.top < window.innerHeight };
      }).catch(() => null),
    });
  }
  await ctx.close();
  await browser.close();

  const outFile = path.join(OUT, '_run.json');
  fs.writeFileSync(outFile, JSON.stringify(report, null, 2));
  console.log(JSON.stringify(report, null, 2));
})();
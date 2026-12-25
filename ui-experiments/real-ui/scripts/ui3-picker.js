/* UI-3 picker latency probe: cold open, cached open, cached-while-slow.
   NODE_PATH=<rtlb node_modules> node ui3-picker.js */
const { chromium } = require('playwright-core');
const BASE = 'http://localhost:8080';
const CHROME = 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
const { execSync } = require('child_process');

function clearDialogs() {
  execSync('docker exec uniom-cli wp transient delete unium_connect_dialogs_cache', { stdio: 'ignore' });
}

(async () => {
  const b = await chromium.launch({ executablePath: CHROME, headless: true });
  const ctx = await b.newContext({ viewport: { width: 1440, height: 900 }, locale: 'fa-IR' });
  const p = await ctx.newPage();
  const reqs = [];
  const errs = [];
  p.on('console', (m) => { if (m.type() === 'error') errs.push(m.text().slice(0, 160)); });
  p.on('pageerror', (e) => errs.push('PAGEERROR: ' + String(e).slice(0, 200)));
  p.on('request', (r) => {
    if (r.url().indexOf('admin-ajax.php') !== -1 && r.method() === 'POST' && (r.postData() || '').indexOf('unium_dialogs') !== -1) {
      reqs.push(Date.now());
    }
  });
  await p.goto(BASE + '/wp-login.php', { waitUntil: 'domcontentloaded' });
  await p.fill('#user_login', 'admin');
  await p.fill('#user_pass', 'admin');
  await Promise.all([p.waitForNavigation({ waitUntil: 'domcontentloaded' }), p.click('#wp-submit')]);

  const PICK = '.uniom-event[data-event="order_new"]';
  const input = PICK + ' [data-chat-search]';
  const results = PICK + ' [data-chat-results]';
  const out = {};

  async function loadEvents() {
    await p.goto(BASE + '/wp-admin/admin.php?page=uniom-connect&tab=events', { waitUntil: 'domcontentloaded' });
    await p.waitForTimeout(800);
    if (!(await p.$eval(PICK, (n) => n.classList.contains('is-open')))) {
      await p.click(PICK + ' .uniom-event-title');
      await p.waitForTimeout(250);
    }
  }

  // Scenario A: cold open for a responsive account (bale 4129), cache cleared.
  clearDialogs();
  reqs.length = 0;
  await loadEvents();
  await p.selectOption(PICK + ' .uniom-event-sender select', '4129');
  await p.waitForTimeout(100);
  let t = Date.now();
  await p.focus(input);
  await p.waitForSelector(results + ' .uniom-chat-option', { timeout: 30000 });
  out.coldOpenBaleMs = Date.now() - t;
  out.coldRequests = reqs.length;
  out.coldRows = await p.$$eval(results + ' .uniom-chat-option', (els) => els.length);
  await p.waitForTimeout(200);
  out.requestsAfterColdWait = reqs.length;

  // Scenario B: cached reopen (memo hit).
  await p.mouse.click(10, 400);
  await p.waitForTimeout(120);
  await p.focus(input);
  t = Date.now();
  const cached = await p.$eval(results, (n) => ({ hidden: n.hidden, options: n.querySelectorAll('.uniom-chat-option').length }));
  out.cachedOpenMs = Date.now() - t;
  out.cached = cached;
  out.newRequestsForCached = reqs.length - out.requestsAfterColdWait;

  // Scenario C: fresh page, cold default (slow eitaa), switch to an account
  // that resolved in the background → rows appear immediately.
  clearDialogs();
  reqs.length = 0;
  await loadEvents();
  await p.selectOption(PICK + ' .uniom-event-sender select', '0');
  await p.waitForTimeout(100);
  t = Date.now();
  await p.focus(input);
  await p.waitForTimeout(200);
  out.defaultColdLoadingText = await p.$eval(results, (n) => n.textContent.trim().slice(0, 60));
  await p.waitForTimeout(4500);
  const tSwitch = Date.now();
  await p.selectOption(PICK + ' .uniom-event-sender select', '4129');
  await p.waitForSelector(results + ' .uniom-chat-option', { timeout: 5000 });
  out.switchToAlreadyCachedMs = Date.now() - tSwitch;
  out.switchRows = await p.$$eval(results + ' .uniom-chat-option', (els) => els.length);
  out.switchTotalFromFocusMs = Date.now() - t;
  // default account picker: see its error arrive at ~8 s (timeout)
  await p.selectOption(PICK + ' .uniom-event-sender select', '0');
  await p.waitForSelector(results + ' .uniom-bad', { timeout: 15000 });
  out.defaultColdErrorMs = Date.now() - t;
  out.defaultErrorText = await p.$eval(results + ' .uniom-bad', (n) => n.textContent.trim().slice(0, 120));
  out.totalDialogRequests = reqs.length;

  out.consoleErrors = errs;
  console.log(JSON.stringify(out, null, 2));
  await b.close();
})();

/* UI-2 behavioural probe: chat picker, per-event sender, phone format, sender lines.
   node ui2-test.js  (expects default temporarily set to 4130 by the harness) */
const { chromium } = require('playwright-core');
const BASE = 'http://localhost:8080';
const SHOT = 'C:\\Users\\systemsho\\Documents\\Uniom\\WordPress Plugin\\uniom-connect-wordpress\\ui-experiments\\real-ui\\_ui2';

(async () => {
  const b = await chromium.launch({ executablePath: 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe', headless: true });
  const ctx = await b.newContext({ viewport: { width: 1440, height: 900 }, locale: 'fa-IR' });
  const p = await ctx.newPage();
  const errs = [];
  const dialogsReqs = [];
  p.on('console', (m) => { if (m.type() === 'error') errs.push(m.text().slice(0, 160)); });
  p.on('pageerror', (e) => errs.push('PAGEERROR: ' + String(e).slice(0, 200)));
  const failed = [];
  p.on('requestfailed', (r) => failed.push(r.url().slice(0, 90) + ' :: ' + (r.failure() ? r.failure().errorText : '')));
  p.on('response', (r) => { if (r.status() >= 400) failed.push('HTTP ' + r.status() + ' ' + r.url().slice(0, 90)); });
  p.on('request', (r) => {
    if (r.url().indexOf('admin-ajax.php') !== -1 && r.method() === 'POST') {
      const body = r.postData() || '';
      if (body.indexOf('unium_dialogs') !== -1) dialogsReqs.push(body.replace(/nonce=[^&]+&?/, ''));
    }
  });

  await p.goto(BASE + '/wp-login.php', { waitUntil: 'domcontentloaded' });
  await p.fill('#user_login', 'admin');
  await p.fill('#user_pass', 'admin');
  await Promise.all([p.waitForNavigation({ waitUntil: 'domcontentloaded' }), p.click('#wp-submit')]);

  const out = {};
  const t0 = () => Date.now();

  await p.goto(BASE + '/wp-admin/admin.php?page=uniom-connect&tab=events', { waitUntil: 'domcontentloaded' });
  await p.waitForTimeout(1200);

  const PICK = '.uniom-event[data-event="order_new"]';
  // open the first event editor
  await p.click(PICK + ' .uniom-event-title');
  await p.waitForTimeout(300);
  const input = PICK + ' [data-chat-search]';
  const results = PICK + ' [data-chat-results]';

  out.defaultOption = await p.$eval(PICK + ' .uniom-event-sender select', (s) => s.options[s.selectedIndex].textContent.trim());

  // ---- 3a: first focus fetches once and lists chats -----------------------
  let t = t0();
  await p.focus(input);
  await p.waitForSelector(results + ' .uniom-chat-option', { timeout: 120000 });
  out.firstOpen = { ms: t0() - t, dialogsRequests: dialogsReqs.length };

  out.rubikaRows = await p.$$eval(results + ' .uniom-chat-option', (els) => ({
    count: els.length,
    platforms: Array.from(new Set(els.map((e) => e.getAttribute('data-platform')))),
    first: {
      title: els[0].querySelector('strong').textContent,
      type: els[0].querySelector('.uniom-chat-option-type').textContent,
      account: els[0].querySelector('.uniom-chat-option-acc').textContent,
      hasIcon: !!els[0].querySelector('img.uniom-chat-option-ic'),
      iconSrc: (els[0].querySelector('img.uniom-chat-option-ic') || {}).src || '',
      bg: getComputedStyle(els[0]).backgroundColor,
      color: getComputedStyle(els[0]).color,
      activeBg: getComputedStyle(els[0].querySelector('.uniom-chat-option-type')).backgroundColor,
    },
    totalCached: null,
  }));
  await p.screenshot({ path: SHOT + '-picker-open.png' });

  // ---- second focus: instant, no loading, no new request -------------------
  await p.click('.uniom-events .uniom-card h2'); // neutral click outside closes the list
  await p.waitForTimeout(150);
  const hiddenAfterOutside1 = await p.$eval(results, (n) => n.hidden);
  const eventStillOpen = await p.$eval(PICK, (n) => n.classList.contains('is-open'));
  const reqsBefore = dialogsReqs.length;
  t = t0();
  await p.focus(input);
  out.secondOpen = await p.$eval(results, (n) => ({
    hidden: n.hidden,
    options: n.querySelectorAll('.uniom-chat-option').length,
    hasLoading: /بارگذاری|Loading|Loading chats/.test(n.textContent),
  }));
  out.secondOpen.ms = t0() - t;
  out.secondOpen.newRequests = dialogsReqs.length - reqsBefore;
  out.hiddenAfterOutside1 = hiddenAfterOutside1;
  out.eventStillOpen = eventStillOpen;

  // ---- local filtering -----------------------------------------------------
  const totalBefore = await p.$$eval(results + ' .uniom-chat-option', (els) => els.length);
  await p.fill(input, 'uniom');
  await p.waitForTimeout(150);
  out.filter = await p.evaluate((sel) => {
    const els = Array.from(document.querySelectorAll(sel + ' .uniom-chat-option'));
    return {
      count: els.length,
      allMatch: els.every((e) => /uniom/i.test(e.textContent)),
      titles: els.map((e) => e.querySelector('strong').textContent),
      requests: 0,
    };
  }, results);
  out.filter.before = totalBefore;
  out.filter.requests = dialogsReqs.length - reqsBefore;

  await p.fill(input, 'zzzz-no-such-chat');
  await p.waitForTimeout(120);
  out.emptyFilter = await p.$eval(results, (n) => ({ options: n.querySelectorAll('.uniom-chat-option').length, note: (n.querySelector('.uniom-chat-picker-note') || {}).textContent || '' }));

  // ---- keyboard: ArrowDown + Enter selects, list closes --------------------
  await p.fill(input, '');
  await p.waitForTimeout(120);
  await p.keyboard.press('ArrowDown');
  await p.waitForTimeout(80);
  const activeInfo = await p.$eval(results, (n) => {
    const a = n.querySelector('.uniom-chat-option.is-active');
    return a ? { title: a.querySelector('strong').textContent, cls: a.className } : null;
  });
  await p.keyboard.press('Enter');
  await p.waitForTimeout(150);
  out.keyboard = await p.evaluate((sel) => {
    const pk = document.querySelector(sel);
    const chip = pk.querySelector('.uniom-chat-chip');
    return {
      active: null,
      chip: chip ? {
        id: chip.getAttribute('data-chat-id'),
        label: chip.querySelector('.uniom-chat-chip-label').textContent,
        platform: chip.getAttribute('data-platform'),
        hasIcon: !!chip.querySelector('img.uniom-chat-chip-ic'),
        bg: getComputedStyle(chip).backgroundColor,
      } : null,
      resultsHidden: pk.querySelector('[data-chat-results]').hidden,
    };
  }, PICK);
  out.keyboard.active = activeInfo;

  // remove the chip again
  await p.click(PICK + ' .uniom-chat-chip > button');
  await p.waitForTimeout(100);
  out.chipsAfterRemove = await p.$$eval(PICK + ' .uniom-chat-chip', (els) => els.length);

  // ---- Esc closes and returns focus to the search box ---------------------
  await p.evaluate((sel) => { const el = document.querySelector(sel); if (el) { el.blur(); } }, input);
  await p.focus(input);
  await p.waitForSelector(results + ' .uniom-chat-option', { timeout: 5000 });
  await p.keyboard.press('Escape');
  await p.waitForTimeout(150);
  out.esc = await p.evaluate((sel) => {
    const pk = document.querySelector(sel);
    return {
      hidden: pk.querySelector('[data-chat-results]').hidden,
      focusOnSearch: document.activeElement === pk.querySelector('[data-chat-search]'),
    };
  }, PICK);

  // ---- outside click closes ------------------------------------------------
  await p.focus(input); // input is already focused -> simulate by blur then focus
  await p.evaluate((sel) => { document.querySelector(sel).blur(); }, input);
  await p.focus(input);
  await p.waitForSelector(results + ' .uniom-chat-option', { timeout: 5000 });
  await p.click('.uniom-events .uniom-card h2'); // neutral page text, outside the picker
  await p.waitForTimeout(150);
  out.outsideClick = await p.$eval(results, (n) => n.hidden);

  // ---- 3b: non-default sender (bale 4129) ----------------------------------
  await p.selectOption(PICK + ' .uniom-event-sender select', '4129');
  await p.waitForTimeout(150);
  await p.focus(input);
  await p.waitForSelector(results + ' .uniom-chat-option', { timeout: 90000 });
  await p.waitForTimeout(200);
  out.baleRows = await p.$$eval(results + ' .uniom-chat-option', (els) => ({
    count: els.length,
    platforms: Array.from(new Set(els.map((e) => e.getAttribute('data-platform')))),
    accounts: Array.from(new Set(els.map((e) => e.querySelector('.uniom-chat-option-acc').textContent))),
    bg: getComputedStyle(els[0]).backgroundColor,
    hasIcon: !!els[0].querySelector('img.uniom-chat-option-ic'),
    types: els.reduce((m, e) => { const t = e.querySelector('.uniom-chat-option-type').textContent; m[t] = (m[t] || 0) + 1; return m; }, {}),
  }));
  await p.screenshot({ path: SHOT + '-picker-bale.png' });

  await p.fill(input, 'Uniom Connect Test Channel');
  await p.waitForTimeout(150);
  out.deniedChannel = await p.$eval(results, (n) => ({ options: n.querySelectorAll('.uniom-chat-option').length, note: (n.querySelector('.uniom-chat-picker-note') || {}).textContent || '' }));
  await p.fill(input, 'اخبار ایران و جهان');
  await p.waitForTimeout(150);
  out.allowedChannel = await p.$$eval(results + ' .uniom-chat-option', (els) => els.map((e) => e.querySelector('strong').textContent));

  // ---- save persists the per-event sender + chats ---------------------------
  await p.fill(input, '');
  await p.waitForTimeout(150);
  await p.click(results + ' .uniom-chat-option');
  await p.waitForTimeout(200);
  out.chipBeforeSave = await p.$$eval(PICK + ' .uniom-chat-chip', (els) => els.map((e) => ({ id: e.getAttribute('data-chat-id'), platform: e.getAttribute('data-platform'), label: e.querySelector('.uniom-chat-chip-label').textContent })));
  await p.click('#uniom-events-form button[type="submit"]');
  await p.waitForFunction(() => {
    const el = document.querySelector('#uniom-events-form .uniom-save-status');
    const saved = (window.UniomAdmin && window.UniomAdmin.i18n && window.UniomAdmin.i18n.saved) || '';
    const t = el ? el.textContent.trim() : '';
    return !!t && (saved ? t === saved : !/در حال ذخیره|Saving/.test(t));
  }, null, { timeout: 30000 });
  out.saveStatus = await p.$eval('#uniom-events-form .uniom-save-status', (n) => n.textContent);
  out.dialogsReqsTotal = dialogsReqs.slice();

  // ---- 4c/4d: overview: phones + sender lines -------------------------------
  await p.goto(BASE + '/wp-admin/admin.php?page=uniom-connect&tab=overview', { waitUntil: 'domcontentloaded' });
  await p.waitForTimeout(5000);
  out.overview = await p.evaluate(() => {
    const txt = document.body.innerText;
    return {
      fatal: txt.indexOf('critical error') !== -1,
      chipName: (document.querySelector('.uniom-sender-name') || {}).textContent,
      chipHandle: (document.querySelector('.uniom-sender-handle') || {}).textContent,
      kv: Array.from(document.querySelectorAll('.uniom-kv-row')).map((n) => n.textContent.replace(/\s+/g, ' ').trim()),
      plus98: (txt.match(/\+98|0098|9891\d{6}|9893\d{6}|9890\d{6}/g) || []).slice(0, 10),
      phoneTokens: (txt.match(/0\d{2,3}…\d*/g) || []).slice(0, 20),
      usageLine: ((document.querySelector('[data-usage-sender]') || {}).textContent || '').trim(),
      testLine: ((document.querySelector('[data-test-sender]') || {}).textContent || '').trim(),
      kpiFoot: Array.from(document.querySelectorAll('.uniom-ui-kpi-foot')).map((n) => n.textContent.trim()),
      usageAccounts: Array.from(document.querySelectorAll('#uniom-usage-card table tbody tr')).map((n) => n.textContent.replace(/\s+/g, ' ').trim()),
      testChatOptions: Array.from(document.querySelectorAll('#uniom-test-chat option')).map((o) => o.textContent).slice(0, 4),
      testChatDisabled: document.querySelector('#uniom-test-chat').disabled,
    };
  });
  await p.screenshot({ path: SHOT + '-overview.png' });

  // ---- regression: settings renders, overflow 0 at 390 ---------------------
  out.overflow1440 = await p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  await p.setViewportSize({ width: 390, height: 844 });
  await p.waitForTimeout(500);
  out.overflow390Overview = await p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  await p.goto(BASE + '/wp-admin/admin.php?page=uniom-connect&tab=events', { waitUntil: 'domcontentloaded' });
  await p.waitForTimeout(1500);
  out.overflow390Events = await p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  await p.goto(BASE + '/wp-admin/admin.php?page=uniom-connect&tab=settings', { waitUntil: 'domcontentloaded' });
  await p.waitForTimeout(2500);
  out.settings = await p.evaluate(() => ({
    fatal: document.body.innerText.indexOf('critical error') !== -1,
    accounts: !!document.getElementById('uniom-accounts'),
    delivery: !!document.getElementById('uniom-delivery'),
    overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
  }));

  out.errors = errs;
  out.failedUrls = Array.from(new Set(failed));
  console.log(JSON.stringify(out, null, 2));
  await b.close();
})();

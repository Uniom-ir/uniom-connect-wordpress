/* UI-2 smoke probe: pages render, sender lines, phone format, dialogs endpoint. node ui2-smoke.js */
const { chromium } = require('playwright-core');
const BASE = 'http://localhost:8080';

(async () => {
  const b = await chromium.launch({ executablePath: 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe', headless: true });
  const ctx = await b.newContext({ viewport: { width: 1440, height: 900 }, locale: 'fa-IR' });
  const p = await ctx.newPage();
  const errs = [];
  p.on('console', (m) => { if (m.type() === 'error') errs.push(m.text().slice(0, 160)); });
  p.on('pageerror', (e) => errs.push('PAGEERROR: ' + String(e).slice(0, 200)));

  await p.goto(BASE + '/wp-login.php', { waitUntil: 'domcontentloaded' });
  await p.fill('#user_login', 'admin');
  await p.fill('#user_pass', 'admin');
  await Promise.all([p.waitForNavigation({ waitUntil: 'domcontentloaded' }), p.click('#wp-submit')]);

  const out = {};
  const step = (s) => console.error('[step] ' + s);
  step('logged in');
  await p.goto(BASE + '/wp-admin/admin.php?page=uniom-connect&tab=overview', { waitUntil: 'domcontentloaded', timeout: 60000 });
  step('overview loaded');
  await p.waitForTimeout(4000);
  out.overview = await p.evaluate(() => ({
    hasFatal: document.body.innerText.indexOf('critical error') !== -1,
    chipHandle: (document.querySelector('.uniom-sender-handle') || {}).textContent,
    chipName: (document.querySelector('.uniom-sender-name') || {}).textContent,
    plus98: (document.body.innerText.match(/\+98|9891|9893|9890/g) || []).slice(0, 10),
    usageLine: (document.querySelector('[data-usage-sender]') || {}).textContent,
    testLine: (document.querySelector('[data-test-sender]') || {}).textContent,
    kpiFoot: Array.from(document.querySelectorAll('.uniom-ui-kpi-foot')).map((n) => n.textContent.trim()),
    kv: Array.from(document.querySelectorAll('.uniom-kv-row')).map((n) => n.textContent.replace(/\s+/g, ' ').trim()),
    usageAccounts: Array.from(document.querySelectorAll('#uniom-usage-card table tbody tr')).map((n) => n.textContent.replace(/\s+/g, ' ').trim()),
    testError: (document.querySelector('#uniom-test-chat') || {}).textContent,
  }));

  step('overview measured');
  // dialogs endpoint per credential through the page (admin-ajax with the same nonce).
  out.dialogs = await p.evaluate(async () => {
    const A = window.UniomAdmin || {};
    const call = async (cred) => {
      const body = new URLSearchParams({ action: 'unium_dialogs', nonce: A.nonce, credential_id: String(cred) });
      const r = await fetch(A.ajaxUrl, { method: 'POST', body, credentials: 'same-origin' });
      const j = await r.json();
      return j && j.success ? { n: j.data.dialogs.length, cred: j.data.credential_id, sample: j.data.dialogs.slice(0, 3), types: j.data.dialogs.reduce((m, d) => { m[d.type] = (m[d.type] || 0) + 1; return m; }, {}), noaccess: j.data.dialogs.filter((d) => d.access === false).length } : { error: j };
    };
    const out = {};
    for (const cred of [3545, 3887, 4131]) { out[cred] = await call(cred); }
    return out;
  });

  step('dialogs measured');
  await p.goto(BASE + '/wp-admin/admin.php?page=uniom-connect&tab=events', { waitUntil: 'domcontentloaded', timeout: 60000 });
  step('events loaded');
  await p.waitForTimeout(1500);
  out.events = await p.evaluate(() => ({
    hasFatal: document.body.innerText.indexOf('critical error') !== -1,
    events: document.querySelectorAll('.uniom-event').length,
    senders: document.querySelectorAll('.uniom-event-sender select').length,
    firstSenderOptions: Array.from(document.querySelectorAll('.uniom-event-sender select')[0].options).map((o) => o.value + '=' + o.textContent),
    selectedFirst: document.querySelector('.uniom-event-sender select').value,
    pickers: document.querySelectorAll('.uniom-chat-picker').length,
    pickerCred: window.UniomAdmin && window.UniomAdmin.defaultCredential,
    chatAccounts: window.UniomAdmin && window.UniomAdmin.chatAccounts,
    overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
  }));
  out.errors = errs;
  console.log(JSON.stringify(out, null, 2));
  await b.close();
})();

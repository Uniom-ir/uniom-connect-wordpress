# REPORT — UI-1: the final IA on the real plugin

Branch `feat/ui-final`, based on `fff7016`.

| commit | message |
| --- | --- |
| `caa588c` | feat(ui): five-tab shell, sender chip and the redesigned overview |
| `18f18d7` | feat(ui): one Settings page - accounts, delivery, messages, danger |

Everything below was exercised on the live site (`http://localhost:8080`, admin/admin) with the
plugin bind-mounted, i.e. exactly the code in those two commits.

---

## 1. Files and lines

`git diff --numstat fff7016..HEAD`:

```
944     0    admin/css/uniom-ui.css              (new file)
463    57    admin/js/uniom-admin.js
1482  319    includes/class-unium-admin.php
  -     -    languages/uniom-connect-fa_IR.mo    (recompiled, 68280 → 77550 bytes)
393     2    languages/uniom-connect-fa_IR.po
```

Key entry points after the change (`includes/class-unium-admin.php`):

| line | function | role |
| --- | --- | --- |
| 678 | `tab_aliases()` | legacy key → canonical key map |
| 690 | `render_page()` | five tabs, alias rewrite, sender chip |
| 815 | `health_summary()` | the single health verdict `[key, label, detail]` |
| 893 | `total_sent()` | "has anything ever been delivered?" (one indexed count) |
| 924 | `last_event_results()` | newest log row per event (one grouped query) |
| 957 | `week_sent()` | 7 × delivered per day (one grouped query) |
| 1047 | `render_sender_chip()` | header chip + account popover |
| 1146 | `render_overview()` | new overview composition |
| 1181 | `overview_stats()` | the numbers behind the KPIs and the "today" column |
| 1221 | `overview_banner()` | health + next action |
| 1253 | `next_action()` | failure → account → no event on → never sent → none |
| 1293 | `overview_checklist()` | first-run list, only while nothing was ever delivered |
| 1351 | `overview_kpis()` | 4 KPI cards |
| 1397 | `overview_today()` | per-event 24 h numbers + 7-day bars |
| 1470 | `overview_active_events()` | on-events with destination + newest result |
| 1584 | `overview_test()` | the old test card, kept, now anchored `#uniom-test` |
| 1604 | `overview_connection()` | the old connection + usage cards, kept verbatim |
| 2069 | `render_settings()` | the four sections |
| 2135 | `render_advanced()` | legacy entry point (renders Settings) |
| 2142–2382 | `settings_*()` | one function per card: formatting, API, receiving, customer, inbox display, directory, danger |

`admin/js/uniom-admin.js`:

| line | member | role |
| --- | --- | --- |
| 3948 | `Shell` | the new shell object |
| 3965 | `Shell.bindSender()` | popover open/close/Esc/outside, "make default" |
| 4016 | `Shell.bindAnchors()` | hash deep links (+ `hashchange`) |
| 4034 | `Shell.bindDanger()` | two-step disconnect gate |

`admin/css/uniom-ui.css` (944 lines) — new override layer, enqueued after `uniom-admin.css`,
everything scoped under `.uniom-wrap`: tokens (17), page head (40), sender chip + popover (68),
banner (274), cards + checklist (352), KPIs (464), columns/tables/status/bars (505), settings
page + dialog (663), responsive ≤900 px + overflow guards (821).

Backend untouched: no change to `Uniom_Connect_Logger`, `_Queue`, `_Accounts`, `_Settings`,
`_Reports`, the wizard, or any AJAX action name or response shape. The only additions are the
helpers listed above, all inside the admin render layer.

---

## 2. Tab map

```
نمای کلی (overview) | اطلاع‌رسانی‌ها (events) | صندوق پیام (inbox) | گزارش‌ها (reports) | تنظیمات (settings)
```

`uniom_connect_admin_tabs` is still applied after the map is built; a tab that the filter removes
(or an unknown key) falls back to `overview` instead of rendering an empty pane.

| requested | rendered | URL afterwards |
| --- | --- | --- |
| `overview` | `render_overview()` | `tab=overview` |
| `events` | `render_events()` (unchanged) | `tab=events` |
| `inbox` | `render_inbox()` (unchanged) | `tab=inbox` |
| `reports` | `render_reports()` (unchanged) | `tab=reports` |
| `settings` | `render_settings()` | `tab=settings` |
| `dashboard` | overview | `tab=overview` |
| `accounts` | settings | `tab=settings#uniom-accounts` |
| `advanced` | settings | `tab=settings` |
| `logs` | reports | `tab=reports` |

Why `location.replace()` and not `wp_safe_redirect()`: a menu callback runs after
`wp-admin/admin-header.php` has been printed, so headers are already sent and `wp_safe_redirect()`
would fail (and would risk a redirect loop). The alias tag rewrites the URL in the browser; the
target uses a canonical key that no alias maps again, so a loop is impossible. Without JavaScript
the page still renders the correct tab.

Two other links were pointed at the new homes: the limited-mode notice now goes to
`tab=settings#uniom-accounts`, and the inbox's "Receiving settings" link to
`tab=settings#uniom-delivery`. `admin/js/uniom-inbox-list.js` still writes `tab=accounts` (its
empty state) — it is not enqueued, and the alias covers it if it ever is.

---

## 3. Where everything went

| old location | new home | notes |
| --- | --- | --- |
| `Accounts` tab → `render_accounts_manager()` | Settings §1 `#uniom-accounts` | rendered by the same function, unchanged |
| Advanced → Customer messages | Settings §3 `#uniom-messages` | card moved whole |
| Advanced → Inbox display (+ quick replies) | Settings §3 `#uniom-messages` | quick replies stay editable |
| Advanced → Contacts & chat directory | Settings §3 `#uniom-messages` | **judgement call:** it feeds the inbox composer and recipient picker, so it sits with the inbox cards rather than under Delivery |
| Advanced → Message formatting | Settings §2 `#uniom-delivery` | `#uniom-parse-mode` added on the select |
| Advanced → API endpoint | Settings §2 `#uniom-delivery` | `#uniom-api-base` added on the input |
| Advanced → Receiving replies (poll/webhook) | Settings §2 `#uniom-delivery` | radios kept, selected one now tagged `Current` |
| Advanced → Connection management | Settings §4 `#uniom-danger` | red card, disconnect behind the typed word |
| Advanced → Save settings | bottom of Settings | `#uniom-save-advanced` unchanged, same handler |
| Dashboard → Connection | Overview, below the two columns | ids intact |
| Dashboard → Usage & billing | Overview, next to Connection | `#uniom-usage-card` intact |
| Dashboard → Today (queue stats) | replaced by the 4 KPIs + "today" column | same underlying numbers |
| Dashboard → Send a test message | Overview, under the KPIs, `#uniom-test` | id added for the banner CTA |

Nothing was deleted: `render_advanced()` still exists and renders the same body as `render_settings()`;
`render_dashboard()` still exists and calls `render_overview()`.

---

## 4. id inventory (proof nothing was lost)

Method: `ui1-ids.js` logs in, loads each tab at 1440 px, waits for the AJAX cards, and dumps every
`[id]` inside `.uniom-wrap`. Raw data: `ui-experiments/real-ui/ids-before.json` (old code) and
`ids-after.json` (new code).

**Before** (old tabs):

- `dashboard` (8): uniom-connection-body, uniom-kv-identity, uniom-kv-platform, uniom-refresh-connection, uniom-test-chat, uniom-test-result, uniom-test-send, uniom-usage-card
- `events` (2): uniom-events-form, uniom-refresh-connection
- `inbox` (24): uniom-inbox-account, uniom-inbox-platforms, uniom-inbox-refresh, uniom-inbox-search, uniom-inbox-settings, uniom-inbox-settings-btn, uniom-inbox-unread, uniom-refresh-connection, uniom-thread-view, uniom-threads, uniom-tl-counts, uniom-tl-density, uniom-tl-desktop, uniom-tl-font, uniom-tl-media-auto, uniom-tl-media-max, uniom-tl-preview, uniom-tl-saved, uniom-tl-sendkey, uniom-tl-settings-body, uniom-tl-settings-title, uniom-tl-sound, uniom-tl-sync, uniom-tl-theme
- `reports` (13): uniom-refresh-connection, uniom-report-account, uniom-report-by-account, uniom-report-by-event, uniom-report-direction, uniom-report-event, uniom-report-export, uniom-report-kpis, uniom-report-search, uniom-report-source, uniom-report-status, uniom-reports, uniom-reports-table
- `advanced` (15): uniom-composer-send-key, uniom-dir-accounts, uniom-directory-result, uniom-directory-sync-all, uniom-disconnect, uniom-inbox-self-result, uniom-inbox-self-updates, uniom-quick-replies, uniom-refresh-connection, uniom-save-advanced, uniom-webhook-activate, uniom-webhook-copy, uniom-webhook-remove, uniom-webhook-row, uniom-webhook-url

**After**:

- `overview` (11): the same 8 dashboard ids + uniom-sender, uniom-sender-pop, uniom-test
- `events` (4): the same 2 + uniom-sender, uniom-sender-pop
- `inbox` (26): the same 24 + uniom-sender, uniom-sender-pop
- `reports` (15): the same 13 + uniom-sender, uniom-sender-pop
- `settings` (38): the whole old `advanced` set **plus** uniom-accounts, uniom-accounts-enable-all, uniom-accounts-result, uniom-add-account, uniom-credentials-list, uniom-link-form, uniom-link-next, uniom-link-phone, uniom-link-platform, uniom-link-start-go, uniom-api-base, uniom-parse-mode, uniom-delivery, uniom-messages, uniom-danger, uniom-disconnect-dialog, uniom-disconnect-title, uniom-disconnect-word, uniom-disconnect-go, uniom-disconnect-cancel, uniom-disconnect-scrim

**Lost: none** (set difference over the union of all tabs: 58 ids before, 82 after, `LOST = []`).

The account-manager ids (`uniom-credentials-list`, `uniom-add-account`, `uniom-link-*`,
`uniom-accounts-*`) appear under "added" only because the old `accounts` tab was not part of the
before-inventory; `includes/class-unium-wizard.php` is untouched (`git diff fff7016..HEAD --
includes/class-unium-wizard.php` is empty).

---

## 5. Health and the next action

`Uniom_Connect_Admin::health_summary()` returns `[key, label, detail]`, key ∈ `ok|issue|idle|off`,
evaluated in this order:

1. no accounts at all → `off` — "حسابی متصل نیست" / "برای شروع، از تنظیمات یک حساب پیام‌رسان اضافه کنید."
2. `Uniom_Connect_Logger::stats_24h()['failed'] > 0` → `issue` — "%d ارسال در ۲۴ ساعت گذشته ناموفق بوده"
3. any account with `!is_active || needs_reauth || !is_on` → `issue` — "%s نیاز به بررسی دارد"
4. nothing has ever been delivered (`total_sent() === 0`) → `idle` — "آماده برای شروع"
5. otherwise → `ok` — "همه‌چیز کار می‌کند" / "در ۲۴ ساعت گذشته خطایی ثبت نشده."

Rule as specified: the answer can never be `ok` while today's failures > 0 or an account cannot
deliver. A missing inbox API key is **not** treated as unhealthy because it does not stop
notification sending; it only shows as "بدون کلید صندوق" on that account's row.

Two surfaces read it and nothing else: the header chip's pill and the overview banner.

`next_action()` follows the same order for the CTA: failures → Reports; account problem → Settings
`#uniom-accounts`; no event on → Notifications; never sent → `#uniom-test`; else no button.

---

## 6. Numbers — real, and equal to Reports

- KPI strip and the "today" column are computed by `overview_stats()`, which asks
  `Uniom_Connect_Reports::summary(days = 1)` — the *same union query* the Reports tab counts, so the
  two screens cannot disagree. `stats_24h()` + `Queue::counts()` remain the fallback when the
  Reports class is absent.
  Reason for deviating from the letter of brief §2.3: with the log counters alone the overview read
  `0 delivered` while Reports read `11 delivered` (those 11 are manual inbox sends, which the log
  never sees). Acceptance item 6 ("KPI numbers equal the values Reports shows for today") cannot
  hold with `stats_24h()` alone.
- Observed today: overview KPIs **11 / 0 / 0 / 5** (delivered / failed / queued / accounts) and the
  Reports "24 hours" strip **11 delivered, 0 failed, 0 queued** — identical.
- 7-day series: one grouped query on the log's `created` index
  (`SELECT DATE(created), COUNT(*) … WHERE status='sent' AND created >= 6 days ago GROUP BY 1`),
  seven buckets including real zero days. With no deliveries in seven days the bars render flat and
  the count labels are suppressed (a "0" over every bar looked like a rendering bug). Nothing is
  invented; if the query returned nothing the strip stays empty.
- Checklist: hidden here because `total_sent()` is 30. It renders only when nothing was ever
  delivered, and three of its four items are derived from real state (account exists, a destination
  is configured, ≥1 event is on); the fourth links to the existing test form.

---

## 7. Acceptance — command and observed result

| # | Check | Command | Result |
| --- | --- | --- | --- |
| 1 | PHP syntax | `docker exec uniom-wp php -l /var/www/html/wp-content/plugins/uniom-connect/includes/class-unium-admin.php` | `No syntax errors detected` (run after every edit, last run after the final one) |
| 1 | JS syntax | `node --check "admin/js/uniom-admin.js"` | silent, exit 0 (after every edit) |
| 2 | debug.log unchanged | `docker exec uniom-wp wc -l /var/www/html/wp-content/debug.log` | `148` before and after every run — not a single new line |
| 2 | Five tabs render | Playwright `ui1-check.js fa fa` over `overview,events,inbox,reports,settings` at 1440 + 390 | all 200, `notices: []`, no page error |
| 2 | Console | same script, `console`/`pageerror` listeners | one message per page: `Failed to load resource: net::ERR_CONNECTION_REFUSED` for `https://stats.wp.com/w.js` — WordPress core's stats beacon, the sandbox has no egress; it appears on the untouched tabs too, so it is pre-existing. One intermittent `404` was traced to `/favicon.ico` (`curl` → 404; the site has no favicon), also not plugin-related. |
| 3 | `tab=accounts` | load `?page=uniom-connect&tab=accounts` | ends on `tab=settings#uniom-accounts`, `#uniom-accounts` present, `top = 40 px` → in view |
| 3 | `tab=advanced` | load `?page=uniom-connect&tab=advanced` | ends on `tab=settings` |
| 3 | `tab=logs` | load `?page=uniom-connect&tab=logs` | ends on `tab=reports` |
| 3 | `tab=dashboard` | load `?page=uniom-connect&tab=dashboard` | ends on `tab=overview` |
| 4 | Accounts render | `ui1-accounts.js` | 5 `.uniom-credential` cards; the default one (3545) shows Test + Unlink, the other four Test + Use this + Unlink |
| 4 | Set default | `ui1-default.js 4130 3545` | default went 3545 → 4130 → 3545; chip followed ("DM" → "سید رضا نریمانی" → "DM"); stored `credential_id/platform/phone/api_key_id/bot_identity` identical to the pre-test snapshot (verified with `wp eval-file`) |
| 4 | Add account | `ui1-accounts.js` deep link `#uniom-add-account` | `<details>` opens, `#uniom-link-platform` populated with 8 platforms (ایتا … واتساپ) |
| 4 | Enable / disable | not exercised | every account already has a key, so `unium_accounts_enable` would only call the Uniom API to re-confirm; the button and its binding are unchanged and present. Not clicked on purpose (it mutates remote state). |
| 5 | Chip content | `ui1-chip.js` | name `DM`, handle `+98 ••• ••• •• 59`, pill `همه‌چیز کار می‌کند` with `data-health="ok"`, `aria-expanded="false"`, `aria-controls="uniom-sender-pop"` |
| 5 | Chip open/list | same | click → `aria-expanded="true"`, popover visible, 5 rows (`name`, masked handle, per-account state, `پیش‌فرض کن`), default row carries the `پیش‌فرض` tag, footer has `مدیریت حساب‌ها` + `افزودن حساب` |
| 5 | Keyboard / Esc | same | `Enter` on the focused chip opens, `Esc` closes and returns focus, outside click closes |
| 5 | "پیش‌فرض کن" | `ui1-default.js` | posts `unium_wizard_select_credential` (the existing action), reloads, chip shows the new default; restored afterwards |
| 6 | Banner | `ui1-kpi.js` | title `همه‌چیز کار می‌کند`, text `در ۲۴ ساعت گذشته خطایی ثبت نشده.`, `data-h="ok"` — matches `health_summary()` for this store |
| 6 | KPI vs Reports | `ui1-kpi.js` | overview `11 / 0 / 0 / 5`, Reports strip `11 delivered, 0 failed, 0 queued` — equal |
| 6 | Checklist | same | absent (30 deliveries exist) |
| 6 | Test form reachable | `ui1-ids.js` / DOM | `#uniom-test`, `#uniom-test-chat`, `#uniom-test-send`, `#uniom-test-result` all present on Overview |
| 7 | Four sections | `ui1-ids.js settings` | `#uniom-accounts`, `#uniom-delivery`, `#uniom-messages`, `#uniom-danger` all present |
| 7 | Old Advanced fields | id-diff in §4 | all 15 old ids still render, now inside Settings; `#uniom-parse-mode` and `#uniom-api-base` added as the brief requires |
| 7 | Quick replies | `ui1-save.js` | typed an extra line → `Save settings` → `unium_save_settings` posted twice (edit + restore) → stored `quick_replies` byte-identical to the original; the status line showed `ذخیره شد` |
| 7 | Disconnect gate | `ui1-disconnect.js` | first click opens the dialog and posts **no** `unium_disconnect`; wrong word keeps the button disabled; `قطع` enables it; `Esc` and the scrim close it |
| 7 | Gate forwards | `ui1-disconnect-forward.js` (the `unium_disconnect` request is aborted in the browser) | exactly one `unium_disconnect` attempt was made → the gated click reaches the untouched handler; the only dialog shown was the request-failure alert, i.e. the handler's own `window.confirm` was satisfied by the typed word; site stayed connected |
| 8 | No horizontal overflow | `ui1-check.js` fa + en | `overflow = 0` on all five tabs at 1440 and 390 |
| 8 | Screenshots | `ui1-check.js <locale> <folder>` | `ui-experiments/real-ui/{fa,en}/{overview,events,inbox,reports,settings}__{1440,390}.png` (20 files) + `_run.json` manifests; three extra evidence shots in `fa/`: `_chip-open.png` (popover), `_danger-open.png` (typed-word dialog), `_anchor-accounts.png` (`tab=accounts` landing) |
| 9 | Only my files | `git status --short` after both commits | only the 12 pre-existing entries are left (see §9); nothing of mine is unstaged |

Locale for the `en` run was switched with `wp user meta update 1 locale en_US` and switched back to
`fa_IR` immediately afterwards (verified: `wp user meta get 1 locale` → `fa_IR`).

The probe scripts used above are in `ui-experiments/real-ui/scripts/` (same style as
`ui-experiments/audit/`): `NODE_PATH=<playwright-core> node scripts/ui1-check.js fa fa` re-shoots the
screenshots, `ui1-ids.js` rebuilds the id inventory, and the rest each verify one acceptance item.
They expect the site at `http://localhost:8080` with admin/admin and write into
`ui-experiments/real-ui/`.

---

## 8. What I could not verify, and why

- **"Enable inbox" / "Enable for all" / account linking end-to-end.** These create keys and link
  accounts on the Uniom side. The buttons, their ids and their bindings are unchanged and are
  rendered inside `#uniom-accounts`; the add-account panel and the platform list were verified.
  Actually linking would need a real messenger scan and would mutate the user's account, which the
  task forbids.
- **The `idle` and `off` health states on screen.** This store has 5 healthy accounts and 30
  historical deliveries, so only `ok` is reachable without deleting data or pretending. The
  branches are visible in `health_summary()` and were exercised by reading them, not by changing
  the store.
- **A non-zero 7-day chart.** No delivery in the last seven days; the grouped query returns empty
  and the bars stay flat by design. I did not fabricate a series.
- **Reports at 390 px.** Its 900 px audit table is unchanged markup; the page itself no longer
  scrolls sideways (the table now scrolls inside `#uniom-reports-table`), but the pre-existing
  emoji/timeline chips still poke out of their own containers inside the inbox (`uniom-tl-*`,
  `emoji`) — `overflowPx` is 0, so the page is clean, but that is the inbox's own CSS and out of
  scope for this phase.
- **Arabic catalogue.** `ar.po`/`ar.mo` untouched as instructed; the new strings therefore fall back
  to English in Arabic.

---

## 9. Concerns

1. **The two commits carry the earlier phases' in-file changes.** `includes/class-unium-admin.php`,
   `admin/js/uniom-admin.js` and `languages/uniom-connect-fa_IR.po|mo` were already modified in the
   working tree when I started (the Reports tab, inbox work, etc.). I had to edit those same files,
   so staging them brings that earlier work into my commits — unavoidable without rewriting
   history, and I did not revert any of it. `git diff --shortstat fff7016..18f18d7` (the two code
   commits) reads `5 files changed, 3282 insertions(+), 378 deletions(-)`, of which roughly half
   predates this task. The other 12 dirty entries (CHANGELOG,
   `uniom-admin.css`, the inbox/queue/upgrade files, `pot`, `uniom-connect.php`, `admin/fonts/uniom/`,
   `includes/class-unium-reports.php`, `ui-experiments/`) were left exactly as found.
2. **`includes/class-unium-reports.php` is still untracked.** The overview depends on
   `Uniom_Connect_Reports::summary()`; it is guarded with `class_exists()`, so a checkout without
   that file renders the overview minus the per-event table instead of fataling. Committing it is
   the earlier phase's call, not mine.
3. **`overview_stats()` runs one union query per Overview load** (the same one Reports runs). On a
   very large inbox that is the heaviest query on the page; if it ever shows up in profiling, the
   fallback (`stats_24h()` + `Queue::counts()`) is one flag away.
4. **Two dialogs became one.** The gate suppresses the handler's own `window.confirm` for the single
   forwarded click (the typed word is the confirmation). It is done synchronously and restored in a
   `finally`; the handler itself is untouched. If anyone edits that handler to confirm
   asynchronously, the override would no longer cover it — the gate itself would still block.
5. **`env` is a `visual` sandbox**: no internet egress means WordPress' own `stats.wp.com` beacon
   logs a console error on every admin page, and `/favicon.ico` 404s. Both predate this task.
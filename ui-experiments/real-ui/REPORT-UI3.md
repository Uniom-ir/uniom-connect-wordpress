# REPORT — UI-3: old Dashboard restored, placeholder audit, picker latency, event self-test

Branch `feat/ui-final`, based on `cd0e178`.

| commit | message |
| --- | --- |
| `93df8e1` | fix(ui): restore the old Dashboard tab and cap picker dialog fetch at 8s |

Files in `93df8e1`: `includes/class-unium-admin.php`, `includes/class-unium-api.php`, `includes/class-unium-woo.php`.
(`class-unium-api.php` also had an uncommitted one-line `short_phone()` change from an earlier phase in the working tree; only this task's `get_dialogs()` hunk was staged and committed, that earlier line was left untouched and uncommitted in the working tree.)

---

## 1. Old Dashboard restored

- The old body comes from `git show caa588c^:includes/class-unium-admin.php` (`fff7016`, `render_dashboard()` lines 703–785). It replaces the body of `render_dashboard()`; the `overview` tab now calls `render_dashboard()` (case + filtered default).
- Tab label is back to **Dashboard / داشبورد** (`'overview' => array( __( 'Dashboard', 'uniom-connect' ), 'dashboard' )`). The key stays `overview`; `tab=dashboard` still redirects to `tab=overview` (verified live). Sender chip, refresh button and the five-tab header are unchanged.
- `render_overview()` and all `overview_*` helpers are kept untouched (nothing else calls them, but they are not deleted).
- Markup is the old markup (`.uniom-grid` with Connection, Usage & billing, Today, Send a test message, old ids `uniom-connection-body`, `uniom-kv-platform`, `uniom-kv-identity`, `uniom-usage-card`, `uniom-test-chat`, `uniom-test-send`, `uniom-test-result`), with two deliberate UI-2 corrections retained so the earlier round is not regressed:
  - Connection → "Uniom account" uses `Uniom_Connect_Api::short_phone()` (UI-2 privacy fix; was `mask_secret()`).
  - the two sender lines from UI-2 (`data-usage-sender` in Usage & billing, `data-test-sender` in Send a test message).
- The redesigned banner/KPI/checklist columns/active-events table are no longer rendered on the tab. The old section anchor `id="uniom-test"` is not present (the old markup did not have it).

**Earlier-phase tests that referenced `uniom-ui-kpi` — update note (no code changed):**
`ui-experiments/real-ui/scripts/ui1-kpi.js` (`.uniom-ui-kpi`, `.uniom-ui-banner`, `.uniom-ui-chk`), `ui1-measure.js` (`.uniom-ui-kpis`), `ui2-smoke.js` and `ui2-test.js` (`kpiFoot: .uniom-ui-kpi-foot`) were written against the redesigned overview. With the overview body reverted by request, those KPI/banner selectors no longer exist on the Dashboard tab; the metrics now live in the old "Today" card (`.uniom-stats` / `.uniom-stat`) and Connection/Usage cards. These scripts were left as historical evidence.

Live check (`fa-IR`, 1440): active tab `داشبورد`; card headings `اتصال` (Connection), `مصرف و صورتحساب` (Usage & billing), `امروز` (Today), `ارسال پیام آزمایشی` (Send a test message); `hasKpi=false`, `hasBanner=false`, `hasGrid=true`; all 8 old ids present; extra ids are only the header chip (`uniom-sender`, `uniom-sender-pop`) and `uniom-refresh-connection`; horizontal overflow 0. Screenshot: `ui-experiments/real-ui/fa/dashboard__1440.png`.

---

## 2. Placeholder audit — proof by `wp eval-file`

The placeholder engine is **not** in `class-unium-events.php` (`apply_placeholders()` does not exist anywhere in the repo: `git grep apply_placeholders` → no output). Rendering lives in `includes/class-unium-templates.php`:
`Templates::render()` (27) merges `site_data()` (53) with the event data; `order_data()` (75) is the order map; `event_schema()` in `class-unium-settings.php` defines the 10 events.
Events call `Templates::render()` in `Events::dispatch()` (59/86) and `Content` (88/159).

### Supported vs expected
- Expected list: **23** tokens (the brief's list).
- `placeholder_catalog()` (45 tokens total: site 5, order 18, product 7, post 6, user 6, note 2) already contains every one of the 23 → **missing_in_catalog = []**.
- All 18 order tokens exist in `order_data()`; all 5 site tokens in `site_data()`. No token from the expected list was missing from the code.

### What was changed
- Added `'note' => (string) $comment->comment_content` to the data passed by `Woo::order_note_added()` (`includes/class-unium-woo.php:337`). `{note}` was empty for the `order_note` event even though that event always has a real note (the triggering order note). The other order events keep `{note}` = Woo customer note (`$order->get_customer_note()`), which is legitimately empty when the customer left none.
- No other placeholder needed a code change: every other token in the expected list already had a real source and resolved non-empty in the sample (except genuine data absence, see below).

### Convention note (differs from the brief's wording)
`Templates::render()` does **not** leave a missing token untouched: line 43 strips unknown `{token}` patterns (`preg_replace( '/\{[a-z0-9_]+\}/i', '', $result )`), and a known token whose value is `''` is replaced with an empty string. This pre-existing behaviour was not changed. Tokens not applicable to a context (e.g. order tokens on product/post/user events) are removed, not printed literally.

Values are HTML-escaped by default (`esc_html`), so URLs appear as `...&amp;action=edit&amp;id=28` in the rendered text (existing behaviour, required because templates are sent as HTML).

### Sample data used
Order **#28** (processing, `Audit Checkout`, phone `09356557861`, city `Tehran`, payment `پرداخت در محل`, currency `IRR`, 1 item `Uniom Test Product × 1`, total `150 000 ﷼`), product **#23** (`Uniom Test Product`), post **#1** (`Hello world!`), user **#2** (`uniom_test_1794672542`, role Customer). `$_SERVER['REMOTE_ADDR']='203.0.113.7'` for `failed_login`.
Order #28 has no shipping lines and no customer note, product #23 has unmanaged stock (`stock_quantity=null`); those are data absences on this test shop, not missing code (override proof below).

### Matrix — placeholder × event (rendered value or "n/a")

Order columns = `order_new`, `order_status`, `customer_invoice`, `order_note` (all four get the full order map; `order_status` also has a customer template). Product = `low_stock`, `out_of_stock`, `product_published`. Post = `post_published`. User = `user_register`, `failed_login`.

| placeholder | order events (4) | product events (3) | post (1) | user (2) |
| --- | --- | --- | --- | --- |
| `{date}` | `December 25, 2026` | same | same | same |
| `{time}` | `12:54 pm` (run time) | same | same | same |
| `{site_name}` | `Web Connect Test` | same | same | same |
| `{site_url}` | `http://localhost:8080/` | same | same | same |
| `{admin_url}` | `http://localhost:8080/wp-admin/admin.php?page=uniom-connect` | same | same | same |
| `{order_id}` | `28` | n/a | n/a | n/a |
| `{order_number}` | `28` | n/a | n/a | n/a |
| `{order_status}` | `Processing` | n/a | n/a | n/a |
| `{status_message}` | `در حال انجام است` | n/a | n/a | n/a |
| `{order_total}` | `150 000 ﷼` | n/a | n/a | n/a |
| `{currency}` | `IRR` | n/a | n/a | n/a |
| `{order_url}` | `http://localhost:8080/?page_id=8&view-order=28` (escaped `&amp;`) | n/a | n/a | n/a |
| `{order_admin_url}` | `http://localhost:8080/wp-admin/admin.php?page=wc-orders&action=edit&id=28` (escaped `&amp;`) | n/a | n/a | n/a |
| `{order_items}` | `Uniom Test Product × 1` | n/a | n/a | n/a |
| `{order_items_count}` | `1` | n/a | n/a | n/a |
| `{customer_name}` | `Audit Checkout` | n/a | n/a | n/a |
| `{first_name}` | `Audit` | n/a | n/a | n/a |
| `{customer_email}` | `audit.checkout@example.com` | n/a | n/a | n/a |
| `{customer_phone}` | `09356557861` | n/a | n/a | n/a |
| `{customer_city}` | `Tehran` | n/a | n/a | n/a |
| `{payment_method}` | `پرداخت در محل` | n/a | n/a | n/a |
| `{shipping_method}` | **empty** on #28 (order has no shipping lines); code reads `$order->get_shipping_method()`, override test with `'پست پیشتاز'` → `پست پیشتاز` | n/a | n/a | n/a |
| `{note}` | `order_note` = `Sample staff note` (new fallback); `order_new`/`order_status`/`customer_invoice` **empty** = customer note of #28 is empty (no customer note on any order in this test shop); override test → `Customer note sample` | n/a | n/a | n/a |

Also supported beyond the user's list (already in catalog): product (`product_id`, `product_name`, `product_price`, `product_url`, `sku`, `stock_quantity`, `stock_status`), post (`post_id`, `post_title`, `post_excerpt`, `post_url`, `post_type`, `author`, `post_date`), user (`user_id`, `user_name`, `user_login`, `user_email`, `user_role`, `user_ip`), note (`note_text`, `note_author`), order (`order_status_raw`, `last_name`, `customer_address`).

Default templates rendered for all 10 events (and the `order_status` customer template): **unresolved `{token}` count = 0** for every one; **PHP notices = `[]`**. Example outputs:
- `order_new`: `🛒 New order #28 / 👤 Audit Checkout / 📞 09356557861 / 💳 پرداخت در محل / 🧾 Total: 150 000 ﷼ / Uniom Test Product × 1 / http://…admin.php?page=uniom-connect`
- `order_status` customer: `📦 سفارش #28 در حال انجام است / با تشکر، Web Connect Test`
- `order_note`: `📝 Note on order #28 / Sample staff note / — admin`
- `low_stock`: `⚠️ Low stock: Uniom Test Product / Remaining:` (empty because product #23 has `stock_quantity=null` — unmanaged stock)
- `failed_login`: `🔐 Failed login: uniom_test_1794672542 / IP: 203.0.113.7 — Web Connect Test`

---

## 3. Picker latency

### Cause
`Admin::raw_dialogs()` called `Api::get_dialogs()` which hard-coded `timeout => 25` and inherited `retries => 2` (`Api::call()` default). Each unreachable platform therefore blocked **75 s** (25 s × 3 attempts) inside one Apache worker. `prefetchAll()` already fires one `unium_dialogs` request per account in parallel and `show()` already renders a memoised account synchronously (UI-2 commit `ac40d17`), so the remaining problem was the per-request deadline and retry count, not parallelism.

### Change
- `Api::get_dialogs( $limit, $query, $offset, $opts = array() )` accepts transport overrides; defaults remain `timeout 25 / retries 2` for `Directory::sync()`.
- `Admin::raw_dialogs()` (the picker/AJAX path) now passes `array( 'timeout' => 8, 'retries' => 0 )` → one attempt, 8 s ceiling.
- Client-side parallel prefetch and immediate rendering of memoised accounts were already in place and were verified in the browser probe (5 parallel `unium_dialogs` requests on first focus; 0 requests on reopen; switch to an account already resolved in the background paints rows immediately).

### Measured — `wp eval-file` timing of `getDialogs` per account (same network conditions)

| account | before (25 s × 3) | after (8 s × 1) |
| --- | --- | --- |
| 3887 telegram | 75068 ms — timeout | 8031 ms — timeout |
| 4131 soroushplus | 75064 ms — timeout | 8021 ms — timeout |
| 4130 rubika | 7636 ms — OK 100 rows | 5854 ms — OK 100 rows |
| 4129 bale | 3649 ms — OK 100 rows | 3881 ms — OK 100 rows |
| 3545 eitaa (default) | 75047 ms — timeout | 8023 ms — timeout |
| **total sequential** | **236464 ms** | **33811 ms** |

### Measured — live browser (Playwright, fa-IR, 1440, events tab, cache cleared with `wp transient delete unium_connect_dialogs_cache`)

| scenario | before | after |
| --- | --- | --- |
| cold open, responsive account (sender set to bale 4129) | ≥ 75000 ms (default eitaa worst-case from the per-account probe above; server used 3×25 s) | **4996 ms** (5 parallel `unium_dialogs` requests, 50 rows) |
| cached reopen (same picker) | 14 ms (measured in UI-2 report, same memo path) | **10 ms**, 50 options, **0** new requests |
| cached-while-slow: cold default (eitaa) loading, switch sender to bale at 4.5 s | list waited for the slow account | **77 ms** to paint 50 rows (4831 ms from initial focus; default still loading) |
| cold default (eitaa) error | ~75 s | **8258 ms** — `cURL error 28: Operation timed out after 8000 milliseconds…` |

Probe script kept: `ui-experiments/real-ui/scripts/ui3-picker.js`.

---

## 4. Event self-test (real queue)

Destination chosen from the settings: `admin_chats = ["4201499"]` (his own eitaa DM — the log labels chat `4201499` as `DM (private)` / `Self`; `default_channel = ""`). No customer chat and no announcement channel was used. Each message was labelled `[UI-3 self-test <run>] <event>` and pushed through `Events::dispatch()` into `wp_uniom_connect_queue`, then sent by `Queue::process()` (the same queue worker the cron runs). Events were temporarily put in `channel` mode with `chats=['4201499']`, `account=0` (default eitaa) and restored right after each dispatch.

### Saved state read for all 10 events (before/after identical)

| event | enabled | mode | sender account | chats |
| --- | --- | --- | --- | --- |
| order_new | true | both | 0 (inherit default 3545 eitaa) | `[]` |
| order_status (dual) | true (team+customer) | both | 0 | `[]` |
| customer_invoice | true | private | 0 | `[]` |
| order_note | true | channel | 0 | `[]` |
| low_stock | true | channel | 0 | `[]` |
| out_of_stock | true | channel | 0 | `[]` |
| post_published | true | channel | 0 | `[]` |
| product_published | false | channel | 0 | `[]` |
| user_register | false | channel | 0 | `[]` |
| failed_login | false | channel | 0 | `[]` |

### Result — 10/10 queued, 6/10 landed, 4/10 failed at the upstream

| event | queued | final status | message_id / error |
| --- | --- | --- | --- |
| order_new | 1 | **sent** (retry after an upstream timeout) | 52213 |
| order_status | 1 | **sent** | 52207 |
| order_note | 1 | **sent** | 52208 |
| low_stock | 1 | **sent** | 52209 |
| out_of_stock | 1 | **sent** | 52210 |
| post_published | 1 | **sent** | 52211 |
| customer_invoice | 1 | failed (2 attempts) | `cURL error 28: Operation timed out after 30001 milliseconds` |
| product_published | 1 | failed (2 attempts) | same upstream 30 s timeout |
| user_register | 1 | failed (2 attempts) | same upstream 30 s timeout |
| failed_login | 1 | failed (2 attempts) | same upstream 30 s timeout |

The eitaa upstream was intermittent throughout the task: `getDialogs`/`getMe` timed out repeatedly; the first batch sent 5 messages then timed out; `order_new` timed out on the first attempt and succeeded on retry (log #91, message 52213); the remaining 4 events each queued successfully and were sent by `Queue::process()` but the upstream `sendMessage` did not answer within 30 s on either attempt. They were not re-sent through another account because chat `4201499` belongs to the eitaa DM and another platform cannot deliver to it. Evidence rows: `wp_uniom_connect_log` ids 80–95, `wp_uniom_connect_queue` ids 54–64 (queue pending = 0, failed = 5: ids 54, 61–64).

### State restored
- `unium_connect_settings` option rewritten from the pre-task snapshot and verified `identical=yes` (events unchanged; also reverted runtime `accounts[*].last_seen`/`last_sync` timestamps written by the API probes).
- Queue has no pending rows. Test log rows (80–95) and failed queue rows (54, 61–64) were left as evidence (they are history, not settings).
- `debug.log`: **148 lines before and after**, md5 `31f9ba01c8f11c207a3f7184ef9c9d17` unchanged.

---

## 5. Tests run

- `docker exec uniom-cli php -l …/class-unium-admin.php` → No syntax errors; `class-unium-api.php` → No syntax errors; `class-unium-woo.php` → No syntax errors.
- `node --check admin/js/uniom-admin.js` → exit 0.
- Placeholder `wp eval-file`: matrix above, unresolved tokens 0, notices `[]`.
- Picker `wp eval-file` timing (before/after) + browser probe `ui3-picker.js` (cold 4996 ms / cached 10 ms / cached-while-slow 77 ms / default error 8258 ms).
- Event self-test `wp eval-file` (dispatch + real queue worker + log check + restore check).
- Live render all 5 tabs (`ui3-verify.js`, fa-IR, 1440): no critical error, active tab correct on each, no application console errors / pageerrors (only `https://stats.wp.com/w.js` connection refused — WordPress core stats beacon, no egress — and one favicon 404), horizontal overflow 0 on every tab, `tab=dashboard` lands on `tab=overview`. Result JSON: `ui-experiments/real-ui/scripts/ui3-run.json`.
- Screenshot: `ui-experiments/real-ui/fa/dashboard__1440.png`.

---

## 6. Concerns / what could not be verified

1. **4 of 10 self-test events did not land** because the eitaa upstream timed out at 30 s on both attempts (`customer_invoice`, `product_published`, `user_register`, `failed_login`). They were queued and dispatched correctly and appear in the log/queue with the timeout error; delivery itself could not be confirmed. The 6 that landed confirm the full path works end-to-end.
2. **`shipping_method` and customer `note` are empty on this test shop** because none of the existing orders has a shipping line or customer note; both are read from real Woo fields and verified with an override test. `low_stock`'s `stock_quantity` is empty because product #23 has unmanaged stock.
3. **Picker timeout trade-off:** rubika answered in 5.9–7.6 s in these runs, close to the 8 s ceiling; a slower-but-alive platform may now show the error text instead of waiting. That is the intended trade-off of the brief; the default sync path (`Directory::sync`) keeps 25 s/2 retries.
4. **Dashboard verbatim vs UI-2:** the old dashboard is restored with the two UI-2 corrections (short phone, sender lines) kept; if "exactly" means dropping those too, they are two small blocks in `render_dashboard()`.
5. **Earlier-phase KPI probes** (`ui1-kpi.js`, `ui1-measure.js`, `ui2-*.js` `kpiFoot`) no longer match the Dashboard tab by design; they were not edited.
6. **Uncommitted pre-existing changes** in `class-unium-api.php` (one-line `short_phone()` improvement) were left uncommitted; only this task's hunk was staged via `git apply --cached`.
7. The picker cache transient (`unium_connect_dialogs_cache`) now contains the entries fetched during the timing probes (cache only, 5 min TTL); the settings option was restored byte-identically.

# REPORT — UI-2: phone display, sender labels, chat picker rewrite, per-event sender, caching

Branch `feat/ui-final`, based on `f29d474`.

| commit | message |
| --- | --- |
| `9b1e262` | feat(events): per-event sender account resolved through Events::credential_for() |
| `ac40d17` | fix(ui): short phone display, sender labels, chat picker rewrite with per-account caching |

`git show --stat`:

```
9b1e262  includes/class-unium-content.php  | 14 +++-
         includes/class-unium-events.php   | 25 ++++-
         includes/class-unium-settings.php | 21 +++-
ac40d17  admin/css/uniom-admin.css                 | 240 ++++++-   (includes ~135 lines of the earlier uncommitted font work)
         admin/js/uniom-admin.js                   | 336 ++++++-
         includes/class-unium-accounts.php         |  67 ++-
         includes/class-unium-admin.php            | 299 +++++--
         includes/class-unium-api.php              |  29 ++
         includes/class-unium-directory.php        |  62 ++-
         includes/class-unium-reports.php          |   2 +-
         includes/class-unium-wizard.php           |   4 +
         includes/class-unium-woo.php              |   2 +-
         languages/uniom-connect-fa_IR.mo          | Bin 77663 -> 77976
         languages/uniom-connect-fa_IR.po          |  12 +
```

`admin/css/uniom-admin.css` and `includes/class-unium-events.php` were already dirty in the working tree
before this task (font layering in CSS; an earlier `record_outbound(..., 'notification')` call in
`deliver_now`). Both files had to be edited, so those pre-existing lines are
carried into the commits; nothing was reverted. All other files were clean before this task.

---

## 1. Helpers (signatures)

`includes/class-unium-api.php`

- `Uniom_Connect_Api::short_phone( $raw )` (line 923) — trims, keeps digits only, drops `0098` / `98` (when longer than 10 digits), ltrims `0`, returns `'0' . first-three . '…'`; `''` when no digit. Display only, never used for sending/matching.
  - `+989026619759` → `0902…`, `00989356557861` → `0935…`, `09123456789` → `0912…`, `''` → `''`.

`includes/class-unium-accounts.php`

- `Uniom_Connect_Accounts::senders()` (78) — views that are `is_active` and `has_key` (the accounts the plugin already treats as ready to send).
- `Uniom_Connect_Accounts::platform_short_label( $platform )` (94) — `ایتا`, `بله`, `سروش‌پلاس`, `تلگرام`, `روبیکا`, `واتساپ`…
- `Uniom_Connect_Accounts::sender_handle( $view )` (115) — stored `identity_name` (e.g. `@uniom_store`, `DM`), else the short phone `0902…`.
- `Uniom_Connect_Accounts::sender_label( $view )` (129) — `"{platform} — {handle}"` e.g. `ایتا — DM`.
- `views()['phone_masked']` (45) now uses `short_phone()`.

`includes/class-unium-events.php`

- `Uniom_Connect_Events::credential_for( $event )` (185) — accepts an event key or its config array; returns `account > 0 ? account : get_default_credential_id()`. Used in `dispatch()` (51), `deliver_now()` (151, only when no explicit credential was passed) and `Uniom_Connect_Content` (98, 161, 186).

`includes/class-unium-directory.php`

- `Uniom_Connect_Directory::access_map( $credential_id )` (203) — now memoised (see §3).
- `Uniom_Connect_Directory::forget_caches( $credential_id = 0 )` (239) — drops dialogs + ownership entries of one account, or all when `0`.

`includes/class-unium-admin.php`

- `cached_dialogs( $cred )` (2656), `query_dialogs( $cred, $query )` (2689), `raw_dialogs( $cred, $query )` (2702), `build_dialog_rows( $dialogs, $cred )` (2718) — private helpers behind `ajax_dialogs()` (2604).
- `default_sender_label()` (1036), `chat_accounts()` (1046), `render_event_sender( $event_key, $selected, $senders, $default_label )` (1732).

`includes/class-unium-settings.php`

- `event_schema()/get_event()/sanitize()` carry `events[event]['account']` (int; `0` = inherit default; missing in an old payload = `0`). Defaults loop sets `account => 0` (108); `get_event()` normalises to `max(0, int)` (371); `sanitize()` reads it at 1052 and writes it in both the dual branch (1077) and the normal branch (1091).
- `forget_picker_caches( $id )` (690) is called from `save_account()` (account add/update) and `delete_account()`.

`admin/js/uniom-admin.js`

- `ChatPicker` (469): `credentialFor` (521), `fetch` (540), `prefetchAll` (561), `show` (577), `close` (611), `filtered` (645), `render` (661), `key` (700), `reset` (729), `decorateChips` (738).
- `Events.init` binds `.uniom-event-sender select` change → `ChatPicker.reset()` (862); the save payload regex accepts `account` (in the `$`-anchored field regex).

---

## 2. Behaviour

### Phone display
- Connection card "Uniom account" → `short_phone( account_phone )` (`class-unium-admin.php:1681`).
- Header sender chip handle → `views()['phone_masked']` is now `0902…`-style (also used by the wizard accounts list, inbox filter labels and the Settings accounts cards).
- Usage card account rows (`ajax_usage`, `class-unium-admin.php:3055`), Reports phone recipients (`class-unium-reports.php:305`, was `mask_phone`), order metabox receipt code (`class-unium-woo.php:551`, was `mask_secret`). No other `mask_secret()` call received a phone-shaped value.
- Stored values untouched (`account_phone`, `accounts[*]['phone']` unchanged).

### Sender lines
- Usage & billing card: `<p class="uniom-muted uniom-sender-line" data-usage-sender>` = `Sending from %s` → `ارسال از ایتا — DM` (the default account's `sender_label`, also when several accounts exist).
- Send-a-test-message card: `This message is sent from the default account: %s` → `این پیام از حساب پیش‌فرض ارسال می‌شود: ایتا — DM`.
- The Accounts KPI foot reuses the same label (`ارسال از ایتا — DM`).

New fa_IR entries (appended, `.mo` recompiled): `This message is sent from the default account: %s`, `Default (%s)`, `Sender account`, `Unknown account.` (`Private`, `Group`, `Channel`, `Sending from %s`, `Default account` already existed). `ar.po` untouched.

### Chat picker
- **All accounts / sender selection.** `unium_dialogs` accepts `credential_id`; rows carry `credential_id, platform, account_name, account_handle, account_label`. Each row shows the platform icon (pastel keyed by `data-platform` via CSS in `uniom-admin.css:788`), title, type chip (`شخصی/گروه/کانال`) and the account handle. Ink is `#101828`, secondary text `#344054`.
- **Local search.** Rows are memoised per credential in `ChatPicker.memo`; `focus` and every `input` re-render from the memo — no request per keystroke, matches title/name/username/account/id case-insensitively.
- **First open.** `show()` fires `prefetchAll()` (one `unium_dialogs` per enabled account + default, in parallel) and renders the picker's own credential sheet when it resolves. Second open renders synchronously from `ChatPicker.memo` — no loading text, no request.
- **Dismiss.** Esc (document-level when open) closes and returns focus to the search box; mousedown outside the open picker closes; selecting an item closes the list (and keeps focus in the search box without reopening); Tab closes.
- **Keyboard.** ArrowUp/ArrowDown move `.is-active` (wraps, scrolls into view), Enter triggers the active row.
- **Ownership.** The server flags `access` using `access_map( $credential_id )` of the *requested* account; the client hides `type === 'channel' && access === false` rows. Groups/private always shown.
- **Chips.** Each chip carries `data-platform` + the platform icon (icon/colour of the account the chat belongs to). Chips restored from a saved event get decorated as soon as that sender's list is available.
- **Per-event sender.** Every event editor (dual included) has `events[key][account]` (`حساب فرستنده`): `پیش‌فرض (ایتا — DM)` = 0 plus every `senders()` account. With the inherit option the picker shows the default account's chats; with a concrete account only that account's chats. Changing the select redraws the chips and refreshes the open list. Existing chips are kept (only the option list follows the new sender).

### Per-event dispatch
`dispatch()` and `deliver_now()` resolve via `credential_for()`; the content announcer (`post_published`, `product_published`, edit-sync and delete) also sends with the event's account and logs `credential_id`/`platform`.

---

## 3. Cache keys, TTL, invalidation

| what | key | TTL | written | invalidated |
| --- | --- | --- | --- | --- |
| dialogs per credential | transient `unium_connect_dialogs_cache` = `[ credId => [fetched_at, dialogs[]] ]` | 300 s (`Directory::CACHE_TTL`) | `Admin::cached_dialogs()` after a successful `get_dialogs()` (re-reads the transient right before writing so parallel first-open requests don't drop a sibling) | `Directory::sync()` end (`class-unium-directory.php:544`), `Directory::forget_caches($id)` / `(0)`, called from `Settings::save_account()`, `Settings::delete_account()`, `Accounts::remove()`, `ajax_inbox_sync` ("Sync now"/poll loop handler, `class-unium-wizard.php:1827`) |
| ownership map per credential | transient `unium_connect_access_maps` = `[ credId => map ]` | 300 s | `Directory::access_map()` | same `forget_caches()` calls as above |
| chat label index | transient `unium_connect_chat_index` (existing) | 12 h (unchanged) | `Events::cache_chat_index()` — now merges into the existing index so labels of every account accumulate | unchanged |
| dialogs per credential (browser) | `ChatPicker.memo[credId]` | page lifetime | on first successful `unium_dialogs` response | page reload |

`query`-filtered legacy calls (`unium_dialogs` with `query`) bypass the cache and store nothing.

---

## 4. Tests — command and result

Environment: Docker `uniom-cli` / `uniom-wp` up; `php -l` run inside `uniom-cli` (the host has no PHP); plugin bind-mounted read-only.

### 4.1 Syntax
- `docker exec uniom-cli php -l …/includes/class-unium-{api,accounts,directory,settings,events,content,admin,wizard,reports,woo}.php` → `No syntax errors detected` for all ten (after every edit, last run after the final edit).
- `node --check admin/js/uniom-admin.js` → exit 0.

### 4.2 `wp eval` proof (events)
Probe script (temporary, removed afterwards) run via `docker exec uniom-cli wp eval-file …`:

```
default_id=3545
credential_for(order_new) unset=3545
saved order_new: account=3887 enabled=true mode=both chats=-1001234567890,5550001 template_same=1
credential_for(order_new) set=3887
saved order_status: account=4131 mode=both statuses=completed,cancelled
credential_for(order_status) set=4131
old-payload order_new: account=0 mode=channel chats=1
credential_for(order_new) after legacy=3545
restored=1
```
(Through `Uniom_Connect_Settings::sanitize()` + `set()`, i.e. the real save path; the exact original option was written back and `get_option` compared byte-for-byte.)

Translation + helper probe:
```
Sender account = Sender account ... (CLI locale is en_US; forced fa_IR load:)
forced: حساب فرستنده / ارسال از %s
short_phone(+989026619759) = 0902…
short_phone(00989356557861) = 0935…
short_phone(09123456789) = 0912…
short_phone(empty) = []
views3545 phone_masked = 0902…
sender_label(3545) = ایتا — DM
senders = 3887:تلگرام — DM,4131:سروش‌پلاس — DM,4130:روبیکا — سید رضا نریمانی,4129:بله — AbM,3545:ایتا — DM
```

Cache invalidation probe (`wp eval-file`, seeded transients):
```
seed      : dialogs=4100,4130,4129 maps=4100,4130,4129
forget4130: dialogs=4100,4129 maps=4100,4129
save4129  : dialogs=4100 maps=4100
forgetAll : dialogs=none maps=none
```

### 4.3 Live browser (Playwright-core, Chrome, fa-IR, admin/admin)

Scripts (kept): `ui-experiments/real-ui/scripts/ui2-test.js`, `ui2-smoke.js`
(`NODE_PATH=<rtlb node_modules> node scripts/ui2-test.js`). Screenshots `ui-experiments/real-ui/_ui2-picker-open.png`, `_ui2-picker-bale.png`, `_ui2-overview.png`.

**Test setup, and how it was undone.** Upstream `getMe/getDialogs` for three of the five accounts (eitaa 3545, telegram 3887, soroushplus 4131) timed out from this machine during the test window (bogus-token and root-URL requests answered in ~1 s, so the API host was up; those platforms were not answering within 25–44 s). Rubika (4130) and Bale (4129) answered in 2–6 s. Therefore:
- The stored settings option was snapshotted with `wp eval-file` (base64 file, `docker cp` into `uniom-cli:/tmp`).
- The **default account was temporarily switched 4130 (rubika)** with `Uniom_Connect_Settings::set_default_account(4130)` so the default-sender paths could be exercised against a responsive platform; then restored.
- For 4129 (bale), one real channel (`Uniom Connect Test Channel`, key `99806614`) was temporarily marked non-owned in the `unium_connect_access_maps` transient (the directory DB keeps only owned channels after sync, so a natural deny row does not exist); the dialogs cache was cleared.
- After the run the snapshot was written back and compared: `restored=identical`, fresh process: `default=3545`, `order_new.account=0`, `chats=[]`, raw stored event unchanged, `credential_for('order_new')=3545`, both new transients deleted (`dialogs_cache_keys: null`, `access_map_keys: null`).
- No test message was sent; `unium_test_send` / `unium_inbox_reply` were never clicked.
- `debug.log` line count: `148` before the task and `148` after all runs.

Result (`ui2-test.json`):

| # | check | observed |
| --- | --- | --- |
| 3a | first focus, cold cache | list appeared in **3931 ms**; **5** `unium_dialogs` requests fired in parallel (`credential_id=3887,4131,4130,4129,3545`); 50 rows rendered (all `data-platform="rubika"`, icon `assets/icons/rubika.png`, type `شخصی`, account `سید رضا نریمانی`, bg `rgb(243,232,255)` = `#f3e8ff`, ink `rgb(16,24,40)`); type chip bg `rgba(255,255,255,0.72)` |
| 3a | second focus | list visible with **50 options**, no "loading" text, **14 ms**, **0** new requests |
| 3a | typing filters locally | `"uniom"` → 2 of 50 rows (`Uniom Connect Test Channel`, `Uniom Connect Test Group`), all match, **0** requests; `"zzzz-no-such-chat"` → `گفت‌وگویی یافت نشد` |
| 3a | ArrowDown + Enter | first row got `.is-active` (`سید رضا نریمانی`), Enter added a chip (`data-chat-id=788588935`, `data-platform="rubika"`, icon present, bg `rgb(243,232,255)`), results hidden; chip × removes it |
| 3a | Esc | list hidden, `document.activeElement` is the search input |
| 3a | outside click | neutral page click → list hidden (an earlier neutral click also closed it while the event editor stayed open) |
| 3b | sender → 4129 (bale) | picker shows 50 rows, platforms `["bale"]` only, account `AbM` on every row, bg `rgb(234,250,241)` = `#eafaf1`, icon present; types `کانال 3 / گروه 8 / شخصی 39` |
| 3b | channel ownership | searching the fabricated non-owned channel `Uniom Connect Test Channel` → **0** rows; an owned channel `اخبار ایران و جهان` → shown |
| 3b | save | Save notifications → status `ذخیره شد`; stored `order_new = {enabled:true, mode:"both", chats:["-1001704348075"], account:4129, template unchanged}`; `order_status.account=0`, mode/statuses/templates intact |
| 4c | phones | header chip handle `0935…`; Connection card `حساب یونیوم 0935…`; `/\+98|0098|9891\d{6}|9893\d{6}|9890\d{6}/` in page text → **no match**; phone tokens found `0935…`, `0902…` |
| 4d | sender lines | usage: `ارسال از روبیکا — سید رضا نریمانی`; test card: `این پیام از حساب پیش‌فرض ارسال می‌شود: روبیکا — سید رضا نریمانی`; KPI foot `ارسال از روبیکا — سید رضا نریمانی` |
| 4 | regression | Overview, Notifications, Settings render (no `critical error`), Settings has `#uniom-accounts` + `#uniom-delivery`; overview 1440/390, events 390, settings 390 → horizontal overflow **0**; test-chat select populated with live default-account dialogs |
| 4 | console | only `https://stats.wp.com/w.js` `ERR_CONNECTION_REFUSED` (WordPress core stats beacon, no egress) and the favicon 404; `pageerror` none — `failedUrls` lists only `stats.wp.com` |

`wp eval` state snapshot taken right after the browser run confirmed the UI save (`stored order_new.account=4129`, chats `["-1001704348075"]`) and that `dialogs_cache` held the entries merged by the parallel first open.

---

## 5. What could not be verified, and why

- **Live `getDialogs` for eitaa / telegram / soroushplus.** Upstream timed out for those three platforms throughout the test window (see above). Caching/invalidation/UI were exercised against the two responsive platforms (rubika default, bale non-default). The hanging platforms did fire their `unium_dialogs` requests in the 5-way parallel first open and would have populated the same cache on success; their failure path (error text in the list) was not separately screenshotted.
- **A naturally non-owned channel.** After a completed directory sync the directory table only keeps owned groups/channels, so no live dialogs responded with an `access=false` channel; the hide path was verified with one temporary fabricated deny entry (removed; transient cleared). The server logic that produces `access=false` is the pre-existing `member_status` check, moved to run per requested credential.
- **Directory sync end-to-end invalidation.** `Directory::sync()` cannot complete while three platforms time out; the added `forget_caches()` call sits immediately before its `return`, and `forget_caches()` itself was verified directly (probe in §4.2). Manual "Sync now" (`ajax_directory_sync`) calls `Directory::sync()`.
- **A second account's handle in the picker rows.** This store has no `@username` stored on accounts (`identity_name` is `DM`, `سید رضا نریمانی`, `AbM`), so rows show the short name rather than `@handle`. Code prefers `@username` when it is the stored identity.
- **The test ran with the default temporarily set to rubika** (restored; verified identical) because the real default (eitaa) was unreachable.
- **Uncommitted `admin/css/uniom-admin.css` font work**: my commit includes the earlier phase's font-face/layering lines that were already in the file.

---

## 6. Concerns

1. **Parallel first-open against a slow platform.** `prefetchAll()` fires one `getDialogs` per enabled account at once; `get_dialogs()` keeps its pre-existing `timeout 25, retries 2` policy, so a dead platform keeps one request (and one Apache worker) busy for up to ~75 s and records circuit-breaker failures on that account. A failed fetch is not cached, so the next page load retries. Consider lowering `retries` for `getDialogs` (or not prefetching non-default accounts) if platforms are often unreachable.
2. **One transient array + parallel writes.** Writes re-read the transient immediately before `set_transient()`, which removes the practical race; a sub-millisecond simultaneous finish could still drop a sibling entry (worst case: one extra fetch next page load, never stale data).
3. **Inbox poll clears the picker caches on every Inbox open** (`ajax_inbox_sync`, requested "Sync conversations now" invalidation). Opening the Inbox then the Notifications tab refetches dialogs once.
4. **Old event payloads without `account` reset it to `0`** (inherit default), per the brief's "missing = 0". Only the bundled events form saves events.
5. **Chips are not pruned when the event sender changes.** Only the option list follows the new sender; a chip picked from another account stays until removed. `collect()` still saves it, and the dispatch will try that chat id with the chosen sender.
6. **Usage API already returns short phones** (`0935…`, sometimes with trailing digits like `0935…20`); `short_phone()` runs on that value too and shortens it to `0935…` (display only, harmless).
7. **Upstream flakiness during the task**: eitaa/telegram/soroushplus calls were timing out; nothing in the plugin was changed to mask that.

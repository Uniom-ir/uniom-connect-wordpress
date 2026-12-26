# Changelog

## Unreleased

## 2.4.1

### Fixed
- API base URL guard now allows loopback `http://127.0.0.1` / `localhost` (local dev/testing) while still blocking private/reserved hosts and non-HTTPS public hosts (SSRF guard preserved).
- Inbox thread list query made portable for WordPress SQLite integration (removed MySQL-only `LPAD`/`SUBSTRING_INDEX`/`GROUP_CONCAT ... SEPARATOR` usage that crashed the threads AJAX on SQLite).

### Changed
- Removed leftover `ui-experiments/` dev scripts/artifacts from the plugin branch.
- Bumped plugin version to 2.4.1.

### Added
- Reports tab replaces the old Logs tab. One audit view over everything the plugin sent or received: system notifications, manual sends and incoming replies, merged at query time from the log, queue and inbox tables (no data migration).
- Filter bar: date range (24h / 7 / 30 / 90 days / all time), source, direction, status, event, account and text search.
- KPI strip (delivered, failed, in queue, canceled, received, success rate) plus "by account" and "by event" breakdown tables.
- Row actions: retry a failed send, cancel a pending queued message, open the conversation in the Inbox, export the filtered list to CSV.
- Inbox rows now record where they came from (`origin` column): plugin notifications are tagged so the report never shows them twice.
- Persian translation for the new strings.

### Changed
- The old Logs tab is gone; `tab=logs` links redirect to `tab=reports` and the dashboard notice points to the new tab.
- `Queue::retry()` refuses done or in-flight rows, and the new `Queue::cancel()` only touches rows a worker has not claimed yet.

## 2.4.0

WooCommerce outbound release pass — customer lifecycle notifications and delivery correctness, verified live on WordPress 7.1 / WooCommerce 11.3.

### Added
- Customer lifecycle notifications: payment receipt, "completed & shipped", cancelled and refunded. The shop picks which statuses reach the customer.
- Order status now carries two templates: a customer copy (no admin link) on top, and a team copy (with the order edit link and chat picker) added below via "+".
- `{status_message}` placeholder renders a friendly customer phrase per order status (completed → "تکمیل و ارسال شد", cancelled → "لغو شد", refunded → "عودت داده شد", …).
- Customer-facing receipt and status templates default to Persian.

### Fixed
- Editing an existing order no longer fires a fake "new order" alert. Order creation is marked separately (`woocommerce_new_order`) so the admin-save hook can tell creation from a later edit.
- A refused dispatch (account not ready / no API key) is now logged as `failed` and stays retryable, instead of being counted as queued and latching the dedupe window — no silently lost alerts.
- Redirect-gateway callbacks no longer double-message the customer: the receipt suppression window lives on the order (`_unium_customer_dm_at`), not on `did_action()` within a single request.
- The payment receipt fires only on the transition that actually completes payment (pending/on-hold/failed → processing/completed), not again on the later processing → completed shipping step.
- Finishing the wizard with an empty chat picker no longer wipes the configured team chats; the posted list is unslashed and the existing list is preserved when empty.
- A single (already-default) messenger account can continue through the wizard via a "Continue with this account" button instead of dead-ending on step 3.

### Changed
- `order_new` defaults to team-only (channel); the customer receives the payment receipt instead of a duplicate "new order" DM.
- Tested up to WooCommerce 11.3.

## 2.3.1

Messaging polish for the inbox.

### Added
- Advanced → "Inbox display" toggle to hide the messenger/account line under conversations.

### Improved
- Cleaner conversation lines: the messenger name is no longer repeated and the type text is gone (the icon shows it).
- Messenger-style message times (HH:MM) with a day separator; the year shows only for older messages.
- The Inbox tab unread counter is now deep blue.

### Fixed
- The logs "To" column shows a readable name, a kind chip (customer/group/channel/private) and the chat id.
- Received message text is kept forever by default (no 30-day cleanup).

## 2.3.0

Inbox redesign and Telegram forum topics.

### Added
- Redesigned Inbox: chat-type icons and filters (private, groups, channels), account and messenger filters in one toolbar, unread-only view and search.
- Telegram forum topics (subgroups): pick a topic, read its messages and reply into the right topic; "All messages" shows the whole group.

### Improved
- "Receiving replies" settings moved to Advanced; the Inbox shows the current receive mode with a link to change it.
- Channels are read-only in the Inbox (post from the messenger app); accounts without an API key show a clear notice.
- Taller message panel, friendlier empty states and Persian translations for the new Inbox.

## 2.2.0

Multi-account release.

### Added
- One inbox for every linked account: filter by account or messenger and see unread counts per account.
- Every linked account can have its own API key; keys can be enabled one by one or all at once on the Accounts tab.
- Replies, queued messages and logs remember which account sent or received the message.
- Webhooks are set per account; old single-account installs upgrade automatically.

### Improved
- Persian translations for the new inbox and accounts screens.

## 2.1.1

Visual & correctness pass, verified live on WordPress 7.1 (English + Persian/RTL).

### Fixed
- RTL/bidi rendering: timestamps ("2026-10-29 04:19:38" no longer shows as "04:19:38 2026-10-29"), usage numbers ("605 / 3000" no longer flips to "3000 / 605") and masked phone numbers (the leading "+" no longer jumps to the wrong end) via `unicode-bidi: plaintext` isolation.
- Inbox: opening a conversation stamped the site-wide unread total onto every thread badge; now only the tab badge updates and the opened thread's badge clears.
- Dashboard/Advanced grids: cards now balance in 2 columns (no lone orphan card in a second row); the four "Today" stat boxes fit one row.
- Accounts: linked accounts show the localized platform name ("بله (Bale)") instead of the raw backend label ("بله-حساب").
- "Link another messenger account" header chip no longer stretches across the full card width.

### Security
- API base URL now rejects localhost/loopback, private and reserved IP ranges and internal-looking hostnames (SSRF guard on the admin-configurable endpoint).

### Added
- "Delete data on uninstall" option in Advanced → Connection management, activating the previously dead uninstall cleanup switch.

## 2.1.0

Brand & UI accuracy pass - the plugin now ships and uses the official brand assets.

### Added
- Official Uniom logo (assets/uniom-logo.svg, the same mark as the dashboard favicon) on the admin header, wizard header and the WP admin menu icon.
- Official messenger logos bundled from the Uniom dashboard asset set: Eitaa, Bale, SoroushPlus, Telegram, Rubika, WhatsApp, Instagram (assets/icons/).
- Account cards now show the real messenger logo on a white chip; platforms without an official icon keep the brand-colored initial badge.
- Link-form header shows the chosen messenger's logo; usage tables show a per-account logo.
- Name resolver accepts every spelling the Uniom dashboard accepts (e.g. soroush_plus, SoroushPlus, splus).

### Changed
- Replaced the CSS-drawn placeholder logo with the official mark everywhere.

## 2.0.0

Major rewrite — setup wizard, account management, inbox, usage panel, background queue.

### Added
- 5-step setup wizard: phone+OTP login, automatic PAT creation, credential picker, automatic API-key minting, target/test step (or paste a PAT / bare API key).
- Accounts manager: list, link (OTP / bot token / WhatsApp pair-code / QR), test, unlink messenger accounts.
- Usage & billing dashboard: plan, monthly quota + progress, sent/received, wallet, per-account usage (fetched in parallel, cached 5 min).
- Delivery modes per event: off / team chats / customer private / both.
- Inbox: webhook (REST route with path secret + header token) and polling modes; reply from wp-admin; unread badges.
- Background queue with exponential-backoff retries, atomic cross-engine worker locks (locks table), circuit breaker, stale-lock recovery.
- Message logs with filters, search, pagination and one-click retry.
- Placeholder picker chips per event context; chat picker with live dialog search.
- Persian (224/224) and Arabic translations; RTL-native UI.

### Fixed
- Checkout no longer blocks on the messenger API (async queue).
- Duplicate customer messages on checkout-completion transitions.
- Retry logic evaluated after the ok flag (throttles were never retried).
- link_preview_options double-encoding.
- Customer values are HTML-escaped in templates (markup injection impossible).
- editMessageText keeps HTML formatting on announcement edits.
- Timezone-consistent queue scheduling.
- Uninstall cleans all tables (incl. locks) + HPOS meta.

### Security
- PAT & API key encrypted at rest (AES-256-GCM, salt-derived key).
- Credential AJAX responses whitelisted + phones masked.
- HTTPS-only API base; nonces + capability checks on all 26 AJAX handlers.

## 1.0.0
Initial release.

# Changelog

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

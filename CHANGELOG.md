# Changelog

## 3.1.0

Post & Product Channel Publishing release with a full editor sidebar metabox, list table bulk/quick actions, multi-channel broadcast ChatPicker, multipart featured image uploads, deferred publish timing, multi-account channel message sync, and updated `fa_IR`/`ar` translations.

### Added
- **Post & Product editor sidebar metabox (`Uniom Channel`)**: Auto-send toggle on drafts, one-shot "Send/Resend to channel when updating" checkbox on already-published items, sending account & multi-channel ChatPicker with dialog browser, attach featured image toggle, custom message override, live Preview bubble, 1-click Send/Resend, Update in channel, and inline 2-step Remove.
- **List table actions & status column**: Bulk Action (**Send to Uniom channel**), Quick Row Action (**Send to channel** with immediate delivery), and a Channel status column badge on Posts and Products screens.
- **Multi-channel broadcast picker & Dashboard strip**: Multi-channel **Default broadcast channels** ChatPicker in Notifications and Setup Wizard Step 3 (with channel-first sorting and empty-list clearing), a Channel Publishing quick strip on the Dashboard, and reordered **Channel Publishing (Posts & Products)** group.
- **Updated translations**: Re-extracted clean `.pot` (0 bogus `msgctxt`) and completed Persian (`fa_IR`) and Arabic (`ar`) catalogs (759/759 strings each, 0 fuzzy, 0 untranslated; compiled `.mo` verified with `msgfmt -c`).

### Changed
- **`product_published` enabled by default**: New installs broadcast newly published WooCommerce products once default channels are configured.
- **Documentation**: Updated `readme.txt` (`Stable tag: 3.1.0`), `README.md`, and `CHANGELOG.md` for `uniom-connect-3.1.0.zip`.

### Fixed
- **Deferred publish timing**: `shutdown` publish deferral resolves race conditions with WooCommerce price/SKU/stock metadata and Gutenberg featured images.
- **Featured image delivery & caption safety**: Multipart local `sendPhoto` uploads with URL and text-only fallback, plus HTML-safe mbstring-free `safe_caption()` enforcing the <=1024 character limit.
- **Multi-account sync & dedupe**: `_uniom_connect_channel_messages` map keyed by `cred_id:chat_id`, `sync_edits` guard on automatic trash deletion, and empty-string deduplication bugfix.

## 3.0.0

Major release upgrading Uniom Connect with a 3-step setup wizard, Odoo-inspired 3-pane inbox, 9 supported platforms, separate team/customer templates, Block Checkout opt-in, Jalali dates, form triggers, storefront widget, and rebuilt `fa_IR`/`ar` translations.

### Added
- **3-step setup wizard**: Select Iran (`https://api.uniom.ir`), International (`https://api.uniomi.ir`), or a validated custom HTTPS gateway before login; phone + SMS OTP with collision-safe PAT creation or direct PAT paste; dynamic platform discovery with OTP + 2FA, bot/access token, QR code, pairing code, and browser authorization flows.
- **9 platforms + 5 bot variants**: Full support and official icons for Eitaa, Bale, Soroush+, Rubika, Telegram, WhatsApp, Instagram, Basalam, Virasty, Telegram Bot, Bale Bot, Rubika Bot, Soroush+ Bot, and Basalam Bot.
- **Multi-account routing and controls**: Link multiple accounts, pause/resume daily connection fees, re-authenticate expired sessions, set defaults, route events per account, and inspect per-account usage and connection costs.
- **Odoo-inspired 3-pane Inbox**: Account filter, category tabs (All, Direct, Groups, Channels, Bots, Unread, Archived), drafts, 5-tab global search (chats, messages, files, links, media), in-chat search, audio waveforms with playback speed, PDF and image preview, reply/edit/delete/forward/pin/react/polls, drag-and-drop attachments, quick replies, light/dark/auto themes, wallpapers, and a WooCommerce customer & order drawer.
- **Separate team and customer templates**: Distinct editable templates per audience with placeholder chips, dry-run preview, inline button options, and WooCommerce per-status overrides (pending, processing, on hold, completed, cancelled, refunded).
- **WooCommerce enhancements**: Classic and Block Checkout (`cart_checkout_blocks`) opt-in checkbox, product block editor compatibility, order tracking code and carrier metabox (Iran Post, Tipax, Chapar, Mahex, Courier) with instant AJAX send, separate customer vs. private staff notes, back-in-stock alerts, and product price/stock edit sync.
- **Form integrations**: Contact Form 7, WPForms, Gravity Forms, and Elementor Pro Forms notification triggers.
- **Optional storefront floating widget**: Configurable position, accent color, greeting, and messenger links; disabled by default with zero frontend CSS/JS loaded when off.
- **Jalali dates**: Automatic Solar Hijri formatting with Persian digits matched to Persian WordPress locales (Gregorian otherwise).
- **Complete translations**: Clean `.pot` extraction (no bogus `msgctxt`) and 100% translated Persian (`fa_IR`) and Arabic (`ar`) catalogs (681/681 strings each, 0 fuzzy, compiled `.mo` verified with `msgfmt -c`).

### Changed
- **Automatic v2.x migration**: One-time seamless migration from legacy `unium_connect_*` options, secrets, webhook path, update offset, and single templates into v3 `uniom_connect_*` structures (legacy hooks/accessors remain shimmed).
- **Webhook & polling**: Webhook endpoint under `uniom-connect/v1` with `X-Telegram-Bot-Api-Secret-Token` and `X-Uniom-Credential-Id` header checks; isolated 1-minute WP-Cron polling fallback.
- **Documentation**: Updated `readme.txt` (`Tested up to: 6.8`, `Requires at least: 5.8`, `Stable tag: 3.0.0`), `README.md`, and `CHANGELOG.md`.

### Security
- SSRF validation on custom gateway URLs and media proxy fetches.
- Raster-only avatar proxy (blocks SVG XSS).
- AES-256-GCM encryption for stored PAT and Bot API keys, plus nonces and capability checks across all AJAX endpoints.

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
- "Delete data on uninstall" option in Advanced -> Connection management, activating the previously dead uninstall cleanup switch.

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

Major rewrite - setup wizard, account management, inbox, usage panel, background queue.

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

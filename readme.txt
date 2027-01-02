=== Uniom Connect ===
Contributors: uniom
Tags: notifications, telegram, eitaa, bale, woocommerce, whatsapp, rtl, messenger
Requires at least: 5.8
Tested up to: 6.8
Requires PHP: 7.4
Stable tag: 3.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect WordPress and WooCommerce to Eitaa, Bale, Soroush+, Rubika, Telegram, WhatsApp, Instagram, Basalam, and Virasty through Uniom.

== Description ==

Uniom Connect links your WordPress site and WooCommerce store to the Uniom unified messaging platform. Send order alerts, tracking codes, stock updates, content announcements, and form submissions across 9 messengers, and reply to customer messages from a built-in inbox in wp-admin.

**9 supported platforms (plus bot variants)**

* Eitaa, Bale, Soroush+, Rubika, Telegram, WhatsApp, Instagram, Basalam, and Virasty through a single Uniom connection.
* Dedicated bot support for Telegram Bot, Bale Bot, Rubika Bot, Soroush+ Bot, and Basalam Bot.
* Reach customers directly by billing phone number without manually collecting chat IDs.

**3-step setup wizard**

1. Choose your gateway region (Iran: `https://api.uniom.ir`, International: `https://api.uniomi.ir`, or a validated custom HTTPS gateway) and sign in with your Uniom phone number (SMS OTP) or an existing Personal Access Token (PAT).
2. Pick an already connected account or link a new messenger using dynamic platform discovery (phone OTP with 2FA, bot or access token, QR code, pairing code, or browser authorization).
3. Optionally pick your default team chat destination and default broadcast channels for posts and products, then finish setup.

**Odoo-inspired 3-pane customer inbox**

* Full conversation list with account filter, category tabs (All, Direct, Groups, Channels, Bots, Unread, Archived), drafts, and unread badges.
* 5-tab global search across chats, messages, files, links, and media, plus in-chat search.
* Rich media rendering with audio waveform player and playback speed, inline PDF and image preview, polls, locations, contacts, stickers, and authenticated media/avatar proxying.
* Reply, edit, delete, forward, copy, pin, react, send silently, attach files via drag-and-drop, and insert quick replies or WooCommerce order summaries.
* Right-side WooCommerce customer and order drawer with total spent, order history, and tracking codes.
* Light/dark/auto themes, density options, custom wallpapers, and webhook (instant HTTPS) or polling (1-minute cron) receive modes.

**Post & product channel publishing**

* Editor sidebar metabox (**Uniom Channel**) with live Preview bubble, sending account & multi-channel ChatPicker (with dialog browser), featured image toggle, custom message override, and 1-click Send/Resend, Update in channel, and inline 2-step Remove.
* Auto-send toggle on drafts plus a one-shot "Send/Resend to channel when updating" checkbox on already-published posts and WooCommerce products.
* List table Bulk Action (**Send to Uniom channel**), Quick Row Action (**Send to channel** with immediate delivery), and Channel status column badge.
* Multi-channel **Default broadcast channels** ChatPicker in Notifications and Setup Wizard Step 3, plus a Channel Publishing quick strip on the Dashboard.
* Multipart local featured image upload with URL and text-only fallbacks, HTML-safe captions (<=1024 chars), deferred `shutdown` publish timing, and multi-account edit/delete sync.

**Notifications and templates**

* Separate Team and Customer message templates for every event, with click-to-insert placeholder chips and dry-run preview.
* WooCommerce per-status audience and template overrides for pending, processing, on hold, completed, cancelled, and refunded orders.
* Order tracking code and shipping carrier metabox (Iran Post, Tipax, Chapar, Mahex, Courier) with instant one-click sending.
* Classic and Block Checkout opt-in checkbox plus per-user opt-out in WordPress profiles.
* Separate customer notes and private staff notes, low-stock and out-of-stock alerts, back-in-stock channel announcements, and product price/stock edit sync.
* WordPress post and product channel announcements with featured images, inline buttons, and edit sync.
* Contact form notifications for Contact Form 7, WPForms, Gravity Forms, and Elementor Pro Forms.
* New user registration and repeated failed-login security alerts.
* Automatic Jalali (Solar Hijri) dates with Persian digits when using a Persian WordPress locale, and Gregorian otherwise.

**Storefront floating widget (optional)**

* Lightweight floating messenger button with configurable position, accent color, greeting, and platform links.
* Disabled by default; loads zero CSS or JS on the frontend when turned off.

**Reliability and compatibility**

* Asynchronous background queue with atomic cross-engine locks, exponential-backoff retries, circuit breaker, and message logs with filtering and one-click retry.
* Compatible with WooCommerce HPOS (custom order tables), Product Block Editor, and Cart/Checkout Blocks.
* Complete Persian (`fa_IR`) and Arabic (`ar`) translations (759/759 strings each, 0 fuzzy) with native RTL layouts.
* AES-256-GCM encryption for stored tokens, SSRF protection on custom gateway URLs, nonces and capability checks on every AJAX endpoint, and optional uninstall cleanup.

== Installation ==

1. Upload the `uniom-connect` folder to `/wp-content/plugins/`, or upload `uniom-connect-3.1.0.zip` via Plugins > Add New > Upload Plugin.
2. Activate the plugin.
3. Open **Uniom Connect** in wp-admin and follow the 3-step setup wizard.
4. Configure event templates and destinations under **Notifications**, and optionally enable the **Inbox** or storefront widget under **Settings**.

== Frequently Asked Questions ==

= Which gateway URL should I choose? =

Use `https://api.uniom.ir` for stores targeting Iran, `https://api.uniomi.ir` for international gateways, or enter a self-hosted HTTPS gateway URL. Localhost, private, and reserved hostnames are rejected for security.

= Do customers need to install anything? =

No. Uniom resolves the billing phone number to the customer's messenger account. In "Opt-in only" mode (recommended), checkout displays a consent checkbox on both classic and Block Checkout.

= Does sending notifications slow down checkout? =

No. All outgoing notifications are dispatched through an asynchronous background queue with retries and worker locks so checkout never waits on external API calls.

= Webhook or polling: which receive mode should I use? =

Use Webhook mode on publicly accessible HTTPS sites for instant message delivery. Use Polling mode on local development sites, staging environments, or hosts behind NAT/firewalls; it checks every minute via WP-Cron.

= Which messengers are supported? =

Eitaa, Bale, Soroush+, Rubika, Telegram, WhatsApp, Instagram, Basalam, and Virasty, plus bot variants for Telegram, Bale, Rubika, Soroush+, and Basalam.

= Is it compatible with WooCommerce HPOS and Block Checkout? =

Yes. Uniom Connect declares compatibility with `custom_order_tables` (HPOS), `product_block_editor`, and `cart_checkout_blocks`.

= What happens when I uninstall the plugin? =

By default, your data is preserved. Enable **Uninstall cleanup** under Settings > Danger Zone if you want all plugin settings, logs, inbox tables, and order metadata deleted on uninstall.

== Changelog ==

= 3.1.0 =
* New: Post & Product editor sidebar metabox (**Uniom Channel**) with auto-send toggle on drafts, one-shot "Send/Resend to channel when updating" checkbox on published items, sending account & multi-channel ChatPicker with dialog browser, attach featured image toggle, custom message override, live Preview bubble, 1-click Send/Resend, Update in channel, and inline 2-step Remove
* New: Posts & Products list table Bulk Action ("Send to Uniom channel"), Quick Row Action ("Send to channel" with immediate delivery), and Channel status column badge
* New: Multi-channel **Default broadcast channels** ChatPicker in Notifications and Setup Wizard Step 3 (channel-first sorting and empty-list clearing), Dashboard Channel Publishing quick strip, and reordered **Channel Publishing (Posts & Products)** group
* Changed: `product_published` event enabled by default
* Fix: Deferred `shutdown` publish timing resolves WooCommerce price/SKU/stock and Gutenberg featured-image race conditions
* Fix: Multipart local `sendPhoto` uploads with URL and text-only fallback, plus HTML-safe mbstring-free `safe_caption()` (<=1024 chars)
* Fix: Multi-account `_uniom_connect_channel_messages` map keying (`cred_id:chat_id`), `sync_edits` guard on automatic trash deletion, and empty-string dedupe bugfix
* Changed: Updated Persian (`fa_IR`) and Arabic (`ar`) translations to 759/759 strings (0 fuzzy, 0 untranslated)

= 3.0.0 =
* New: 3-step setup wizard with Iran (`api.uniom.ir`), International (`api.uniomi.ir`), and custom HTTPS gateway presets plus dynamic platform auth discovery (OTP + 2FA, bot/access token, QR, pairing code, browser login)
* New: Support for 9 platforms (Eitaa, Bale, Soroush+, Rubika, Telegram, WhatsApp, Instagram, Basalam, Virasty) and 5 bot variants, with official icons bundled
* New: Odoo-inspired 3-pane customer Inbox with 5-tab search, audio waveforms, PDF preview, polls, quick replies, reactions, forward/edit/delete/pin, themes, wallpapers, and WooCommerce customer/order drawer
* New: Separate team and customer message templates with dry-run preview and WooCommerce per-status overrides
* New: Classic and Block Checkout opt-in checkbox plus WooCommerce order tracking code and carrier metabox with instant send
* New: Automatic Jalali (Solar Hijri) date formatting matched to WordPress locale
* New: Optional lightweight storefront floating messenger widget (zero frontend assets when disabled)
* New: Contact Form 7, WPForms, Gravity Forms, and Elementor Pro Forms notifications
* New: Back-in-stock alerts, product price/stock edit sync, and separate customer vs private staff order notes
* New: Multi-account management (pause/resume daily billing, re-auth, per-event account routing, per-account usage & billing reports)
* New: Complete Persian (`fa_IR`) and Arabic (`ar`) translations (681/681 strings, 0 fuzzy) and full RTL support
* Security: SSRF validation on custom gateways and media proxy, raster-only avatar proxy, AES-256-GCM secret storage, and secret-header webhook authentication
* Changed: Automated seamless migration from v2.x (`unium_connect_*`) options, hooks, and tables

= 2.1.1 =
* Fix: RTL/bidi rendering for timestamps, usage numbers, and masked phone numbers
* Fix: Inbox thread unread badges no longer show the site-wide total after opening a conversation
* Fix: Dashboard and Advanced card grids balanced in 2 columns
* Fix: Linked accounts show localized platform names
* Fix: Header chip layout on the Accounts tab
* Security: Reject localhost, private, and reserved API base URLs (SSRF guard)
* New: Delete data on uninstall option

= 2.1.0 =
* New: Official Uniom logo and bundled messenger icons
* Changed: Platform name resolver aligned with Uniom dashboard identifiers

= 2.0.0 =
* New: Setup wizard, account manager, inbox, usage & billing panel, delivery modes, placeholder picker, background queue, message logs, and circuit breaker
* Fix: Async checkout delivery, duplicate customer alerts, retry evaluation, and HTML escaping
* Security: AES-256-GCM token encryption and nonces/capabilities on all AJAX handlers

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 3.1.0 =
Adds Post & Product Channel Publishing tools (editor sidebar metabox with live Preview & 1-click Send/Update/Remove, already-published update checkbox, bulk & quick row actions, multi-channel ChatPicker, multipart featured image upload) plus publish timing and multi-account sync reliability fixes.

= 3.0.0 =
Major release with a 3-step setup wizard, 3-pane inbox, 9 platforms, separate team/customer templates, Block Checkout opt-in, and complete fa_IR/ar translations. Existing v2.x settings migrate automatically.

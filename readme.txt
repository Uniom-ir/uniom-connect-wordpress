=== Uniom Connect — یونیوم کانکت ===
Contributors: uniom
Tags: woocommerce, notifications, telegram, eitaa, bale
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 2.4.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect WordPress & WooCommerce to Uniom (یونیوم) — one connection for every messenger: Eitaa, Bale, Soroush Plus, Telegram, Rubika and more.

== Description ==

Uniom Connect links your store to the Uniom unified messaging platform (uniom.ir). One guided setup, and every important event reaches the right chat — team channels get order alerts, customers get receipts on their own messenger.

**One connection, every messenger**

* ایتا (Eitaa), بله (Bale), سروش‌پلاس (Soroush Plus), Telegram, Rubika and more — through a single Uniom API key.
* No chat-id hunting: customers are reachable by phone number, right from the billing phone.

**Guided setup wizard**

1. Log in with your Uniom phone (SMS code) — or paste a token if you have one
2. A secure site token (PAT) is created automatically
3. Pick the messenger account that sends (link new ones inline — OTP, bot token, QR or WhatsApp pair code)
4. A dedicated API key is created and verified for you
5. Choose team chats and your announcement channel, send a test, done

**Notifications that fit your store**

* New order, order status changes, customer invoice/receipt, order notes, low stock, out of stock
* Customer lifecycle messages: payment receipt, “completed & shipped”, cancelled and refunded — you choose which statuses reach the customer
* Order status has two templates: a customer copy (no admin link) on top, and a team copy (with the order link and chat picker) added below
* Post & product announcements to your channel — edits stay in sync, trashes remove the post
* New user registration and failed-login security alerts
* Delivery modes per event: team chats only, customer private chat only, or both
* Message templates with placeholders ({order_id}, {customer_name}, {order_total}, {status_message} …) and a click-to-insert picker

**Customer replies in your dashboard**

* Inbox tab shows every incoming message; reply without leaving wp-admin
* Webhook mode (instant) or polling (works on any host)

**Reliable by design**

* Background queue with retries — checkout never waits on the messenger API
* Message logs with filters, search and one-click retry
* Usage & billing panel: plan, monthly quota, wallet balance — straight from your Uniom account
* Account management: link, test and unlink messenger accounts without visiting uniom.ir

**Privacy & security**

* Tokens encrypted at rest; never displayed again after setup
* Complete Persian (fa_IR) translation, RTL-native interface, English included; Arabic covers the main admin screens

== External services ==

This plugin connects to the Uniom messaging gateway to deliver notifications and (optionally) receive replies.

* **Uniom API** — `https://api.uniom.ir` (the endpoint is configurable under Advanced, HTTPS only).
  * What it is used for: sending order/stock/content/user notifications to channels, groups and customers' private chats; creating and verifying API keys; listing linked messenger accounts and dialogs; reading usage/billing; receiving inbound replies via webhook or polling.
  * What data is sent: the message text you configure (which may include order id, customer name, billing phone, order total and items), the target chat id or the customer's billing phone number, and your Uniom API key/PAT in the request header. Data is sent only when an enabled event fires or you press a test/send button.
  * Terms of service: https://uniom.ir/legal/terms-of-service
  * Privacy policy: https://uniom.ir/legal/privacy-policy
  * Acceptable use policy: https://uniom.ir/legal/acceptable-use-policy
  * The customer's billing phone is resolved to their messenger account by Uniom; with "Opt-in" mode the customer consents via a checkout checkbox first.

No other external services are contacted. Tokens are encrypted at rest and never displayed again after setup.

== Installation ==

1. Upload the `uniom-connect` folder to `/wp-content/plugins/` (or install the zip via Plugins → Add New).
2. Activate the plugin.
3. Open **Uniom Connect** in the admin menu and follow the wizard.
4. Done — new orders now notify your team and customers automatically.

== Frequently Asked Questions ==

= Does the customer need to install anything? =

No. Uniom resolves the customer's phone number to their messenger account. With "Opt-in" mode the checkout shows a checkbox; with "Direct" mode every billing phone is messaged.

= Does it slow down my checkout? =

No. All messages go through a background queue with automatic retries. The checkout request never waits for the messenger API.

= Which messengers are supported? =

Everything your Uniom account supports: Eitaa, Bale, Soroush Plus, Telegram, Rubika and more — see your Uniom dashboard for the current list.

= Can I manage my Uniom linked accounts from WordPress? =

Yes — the Accounts tab lists every linked messenger, lets you link new ones (OTP / bot token / QR / pair code), test them, and unlink them.

== Screenshots ==

1. Dashboard — connection status, usage & billing, today's delivery stats and a test sender (English)
2. Accounts — linked messenger accounts with test / use / unlink actions (Persian, RTL)
3. Notifications — per-event toggles, delivery modes and templates (Persian, RTL)
4. Inbox — customer replies as chat threads with inline reply box (Persian, RTL)
5. Logs — delivery log with filters, search and retry (Persian, RTL)
6. Advanced — customer messaging mode, formatting, API endpoint and connection management (Persian, RTL)
7. Dashboard (English)
8. Inbox (English)
9. Notifications (English)
10. Accounts (English)
11. Setup wizard — connection step with phone login, PAT and API-key options (Persian, RTL)

== Changelog ==

= 2.4.0 =
* New: customer lifecycle notifications — payment receipt, “completed & shipped”, cancelled and refunded, with per-status selection
* New: order status now has two templates — a customer copy (no admin link) and a team copy (with the order link and chat picker) added via “+”
* New: {status_message} placeholder renders a friendly customer phrase for each order status
* Fixed: editing an existing order no longer fires a fake “new order” alert (creation is marked separately)
* Fixed: a refused dispatch (account not ready / no key) is logged as failed and stays retryable instead of vanishing silently
* Fixed: redirect-gateway callbacks no longer double-message the customer — the receipt window lives on the order, not the request
* Fixed: the payment receipt fires only when payment actually completes, not again on the later shipping step
* Fixed: finishing the wizard with an empty chat picker no longer wipes your configured team chats
* Fixed: a single (already-default) messenger account can continue through the wizard instead of dead-ending
* Updated: tested up to WooCommerce 11.3

= 2.3.1 =
* Improved: cleaner conversation lines — the messenger name is not repeated and the type text is gone (the icon shows it)
* New: Advanced → “Inbox display” toggle to hide the messenger/account line under conversations
* Improved: messenger-style message times (HH:MM) with a day separator; the year shows only for older messages
* Improved: the Inbox tab unread counter is now deep blue
* Fixed: the logs “To” column now shows a readable name, a kind chip (customer/group/channel/private) and the chat id
* Improved: received message text is now kept forever by default (no 30-day cleanup)

= 2.3.0 =
* New: redesigned Inbox — chat-type icons and filters (private, groups, channels), account and messenger filters in one toolbar, unread-only view and search
* New: Telegram forum topics (subgroups) — pick a topic, read its messages and reply into the right topic; “All messages” shows the whole group
* New: “Receiving replies” settings moved to Advanced; the Inbox shows the current receive mode with a link to change it
* Improved: channels are read-only in the Inbox (post from the messenger app); accounts without an API key show a clear notice
* Improved: taller message panel, friendlier empty states and Persian translations for the new Inbox

= 2.2.0 =
* New: one inbox for every linked account — filter by account or messenger and see unread counts per account
* New: every linked account can have its own API key; enable keys one by one or all at once on the Accounts tab
* New: replies, queued messages and logs now remember which account sent or received the message
* New: webhooks are set per account; old single-account installs upgrade automatically
* Improved: Persian translations for the new inbox and accounts screens

= 2.1.1 =
* Fix: RTL/bidi rendering — timestamps, usage numbers and masked phone numbers no longer scramble in Persian/Arabic admins
* Fix: inbox thread unread badges no longer all show the site-wide count after opening a conversation
* Fix: dashboard/advanced cards balanced in a 2-column grid (no orphan card row); the four "Today" stats fit one row
* Fix: linked accounts show the localized platform name (e.g. "بله (Bale)") instead of the raw backend label ("بله-حساب")
* Fix: "Link another account" header chip no longer stretches across the full width
* Security: reject localhost/private/reserved API base URLs (SSRF guard)
* New: "Delete data on uninstall" option (Advanced → Connection management) that activates the documented uninstall cleanup
* Updated: tested up to WordPress 7.1

= 2.0.0 =
* New: 5-step setup wizard with phone login, automatic PAT and API-key creation
* New: Accounts manager (link/test/unlink messenger accounts, QR & pair-code flows)
* New: Inbox for customer replies with inline reply box (webhook or polling)
* New: Usage & billing panel (plan, quota, per-account usage, wallet)
* New: Delivery modes per event (team chats / customer / both)
* New: Placeholder picker, background queue with retries, message logs with retry, circuit breaker
* Fix: checkout no longer waits on the API; duplicate customer messages removed; retry logic corrected
* Security: tokens encrypted at rest; XSS-safe admin UI

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 2.4.0 =
Customer notifications get their own lifecycle messages (payment receipt, shipped, cancelled, refunded) and editing an order no longer sends a fake new-order alert. Review Notifications → Order status after updating.

= 2.0.0 =
Major upgrade: run the new setup wizard after updating to connect your Uniom account.

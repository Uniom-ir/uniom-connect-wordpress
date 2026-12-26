# Uniom Connect — یونیوم کانکت

**Connect WordPress & WooCommerce to Uniom (یونیوم)** — one connection for every messenger: ایتا (Eitaa), بله (Bale), سروش‌پلاس (Soroush Plus), Telegram, Rubika and more.

[فارسی](#فارسی) | [English](#english)

---

## English

One guided setup, and every important event reaches the right chat — team channels get order alerts, customers get receipts on their own messenger.

### Highlights

- **5-step setup wizard** — log in with your Uniom phone (SMS code); the plugin creates its own secure token (PAT), picks your messenger account, mints a dedicated API key and tests delivery, all in one flow. Prefer manual? Paste a PAT or a bare `uniom_…` key.
- **Account management inside wp-admin** — see every linked messenger, link new ones (OTP, bot token, WhatsApp pair-code / QR), test and unlink — without visiting uniom.ir.
- **Usage & billing panel** — plan, monthly quota with progress bar, sent/received counters, wallet balance and per-account usage, straight from your Uniom account.
- **Notifications that fit your store** — new order, status changes, customer invoice, order notes, low/out-of-stock, post & product announcements (edits stay in sync), user registration, failed-login alerts.
- **Delivery modes per event** — team chats only, customer private chat only, or both.
- **Customer DMs by phone number** — Uniom resolves the billing phone to the right messenger; optional checkout opt-in checkbox for consent.
- **Inbox for replies** — read and answer customer messages without leaving wp-admin; webhook (instant) or polling (any host).
- **Reliable by design** — background queue with retries and atomic worker locks (checkout never waits), circuit breaker, message logs with one-click retry.
- **Security** — tokens encrypted at rest (AES-256-GCM), masked display, nonces + capabilities everywhere, XSS-safe UI.
- **Languages** — complete fa_IR translation, RTL-native interface; Arabic covers the main admin screens.

### Requirements

- WordPress 6.4+, PHP 7.4+
- WooCommerce 8.0+ (optional — content & user notifications work without it)
- A Uniom account ([uniom.ir](https://uniom.ir)) with at least one linked messenger

### Install

1. Upload the `uniom-connect` folder to `/wp-content/plugins/` or install the zip.
2. Activate, open **Uniom Connect** in the admin menu.
3. Follow the wizard — done.

---

## فارسی

یک اتصال، همه پیام‌رسان‌ها: ایتا، بله، سروش‌پلاس، تلگرام، روبیکا و…

### امکانات

- **جادوگر راه‌اندازی ۵ مرحله‌ای** — با شماره موبایل یونیوم وارد شوید؛ افزونه خودش توکن امن (PAT)، حساب پیام‌رسان و کلید API اختصاصی می‌سازد و ارسال را آزمایش می‌کند.
- **مدیریت حساب‌ها داخل وردپرس** — مشاهده، افزودن (کد تأیید، توکن ربات، QR واتساپ)، آزمایش و قطع پیام‌رسان‌ها بدون مراجعه به سایت یونیوم.
- **پنل مصرف و صورتحساب** — پلن، سهمیه ماهانه، شمار ارسال/دریافت، موجودی کیف پول و مصرف هر حساب.
- **اطلاع‌رسانی کامل فروشگاه** — سفارش جدید، تغییر وضعیت، رسید مشتری، یادداشت سفارش، موجودی کم/ناموجود، اعلام محتوا و محصول در کانال (با همگام‌سازی ویرایش)، ثبت‌نام کاربر و ورود ناموفق.
- **حالت‌های ارسال برای هر رویداد** — فقط کانال تیمی، فقط چت خصوصی مشتری، یا هردو.
- **پیام به مشتری با شماره موبایل** — یونیوم شماره فاکتور را به پیام‌رسان مشتری تبدیل می‌کند؛ چک‌باکس رضایت در پرداخت اختیاری است.
- **صندوق پیام برای پاسخ‌ها** — خواندن و پاسخ به پیام‌های مشتری داخل پیشخوان؛ وب‌هوک (آنی) یا نظرسنجی دوره‌ای.
- **پایداری** — صف پس‌زمینه با تلاش مجدد و قفل اتمیک کارگرها (پرداخت هرگز منتظر نمی‌ماند)، ترمیم خودکار، گزارش پیام‌ها با دکمه تلاش مجدد.
- **امنیت** — رمزنگاری توکن‌ها (AES-256-GCM)، نمایش ماسک‌شده، nonce و سطح دسترسی در همه مسیرها.
- **زبان‌ها** — فارسی کامل، عربی، رابط راست‌به‌چپ بومی.

### نصب

۱. پوشه `uniom-connect` را در `wp-content/plugins/` بارگذاری کنید یا فایل زیپ را نصب کنید.
۲. افزونه را فعال کنید و از منوی پیشخوان «Uniom Connect» را باز کنید.
۳. جادوگر راه‌اندازی را دنبال کنید — تمام!

---

## Development

- Text domain: `uniom-connect` (fa_IR & ar .mo files included)
- Custom tables: `{prefix}uniom_connect_queue` (+ `_locks`), `_log`, `_inbox`
- Hooks: `unium_connect_event_schema` (add events), `unium_connect_dispatched`, `unium_connect_inbound_message`
- HPOS compatible, WP-Cron driven queue (1-min tick)
- Rebuild translations: `wp i18n make-pot . languages/uniom-connect.pot` then `wp i18n make-mo languages/`

## Data & external services

The plugin talks to one service only: the Uniom gateway at `https://api.uniom.ir` (configurable, HTTPS only).

- Sent: the message text you configure (may include order id, customer name, billing phone, order total and items), the target chat id or the customer's billing phone, and your Uniom API key/PAT in the request header.
- When: only when an enabled event fires or you press a test/send button.
- Customer consent: with "Opt-in" mode the checkout shows a checkbox before any customer DM is attempted.

Terms of service: https://uniom.ir/legal/terms-of-service · Privacy policy: https://uniom.ir/legal/privacy-policy

License: GPLv2 or later — see [LICENSE](LICENSE).

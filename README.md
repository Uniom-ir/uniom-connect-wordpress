# Uniom Connect

Connect WordPress and WooCommerce to **Eitaa, Bale, Soroush+, Rubika, Telegram, WhatsApp, Instagram, Basalam, and Virasty** through [Uniom](https://uniom.ir).

[English](#english) | [فارسی](#فارسی)

---

## English

Uniom Connect v3.1.0 connects your WordPress site and WooCommerce store to the Uniom unified messaging platform with a 3-step setup wizard, multi-account routing, Post & Product Channel Publishing, per-event team and customer templates, and a built-in 3-pane customer inbox.

### Features

- **9 platforms + bot variants**: Eitaa, Bale, Soroush+, Rubika, Telegram, WhatsApp, Instagram, Basalam, and Virasty (plus Telegram Bot, Bale Bot, Rubika Bot, Soroush+ Bot, and Basalam Bot).
- **3-step setup wizard**: Choose Iran (`https://api.uniom.ir`), International (`https://api.uniomi.ir`), or a validated custom HTTPS gateway. Sign in with SMS OTP or an existing Personal Access Token (PAT), link or pick a messenger account (OTP + 2FA, bot/access token, QR code, pairing code, or browser auth), and set your optional team chat destination and default broadcast channels.
- **Post & Product Channel Publishing**: Editor sidebar metabox (**Uniom Channel**) with live Preview bubble, sending account & multi-channel ChatPicker (with dialog browser), featured image toggle, custom message override, and 1-click Send/Resend, Update in channel, and inline 2-step Remove. Supports auto-send on drafts, a one-shot "Send/Resend to channel when updating" checkbox on already-published posts and WooCommerce products, list table Bulk Action (**Send to Uniom channel**), Quick Row Action (**Send to channel** with immediate delivery), and a Channel status column badge. Multi-channel default broadcast channels appear in both Notifications and Wizard Step 3, paired with multipart local featured image uploads, deferred `shutdown` publish timing, and multi-account edit/delete sync.
- **Multi-account management**: Link, test, pause/resume (stops daily connection charges without losing sessions), re-authenticate, set default, and route individual events to specific accounts. Includes plan usage, wallet balance, and per-account cost reporting.
- **3-pane customer inbox**: Conversation list with account filters, category tabs, drafts, and unread badges; 5-tab global search (chats, messages, files, links, media); in-chat search; audio waveforms with speed control; PDF and image previews; polls, reactions, pin, forward, edit, delete, drag-and-drop attachments, quick replies, light/dark/auto themes, wallpapers, and a WooCommerce customer & order drawer.
- **Flexible notifications and templates**: Separate Team and Customer templates per event with placeholder chips and dry-run preview; WooCommerce per-status overrides; order tracking code and carrier metabox (Iran Post, Tipax, Chapar, Mahex, Courier) with instant send; customer notes vs. private staff notes; low-stock, out-of-stock, and back-in-stock alerts; post and product channel announcements with edit/price sync; user registration and repeated failed-login alerts.
- **Form integrations**: Built-in triggers for Contact Form 7, WPForms, Gravity Forms, and Elementor Pro Forms (zero overhead when inactive).
- **Checkout opt-in and Jalali dates**: Consent checkbox on both classic WooCommerce Checkout and Block Checkout, user profile opt-out, and automatic Jalali (Solar Hijri) dates matched to WordPress locale.
- **Optional floating storefront widget**: Lightweight floating messenger button with configurable position, color, greeting, and links. Disabled by default with zero frontend CSS/JS loaded when off.
- **Reliable delivery and security**: Background queue with atomic cross-engine worker locks, retries with backoff, circuit breaker, filterable delivery logs with one-click retry, AES-256-GCM secret encryption, SSRF guards on custom gateways and media proxies, nonces and capability checks everywhere, and optional uninstall cleanup.
- **Full i18n and RTL**: Complete Persian (`fa_IR`) and Arabic (`ar`) catalogs (759/759 strings each, 0 fuzzy) with native RTL CSS.

### Requirements

- WordPress 5.8+ (tested up to 6.8)
- PHP 7.4+ (compatible through PHP 8.3)
- WooCommerce 8.0+ (optional; content, user, form, and inbox features work without it; HPOS, Product Block Editor, and Cart/Checkout Blocks compatible)
- A Uniom account with at least one connected messenger

### Gateways

| Preset | Endpoint |
| --- | --- |
| Iran | `https://api.uniom.ir` |
| International | `https://api.uniomi.ir` |
| Custom | Any public `https://` gateway URL (localhost, private, and reserved hosts are blocked) |

### Installation

1. Upload the `uniom-connect` folder to `/wp-content/plugins/` or install `uniom-connect-3.1.0.zip` via **Plugins > Add New > Upload Plugin**.
2. Activate the plugin.
3. Open **Uniom Connect** in wp-admin and complete the 3-step setup wizard.

### Webhooks vs. Polling

- **Webhook mode (instant)**: Requires a publicly accessible HTTPS site. Incoming updates arrive at `/wp-json/uniom-connect/v1/webhook/...` verified with `X-Telegram-Bot-Api-Secret-Token` and `X-Uniom-Credential-Id` headers.
- **Polling mode (1-minute WP-Cron)**: Works on local development sites, staging environments, and shared hosts without a public HTTPS webhook endpoint.

### Development

- **Text domain**: `uniom-connect` (`languages/uniom-connect.pot`, `uniom-connect-fa_IR.po/.mo`, `uniom-connect-ar.po/.mo`)
- **Custom tables**: `{prefix}uniom_connect_queue`, `{prefix}uniom_connect_queue_locks`, `{prefix}uniom_connect_log`, `{prefix}uniom_connect_inbox`, `{prefix}uniom_connect_chats`
- **REST namespace**: `uniom-connect/v1`
- **Key hooks & filters**: `uniom_connect_event_schema`, `uniom_connect_dispatched`, `uniom_connect_inbound_message`, `uniom_connect_api_base`, `uniom_connect_send_new_order`, `uniom_connect_checkout_optin_default`, `uniom_connect_announce_post_types`, `uniom_connect_skip_user_event`, `uniom_connect_log_retention_days`, `uniom_connect_inbox_retention_days` (legacy `unium_connect_*` shims retained for v2.x integrations)
- **Compatibility**: HPOS (`custom_order_tables`), `product_block_editor`, `cart_checkout_blocks`

License: GPLv2 or later.

---

## فارسی

افزونه **یونیوم کانکت** نسخه ۳.۱.۰ وردپرس و ووکامرس را به ۹ پیام‌رسان متصل می‌کند: **ایتا، بله، سروش‌پلاس، روبیکا، تلگرام، واتساپ، اینستاگرام، باسلام و ویراستی** (به‌همراه نسخه ربات برای تلگرام، بله، روبیکا، سروش‌پلاس و باسلام).

### امکانات اصلی

- **راه‌اندازی سریع ۳ مرحله‌ای**: انتخاب درگاه ایران (`https://api.uniom.ir`)، بین‌الملل (`https://api.uniomi.ir`) یا درگاه HTTPS سفارشی، ورود با شماره موبایل و کد OTP یا توکن دسترسی شخصی (PAT)، اتصال پیام‌رسان (کد تأیید و رمز 2FA، توکن ربات، کد QR، کد اتصال یا مرورگر) و تعیین مقصد اعلان‌های تیم و کانال‌های پیش‌فرض انتشار.
- **انتشار نوشته‌ها و محصولات در کانال**: متاباکس ستون کناری ویرایشگر (**کانال یونیوم**) با پیش‌نمایش زنده، انتخابگر چندکاناله گفت‌وگو و حساب ارسال‌کننده، سوئیچ پیوست تصویر شاخص (آپلود چندبخشی)، پیام سفارشی و دکمه‌های یک‌کلیکی ارسال/ارسال مجدد، به‌روزرسانی در کانال و حذف دومرحله‌ای. امکان ارسال نوشته‌ها و محصولات از قبل منتشرشده با یک کلیک از متاباکس، تیک یک‌باره «ارسال به کانال هنگام به‌روزرسانی»، اقدام دسته‌جمعی فهرست (**ارسال به کانال یونیوم**) و اقدام سریع ردیف (**ارسال به کانال** با تحویل فوری).
- **مدیریت چندحسابه**: اتصال، آزمایش، توقف و ادامه فعالیت (توقف هزینه روزانه اتصال)، احراز هویت مجدد، انتخاب حساب پیش‌فرض، مسیریابی هر رویداد به حساب دلخواه و نمایش مصرف و موجودی کیف پول.
- **صندوق پیام ۳ ستونه**: جست‌وجوی ۵ زبانه‌ای در گفت‌وگوها، پیام‌ها، فایل‌ها، لینک‌ها و رسانه‌ها، پخش ویس با موج صوتی، پیش‌نمایش PDF و تصویر، پاسخ‌های سریع، واکنش، سنجاق، ویرایش، حذف، ارسال مجدد، نظرسنجی و پنل مشتری و سفارش‌های ووکامرس.
- **اطلاع‌رسانی و قالب‌های جداگانه**: قالب مجزا برای تیم و مشتری در هر رویداد با پیش‌نمایش آزمایشی، تنظیمات اختصاصی وضعیت‌های ووکامرس، متاباکس کد رهگیری و شرکت حمل، یادداشت مشتری و یادداشت داخلی مدیران، هشدار موجودی و اعلام خودکار نوشته‌ها و محصولات.
- **پشتیبانی از فرم‌سازها و تسویه‌حساب**: پشتیبانی از Contact Form 7، WPForms، Gravity Forms و Elementor Pro Forms، گزینه دریافت پیام با رضایت مشتری در تسویه‌حساب کلاسیک و بلوکی، و تقویم شمسی هماهنگ با زبان وردپرس.
- **دکمه شناور اختیاری**: غیرفعال به‌صورت پیش‌فرض و بدون بارگذاری فایل CSS/JS در صورت خاموش‌بودن.
- **دریافت پیام**: حالت وب‌هوک (لحظه‌ای برای سایت‌های دارای HTTPS عمومی) یا دریافت دوره‌ای (هر یک دقیقه با WP-Cron برای هر هاست).
- **پایداری و امنیت**: صف پس‌زمینه با قفل اتمیک و تلاش مجدد، رمزنگاری توکن‌ها با AES-256-GCM، محافظت SSRF روی درگاه سفارشی، سازگاری کامل با HPOS و تسویه‌حساب بلوکی و ترجمه کامل فارسی و عربی (۷۵۹/۷۵۹ رشته).

### نصب

۱. پوشه `uniom-connect` را در `wp-content/plugins/` بارگذاری کنید یا فایل `uniom-connect-3.1.0.zip` را از بخش افزونه‌ها نصب نمایید.
۲. افزونه را فعال کنید و منوی **یونیوم کانکت** را باز کنید.
۳. مراحل راه‌اندازی سریع را کامل کنید.

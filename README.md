<div align="center">

# Palette Payment

**Card-to-card payment gateway for WooCommerce with automatic confirmation from the bank SMS**
**درگاه کارت‌به‌کارت ووکامرس با تأیید خودکار از روی پیامک بانک**

[English](#english) · [فارسی](#فارسی) · [Download / دانلود](../../releases/latest)

![License](https://img.shields.io/badge/license-GPL--2.0--or--later-blue) ![WooCommerce](https://img.shields.io/badge/WooCommerce-HPOS%20%2B%20Blocks-7f54b3) ![Price](https://img.shields.io/badge/price-free-brightgreen)

![Checkout](docs/screenshots/01-checkout.jpg)

</div>

---

## English

Free and open source. **No license key, no account, no registration.**

Customers pay to your bank card and register the receipt / tracking code. The [Palette SMS Relay](https://github.com/ketabchi-ar/palette-sms-relay) Android app forwards the bank's deposit SMS to your shop and the order is confirmed automatically, only when it is safe to do so.

### Features
- Classic **and Block** checkout, HPOS, guest orders.
- Strict matching: the order is confirmed only if the SMS amount **equals the order total** and **exactly one open order** fits. Anything else is parked for you instead of being guessed.
- Ignores withdrawals, chat-app notifications (Telegram, WhatsApp, Eitaa, Bale…) and duplicate SMS (by message id, by content, by tracking code).
- An SMS that arrives before the customer submits the receipt is kept and matched later.
- Optional unique random amount per order, receipt upload (private files), masked card numbers.
- Admin screens: settings, app pairing (QR), receipts, SMS deposits (assign / dismiss), bank patterns, event log.
- Works side by side with Palette Panel 2.10.1+ (this plugin takes over the card-to-card gateway and keeps the existing pairing key).

### Install
1. Download `palette-payment-x.y.z.zip` from [Releases](../../releases) and upload it in **Plugins → Add New → Upload**.
2. Open **WooCommerce → Palette Payment**, enter your 16-digit card number, tick *Enable* and save.
3. Open the **App** tab, install **Palette SMS Relay ≥ 1.2.0** on the phone that receives the bank SMS and scan the QR code.
4. Use **HTTPS** on your shop. Requirements: WordPress 6.0+, WooCommerce, PHP 7.4+.

> The gateway is hidden at checkout until a real card number is saved (placeholder / repeated-digit cards are rejected on purpose).

### Screenshots

| Block checkout | Receipt form after checkout |
|---|---|
| ![Checkout](docs/screenshots/01-checkout.jpg) | ![Receipt form](docs/screenshots/02-receipt-form.jpg) |

| Settings | Pair the app |
|---|---|
| ![Settings](docs/screenshots/03-settings.jpg) | ![App pairing](docs/screenshots/04-app-pairing.jpg) |

| SMS deposits | Event log |
|---|---|
| ![Deposits](docs/screenshots/05-deposits.jpg) | ![Events](docs/screenshots/06-events.jpg) |

### Verified on a real site
Tested on a clean WordPress 7.2 + WooCommerce 11.3 (PHP 8.5), installing the published zip, using Block checkout, with requests identical to the ones the Android app sends:

| Step | Result |
|---|---|
| Wrong key | rejected (`Unauthorized secret key`) |
| Telegram notification with an amount | ignored (`blocked_package`) |
| Withdrawal SMS | ignored (`not_deposit`) |
| Deposit with the wrong amount | stored, **order not confirmed** |
| Correct deposit | order #15 → *processing* |
| Same SMS again | `duplicate`, nothing changes |

The automated suite (23 tests) covers matching, duplicates, ambiguity, early SMS, receipt ownership, import from Palette Panel, Blocks and the app contract.

### How it talks to the app
`POST /wp-json/palette/v1/bank-sms-webhook` (also `/bank-sms`) with JSON `{secret, sms, sender, package, msg_id, …}` and header `X-Palette-Secret`; `GET /wp-json/palette/v1/pending-card-orders` for the app's order list. Failed secret attempts are rate-limited (HTTP 429).

### License
GPL-2.0-or-later. Contributions welcome.

---

<div dir="rtl">

## فارسی

رایگان و متن‌باز؛ **بدون لایسنس، بدون حساب کاربری و بدون ثبت‌نام.**

مشتری به شمارهٔ کارت شما پرداخت می‌کند و فیش یا کد پیگیری را ثبت می‌کند. اپ اندروید [Palette SMS Relay](https://github.com/ketabchi-ar/palette-sms-relay) پیامک واریز بانک را به فروشگاه می‌فرستد و سفارش فقط وقتی که مطمئن باشیم، خودکار تأیید می‌شود.

### امکانات
- پرداخت کلاسیک **و بلوک ووکامرس**، HPOS و سفارش مهمان.
- تطبیق سخت‌گیرانه: سفارش فقط وقتی تأیید می‌شود که **مبلغ پیامک دقیقاً برابر جمع سفارش** باشد و **فقط یک سفارش باز** با آن مبلغ وجود داشته باشد؛ در غیر این صورت واریز برای بررسی شما نگه داشته می‌شود و حدس زده نمی‌شود.
- پیامک برداشت، اعلان پیام‌رسان‌ها (تلگرام، واتساپ، ایتا، بله…) و پیامک تکراری (با شناسهٔ پیام، محتوا و کد پیگیری) نادیده گرفته می‌شود.
- پیامکی که قبل از ثبت فیش برسد نگه داشته می‌شود و بعداً تطبیق می‌خورد.
- مبلغ یکتا برای هر سفارش (اختیاری)، بارگذاری فیش در پوشهٔ خصوصی، نمایش مخفی‌شدهٔ شمارهٔ کارت.
- بخش مدیریت: تنظیمات، اتصال اپ (QR)، فیش‌ها، واریزهای پیامکی (تخصیص/نادیده)، الگوهای بانک و گزارش رویدادها.
- کنار Palette Panel نسخهٔ ۲.۱۰.۱ به بعد هم کار می‌کند (درگاه کارت‌به‌کارت را به عهده می‌گیرد و کلید اتصال قبلی را نگه می‌دارد).

### نصب
1. فایل `palette-payment-x.y.z.zip` را از [Releases](../../releases) بگیرید و در **افزونه‌ها ← افزودن ← بارگذاری** نصب کنید.
2. **ووکامرس ← Palette Payment** را باز کنید، شمارهٔ ۱۶ رقمی کارت را وارد کنید، «فعال‌سازی» را تیک بزنید و ذخیره کنید.
3. تب **اتصال اپ**: اپ **Palette SMS Relay نسخهٔ ۱.۲.۰ به بالا** را روی گوشی‌ای که پیامک بانک می‌گیرد نصب کنید و QR را اسکن کنید.
4. فروشگاه را روی **HTTPS** بگذارید. نیازمندی‌ها: وردپرس ۶ به بالا، ووکامرس، PHP ۷٫۴ به بالا.

> تا وقتی شمارهٔ کارت واقعی ذخیره نشده باشد، درگاه در صفحهٔ پرداخت نمایش داده نمی‌شود (کارت‌های نمونه یا تکراری عمداً رد می‌شوند).

### تصاویر محیط افزونه

| پرداخت (بلوک ووکامرس) | فرم ثبت فیش بعد از سفارش |
|---|---|
| ![پرداخت](docs/screenshots/01-checkout.jpg) | ![فرم فیش](docs/screenshots/02-receipt-form.jpg) |

| تنظیمات | اتصال اپ |
|---|---|
| ![تنظیمات](docs/screenshots/03-settings.jpg) | ![اتصال اپ](docs/screenshots/04-app-pairing.jpg) |

| واریزهای پیامکی | گزارش رویدادها |
|---|---|
| ![واریزها](docs/screenshots/05-deposits.jpg) | ![رویدادها](docs/screenshots/06-events.jpg) |

### آزمون روی سایت واقعی
روی وردپرس ۷٫۲ تمیز + ووکامرس ۱۱٫۳ (PHP 8.5) با نصب همین فایل zip منتشرشده، با پرداخت بلوک و درخواست‌هایی دقیقاً مثل اپ اندروید:

| مرحله | نتیجه |
|---|---|
| کلید اشتباه | رد شد |
| اعلان تلگرام شامل مبلغ | نادیده گرفته شد (`blocked_package`) |
| پیامک برداشت | نادیده گرفته شد (`not_deposit`) |
| واریز با مبلغ اشتباه | ذخیره شد، **سفارش تأیید نشد** |
| واریز درست | سفارش ۱۵ ← «در حال انجام» |
| همان پیامک دوباره | `duplicate`، بدون تغییر |

مجموعهٔ تست خودکار (۲۳ تست) تطبیق، تکرار، ابهام، پیامک زودرس، مالکیت فیش، انتقال از Palette Panel، بلوک و قرارداد اپ را پوشش می‌دهد.

### ارتباط با اپ
`POST /wp-json/palette/v1/bank-sms-webhook` (و `/bank-sms`) با بدنهٔ JSON شامل `secret, sms, sender, package, msg_id` و هدر `X-Palette-Secret`؛ و `GET /wp-json/palette/v1/pending-card-orders` برای فهرست سفارش‌ها در اپ. تلاش‌های ناموفق با کلید اشتباه محدود می‌شوند (HTTP 429).

### مجوز
GPL-2.0-or-later. مشارکت شما خوشحال‌مان می‌کند.

</div>

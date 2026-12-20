# گزارش پیاده‌سازی و بازبینی رابط وب SMSHarbor

## ۱. فایل‌های تغییرکرده
- [web-dashboard/assets/dashboard.css](file:///home/anonymous/Desktop/Sms/web-dashboard/assets/dashboard.css): سیستم طراحی روشن‌محور (`#DCEBFA` زمینه بیرونی، `#FFFFFF` قاب با شعاع ۲۴ پیکسل، `#1677D2` رنگ اصلی، `#0FAEB8` فیروزه‌ای، `#E2F7FC` کارت سلامت، `#42AFF5` و `#F7BE45` میله‌های نمودار)، تم تیره، ریبون‌های مورب فقط در نمایشگر بزرگ و نقاط شکست واکنش‌گرا (`320px` تا `1920px`).
- [web-dashboard/assets/dashboard.js](file:///home/anonymous/Desktop/Sms/web-dashboard/assets/dashboard.js): نمودار ستونی انباشته SVG (۱۴ روز پیش‌فرض با امکان خاموش/روشن کردن سری‌ها و جدول دسترس‌پذیر برای صفحه‌خوان)، پنل کشویی جزئیات و خط زمانی پیام (`?ajax=msg_detail`)، شمارنده زنده سگمنت GSM-7/UCS-2، نرمال‌سازی ارقام فارسی/عربی، تولید `Idempotency-Key` و تازه‌سازی زنده ۵ ثانیه‌ای با توقف خودکار در تب مخفی.
- [web-dashboard/index.php](file:///home/anonymous/Desktop/Sms/web-dashboard/index.php): ساختار ۳ ستونه دسکتاپ (منوی راست، بخش مرکزی با ۴ کارت شاخص `ارسال‌شده`/`تحویل‌شده`/`در صف (اکنون)`/`ناموفق`، ابزارها در چپ شامل نیم‌دایره `آنلاین / کل` و ارسال سریع و هشدارها)، و تمام صفحات واقعی (ارسال گروهی CSV، گفتگوها، دستگاه‌ها، جفت‌سازی QR، وب‌هوک‌ها، لیست لغو `STOP` و 2FA TOTP).
- [server/public/index.php](file:///home/anonymous/Desktop/Sms/server/public/index.php): سرو فایل‌های ایستا `/assets/dashboard.css` و `/assets/dashboard.js`.

## ۲. روش اجرا روی هاست PHP
فایل `dist/SMSHarbor-Gateway-Server.zip` را روی هاست PHP 8.2+ اکسترکت کرده و `Document Root` را روی `server/public/` تنظیم کنید (بدون نیاز به Node.js یا CDN خارجی).

## ۳. اسکرین‌شات‌های رندرشده با Chrome Headless (`docs/screenshots/dashboard/`)
- [desktop-1440-fa-light.png](file:///home/anonymous/Desktop/Sms/docs/screenshots/dashboard/desktop-1440-fa-light.png) (`1440×900` فارسی روشن)
- [desktop-1440-fa-dark.png](file:///home/anonymous/Desktop/Sms/docs/screenshots/dashboard/desktop-1440-fa-dark.png) (`1440×900` فارسی تیره)
- [desktop-1440-en-ltr.png](file:///home/anonymous/Desktop/Sms/docs/screenshots/dashboard/desktop-1440-en-ltr.png) (`1440×900` انگلیسی LTR)
- [desktop-1024-fa-light.png](file:///home/anonymous/Desktop/Sms/docs/screenshots/dashboard/desktop-1024-fa-light.png) (`1024×768` دسکتاپ فشرده)
- [tablet-768-fa-light.png](file:///home/anonymous/Desktop/Sms/docs/screenshots/dashboard/tablet-768-fa-light.png) (`768×1024` تبلت)
- [mobile-320-fa-light.png](file:///home/anonymous/Desktop/Sms/docs/screenshots/dashboard/mobile-320-fa-light.png) (نمای موبایل)

## ۴. نتایج تست و محدودیت‌های واقعی
- `php -l` روی تمام فایل‌های PHP: **PASS**
- `tests/server/test_server_integration.php` (با داده مصنوعی): **PASS**
- بازبینی بصری روی Chrome Headless: کسر `1 / 2` در RTL با `<bdi dir="ltr">` اصلاح شد و برچسب انگلیسی شمارنده سگمنت هم‌تراز گردید.
- **موارد بررسی‌نشده / وابسته به دستگاه فیزیکی:** تست تعاملی روی Safari واقعی iOS 12.5.8 (iPhone 5s) و تست سیم‌کارت فیزیکی **Hardware Verification Pending** است (شبیه‌سازی عرض ۳۲۰ پیکسل در کروم دسکتاپ جایگزین تست Safari واقعی iOS 12 نیست).

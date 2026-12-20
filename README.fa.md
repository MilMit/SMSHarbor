<div align="center">
  <img src="docs/brand/smsharbor-logo.svg" alt="لوگوی SMSHarbor" width="110" height="110" />
  <h1>SMSHarbor</h1>
  <p><strong>سیم‌کارت شما. پیام‌های شما. کنترل شما.</strong></p>
  <p>دروازه پیامک متن‌باز و خودمیزبان برای <strong>اندروید</strong>، <strong>آیفون جیلبریک‌شده</strong>، <strong>هاست اشتراکی PHP 8.2+</strong> و <strong>وردپرس / ووکامرس</strong></p>

  <p>
    <a href="https://github.com/MilMit/SMSHarbor/releases/tag/v0.9.0-pre"><img src="https://img.shields.io/badge/release-v0.9.0--pre-1677D2?style=for-the-badge" alt="نسخه v0.9.0-pre"></a>
    <img src="https://img.shields.io/badge/PHP-8.2%2B-777BB4?style=for-the-badge&logo=php&logoColor=white" alt="PHP 8.2+">
    <img src="https://img.shields.io/badge/Android-Gateway%20%7C%20Legacy-3DDC84?style=for-the-badge&logo=android&logoColor=black" alt="اندروید">
    <img src="https://img.shields.io/badge/iOS-12.5.8%20Chimera%20%7C%20Rootless-0FAEB8?style=for-the-badge&logo=apple&logoColor=white" alt="آیفون">
    <a href="LICENSE"><img src="https://img.shields.io/badge/license-MIT-10B981?style=for-the-badge" alt="لایسنس MIT"></a>
  </p>

  <p>
    <a href="README.md">🇬🇧 English README</a> •
    <a href="https://github.com/MilMit/SMSHarbor/releases/latest">📦 دانلود بسته‌های نصبی</a> •
    <a href="docs/ARCHITECTURE.md">📐 معماری</a> •
    <a href="docs/WORDPRESS.md">🛒 وردپرس و ووکامرس</a>
  </p>
</div>

---

## پیش‌نمایش داشبورد

<div align="center">
  <img src="docs/screenshots/dashboard/desktop-1440-fa-light.png" alt="داشبورد فارسی RTL اس‌ام‌اس هاربر" width="80%" />
</div>

---

## ویژگی‌های کلیدی
- **سازگار با هاست اشتراکی ایران (HTTPS 443):** بدون نیاز به Node.js، Redis یا Firebase — فقط PHP 8.2+ و MySQL/MariaDB یا SQLite.
- **اندروید (بدون روت):** سرویس پس‌زمینه پایدار، پشتیبانی از دوسیم‌کارت (`SubscriptionManager`)، خواندن شارژ با USSD و پیامک اپراتور، گزارش دقیق خطای ارسال و دلیوری، و حالت Local LAN (mDNS).
- **آیفون جیلبریک‌شده (`iOS 12.5.8 Chimera` و `iOS 15+ Rootless`):** دیمون سبک `smsharbord`، خواندن ایمن `sms.db`، ارسال باتری و نام اپراتور، راه‌اندازی خودکار پس از جیلبریک مجدد (`/etc/rc.d/`) و اپ سبک با کنسول لاگ زنده.
- **تقسیم کار هوشمند و کنترل هزینه:** قوانین مسیریابی (`high`/OTP، `normal`، `wordpress`، `csv_batch`)، سهمیه روزانه سیم‌کارت، هشدار خودکار کم‌شارژی (`sim.low_balance`)، ساعات سکوت شبانه و محاسبه هزینه هر خط.
- **پنل وب مدرن و دوزبانه:** طراحی واکنش‌گرا با فونت محلی `Vazirmatn`، آپدیت زنده ۵ ثانیه‌ای، رسم گرافیکی QR بدون CDN، گفتگوی دوطرفه، الگوها و مخاطبین، خروجی اکسل (CSV)، محدودیت ضد بروت‌فورس و 2FA TOTP.

## شفافیت فنی و امنیتی
- پاسخ `HTTP 202` در API یعنی **ثبت در صف (`QUEUED`)**، نه تحویل قطعی.
- پیام‌های با وضعیت مبهم (`UNKNOWN`) **هرگز** خودکار تکرار نمی‌شوند تا ارسال تکراری رخ ندهد.
- پیامک‌های شخصی و کدهای بانکی/ورود به صورت پیش‌فرض برای سایت‌ها ارسال نمی‌شوند.
- آیفون‌های عادی (بدون جیلبریک) فقط در نقش **Manager** هستند و ارسال خودکار سیم‌کارت در پس‌زمینه ندارند.

## راه‌اندازی سریع
1. **سرور:** فایل `SMSHarbor-Gateway-Server.zip` را از [Releases](https://github.com/MilMit/SMSHarbor/releases/latest) روی هاست PHP 8.2+ بریزید، ریشه دامنه را روی `server/public` بگذارید و `/install.php` را باز کنید.
2. **اندروید:** `SMSHarbor-Gateway-Android.apk` را نصب کنید و QR جفت‌سازی ۱۰ دقیقه‌ای را اسکن کنید.
3. **آیفون ۵اس (iOS 12.5.8 Chimera):** فایل `SMSHarbor-Gateway-iOS12-Rootful.deb` را با Filza / Sileo نصب کنید و QR را اسکن کنید.
4. **وردپرس و ووکامرس:** فایل `SMSHarbor-Gateway-WordPress.zip` را در وردپرس نصب و کلید API را وارد کنید.

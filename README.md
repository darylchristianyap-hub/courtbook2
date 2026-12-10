# CourtBook v3 (PHP + MySQL, XAMPP)

Pickleball court booking for one venue. HTML/CSS/JS frontend, PHP (PDO) backend, MySQL database.

**New in v3:** GCash payments with **your own QR code** (staff-verified) · **"court starts soon" reminders** (in-app bell + SMS) · **forgot password** by email · tidy admin sidebar · click/hover animations.
(v2 added: light/dark mode, multi-hour booking, avatars, PayMongo option, Pay later at venue.)

---
## A. Fresh install (XAMPP)
1. Install XAMPP (PHP 8.1+). Start **Apache** and **MySQL**.
2. Copy this folder into `htdocs` so you have `htdocs/courtbook/index.html`.
3. phpMyAdmin (http://localhost/phpmyadmin) > **Import** > `database/courtbook_db.sql`. **This wipes and recreates `courtbook_db`.**
4. Open **http://localhost/courtbook/**

## B. Upgrading an existing install (keeps all data)
Back up first (phpMyAdmin > Export). Replace the files (keep your `config/database.php`). Then import, in this order, only the ones you have not run yet:
`database/upgrade_v2.sql` (if coming from v1) and then **`database/upgrade_v3.sql`**. Both are safe to run twice. Do NOT import `courtbook_db.sql` on a live database.

Demo logins: admin@courtbook.test / Admin123! · staff@courtbook.test / Staff123! · maria@courtbook.test / Player123! (change them before real use).

---
## C. GCash with your own QR (default)
The QR in `assets/images/gcash-qr.png` is the one you provided. Flow: the player picks **GCash** > sees your QR and the **exact amount** > pays in their GCash/bank app > types the **reference number** from their receipt (and may attach a screenshot) > the booking shows *Payment submitted*.
**Nothing is marked paid by the player.** Staff open **Admin > Payments**, check the reference number and amount in the venue's GCash app (Transactions), then press **Verify** (booking is confirmed) or **Reject**. The court is held for 24 h while waiting (setting: verification window). The same reference number cannot be used twice. Receipts are private (only staff and the player can see them).
* Change the QR: **Admin > Payments > Upload a new QR** (JPG/PNG/WEBP, up to 3 MB), or "Use default QR".
* Static InstaPay QRs do not contain an amount, so the player types it; the screen shows the exact amount to enter.
* You can still switch to automatic checkout later: **Admin > Payments > PayMongo checkout** (needs your key, see section H).

## D. "Court starts soon" reminders
Confirmed bookings get **one** reminder N minutes before start (default **60**, change in Admin > Pricing > rules):
* **In the account:** a bell icon in the navbar with an unread badge, a pop-up message, and a banner on the booking page.
* **By SMS** (if the player added a PH mobile number and left "Text me a reminder" on in Profile).
Reminders fire while players use the site and from the scheduled task (section G), so SMS also go out when nobody has the site open.
**Real SMS:** copy `config/sms.sample.php` to `config/sms.php`, set `SMS_PROVIDER = 'semaphore'` and paste your Semaphore API key (https://semaphore.co; buy credits first). Until then SMS are only *logged* (Admin > Notifications shows every message and its status). Unpaid holds, cancelled and far-away bookings are never reminded; nobody is reminded twice.

## E. Forgot password
"Forgot password?" in the login box emails a single-use link (valid 60 min; a newer link cancels older ones; max 3 emails/hour per account). The page says the same thing whether or not the email exists. After a reset, other signed-in devices are signed out.
**Set up email:** copy `config/mail.sample.php` to `config/mail.php`. For Gmail: `MAIL_MODE='smtp'`, host `smtp.gmail.com`, port 587, security `tls`, your Gmail address, and a Google **App password** (Google Account > Security > 2-Step Verification > App passwords). Set `SITE_URL` in `config/payments.php` to your real address (needed so reset links cannot be forged).
Until you do, mode is `log` (development): emails are saved in the `mail_log` table (see them in Admin > Notifications, admin only) and the box tells you so.

## F. Features from v2 (unchanged)
Multi-hour bookings (one booking, overlaps impossible) · Pay later at the venue (staff press "Mark paid") · profile pictures + built-in avatars · light/dark theme · password eye icons · PH phone validation · PayMongo/GCash automatic checkout (optional).

## G. Scheduled task (recommended)
Windows Task Scheduler: Basic Task > every 1 minute > Start a program: `C:\xampp\php\php.exe` with arguments `C:\xampp\htdocs\courtbook\cron\expire_bookings.php`. It expires unpaid holds, sends reminders, completes past bookings and re-checks PayMongo payments.
Linux/macOS: `* * * * * /opt/lampp/bin/php /opt/lampp/htdocs/courtbook/cron/expire_bookings.php`

## H. Optional: PayMongo automatic GCash
Copy `config/payments.sample.php` to `config/payments.php`, paste your `sk_test_...` key and (for a public server) the webhook secret; then choose "PayMongo checkout" in Admin > Payments. A payment is Paid only when PayMongo's API confirms it server-to-server. Details are in the comments of that file.

## I. Security notes
Prepared statements; hashed passwords; HttpOnly + SameSite cookies; CSRF token on every POST (incl. uploads); role + ownership checks everywhere; login and reset throttling; reset tokens stored only as hashes; password change signs out other devices; uploads are content-checked, renamed, and cannot execute PHP; `config/ includes/ database/ cron/ tests/` and private upload folders are blocked from the web. Secrets live only in `config/*.php` or environment variables, never in HTML/JS.

## J. Something does not work? ("Cannot reach the server")
1. XAMPP Control Panel: both **Apache** and **MySQL** must show green "Running". (If Apache will not start, another program uses port 80, e.g. Skype or IIS: close it, or change Apache's port and open `http://localhost:8080/courtbook/`.)
2. Open the site as **http://localhost/courtbook/** (not by double-clicking the .html files).
3. Open **http://localhost/courtbook/check.php**: it checks PHP, the database, upgrade scripts, folders and that the API answers, and tells you the exact fix. (It only works on the same computer. Delete it when you put the site online.)

## K. Tests (optional)
`tests/api_test.py` (existing behaviour, 123 checks), `tests/api_test_v3.py` (v3 features, 72 checks), `tests/ui_smoke.js` (real pages in jsdom, 78 checks). They need a scratch database and the local mocks `tests/mock_paymongo.py` (also fakes Semaphore SMS) and `tests/mock_smtp.py`; see the header comment of each file.

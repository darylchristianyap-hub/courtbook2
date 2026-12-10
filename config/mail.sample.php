<?php
// Email (used for "forgot password"). Copy to config/mail.php and fill in. config/ is blocked from the web.
//   'smtp' = send through your mail server (recommended)    'mail' = PHP mail() (needs sendmail set up in XAMPP)
//   'log'  = do not send; store the email in the mail_log table (development only, default)
const MAIL_MODE      = 'smtp';
const MAIL_FROM      = 'darylchristian_yap@sjp2cd.edu';
const MAIL_FROM_NAME = 'CourtBook';
// SMTP example for Gmail: host smtp.gmail.com, port 587, security 'tls', user = your gmail, pass = a Google "App password"
const SMTP_HOST      = 'smtp.gmail.com';
const SMTP_PORT      = 587;
const SMTP_SECURITY  = 'tls';      // 'tls' (STARTTLS, port 587) | 'ssl' (port 465) | 'none'
const SMTP_USER      = 'darylchristian_yap@sjp2cd.edu';
const SMTP_PASS      = '';

<?php
// GCash payments via PayMongo (https://developers.paymongo.com).
// 1. Copy this file to  config/payments.php   2. Paste your keys.  config/ is blocked from the web by .htaccess.
// NEVER put these keys in HTML/JavaScript or commit them to a public repository.
//
// Sandbox: use your TEST secret key (sk_test_...). Live: use sk_live_... after PayMongo activates your account.
const PAYMONGO_SECRET_KEY    = 'sk_test_REPLACE_ME';
// Dashboard > Developers > Webhooks > create webhook for event "checkout_session.payment.paid"; copy its signing secret (whsk_...).
const PAYMONGO_WEBHOOK_SECRET = 'whsk_REPLACE_ME';
// Public address of this site, used for the "return to CourtBook" links after paying. No trailing slash.
const SITE_URL = 'http://localhost/courtbook';
// (Optional) override the API base URL. Leave empty for the real PayMongo API.
const PAYMONGO_API_BASE = '';

<?php
// SMS reminders ("your court starts soon"). Copy to config/sms.php and fill in. config/ is blocked from the web.
// Provider: Semaphore (https://semaphore.co), popular in the Philippines. Buy credits, create an API key.
//   'semaphore' = really send SMS     'log' = do not send, only record in the sms_log table (default, good for testing)     'off' = nothing
const SMS_PROVIDER      = 'log';
const SEMAPHORE_API_KEY = 'PASTE_YOUR_SEMAPHORE_API_KEY';
const SMS_SENDER_NAME   = '';   // optional approved sender name (e.g. 'COURTBOOK'); leave empty to use Semaphore's default

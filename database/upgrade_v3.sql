-- CourtBook upgrade v3 (run AFTER upgrade_v2.sql on an existing database; keeps all data; safe to run twice).
-- Adds: "starting soon" reminders (in-app + SMS), forgot-password, SMS/email logs.
USE courtbook_db;
ALTER TABLE users    ADD COLUMN IF NOT EXISTS sms_opt_in TINYINT(1) NOT NULL DEFAULT 1 AFTER phone_number;
ALTER TABLE users    ADD COLUMN IF NOT EXISTS pw_version INT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE bookings ADD COLUMN IF NOT EXISTS soon_reminder_sent TINYINT(1) NOT NULL DEFAULT 0 AFTER reminder_sent;
CREATE TABLE IF NOT EXISTS password_resets (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  token_hash CHAR(64) NOT NULL UNIQUE,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  ip VARCHAR(45) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_pr_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  KEY idx_pr_user (user_id, created_at)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS sms_log (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NULL, booking_id INT UNSIGNED NULL,
  phone VARCHAR(30) NOT NULL, message VARCHAR(480) NOT NULL,
  status ENUM('sent','failed','logged') NOT NULL, provider VARCHAR(20) NOT NULL, detail VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_sms_created (created_at)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS mail_log (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  to_email VARCHAR(150) NOT NULL, subject VARCHAR(200) NOT NULL, body MEDIUMTEXT NULL,
  status ENUM('sent','failed','logged') NOT NULL, mode VARCHAR(10) NOT NULL, detail VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_mail_created (created_at)
) ENGINE=InnoDB;
ALTER TABLE payments ADD COLUMN IF NOT EXISTS reference_no VARCHAR(40) NULL;
ALTER TABLE payments ADD COLUMN IF NOT EXISTS proof_image VARCHAR(120) NULL;
ALTER TABLE payments ADD COLUMN IF NOT EXISTS ref_active VARCHAR(40) GENERATED ALWAYS AS (IF(payment_status IN ('Pending','Paid'), reference_no, NULL)) STORED;
ALTER TABLE payments ADD UNIQUE INDEX IF NOT EXISTS uq_ref_active (ref_active);
-- bookings that are already over should never trigger a reminder
UPDATE bookings SET soon_reminder_sent = 1 WHERE CONCAT(booking_date, ' ', start_time) < NOW();
INSERT IGNORE INTO settings VALUES ('reminder_minutes','60'),('reminders_last_run','2000-01-01 00:00:00'),('gcash_mode','qr'),('gcash_qr_file','');

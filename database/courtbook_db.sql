-- CourtBook database export. Import in phpMyAdmin (Import tab) or: mysql -u root < courtbook_db.sql  
SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS password_resets, sms_log, mail_log, login_attempts, booking_slots, notifications, payments, bookings, court_blocks, pricing, courts, settings, users;
SET FOREIGN_KEY_CHECKS = 1;

CREATE TABLE users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  full_name VARCHAR(100) NOT NULL,
  email VARCHAR(150) NOT NULL UNIQUE,
  password VARCHAR(255) NOT NULL,
  phone_number VARCHAR(30) NULL,
  pw_version INT UNSIGNED NOT NULL DEFAULT 0, -- bumped on every password change; sessions from before it are signed out
  sms_opt_in TINYINT(1) NOT NULL DEFAULT 1,   -- text me a reminder before my booking
  avatar VARCHAR(120) NULL,                -- 'preset:<name>' or 'upload:<file>'; NULL = default avatar
  role ENUM('admin','staff','player') NOT NULL DEFAULT 'player',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE courts (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  court_name VARCHAR(60) NOT NULL UNIQUE,
  description VARCHAR(255) NULL,
  hourly_rate DECIMAL(10,2) NOT NULL CHECK (hourly_rate >= 0),
  status ENUM('available','maintenance','inactive') NOT NULL DEFAULT 'available',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE bookings (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  booking_reference VARCHAR(20) NOT NULL UNIQUE,
  user_id INT UNSIGNED NULL,              -- NULL for walk-ins
  guest_name VARCHAR(100) NULL,
  court_id INT UNSIGNED NOT NULL,
  booking_date DATE NOT NULL,
  start_time TIME NOT NULL,
  end_time TIME NOT NULL,
  total_amount DECIMAL(10,2) NOT NULL,
  payment_status ENUM('Unpaid','Pending','Partially Paid','Paid','Refunded','Pay at Venue') NOT NULL DEFAULT 'Unpaid',
  booking_status ENUM('Pending','Confirmed','Cancelled','Completed','No-show','Expired') NOT NULL DEFAULT 'Pending',
  duration_hours TINYINT UNSIGNED NOT NULL DEFAULT 1,
  pay_at_venue TINYINT(1) NOT NULL DEFAULT 0,
  held_until DATETIME NULL,
  reminder_sent TINYINT(1) NOT NULL DEFAULT 0,        -- day-before reminder
  soon_reminder_sent TINYINT(1) NOT NULL DEFAULT 0,   -- "starting soon" reminder (in-app + SMS)
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  -- 1 while the booking occupies the slot, NULL once cancelled/expired (UNIQUE ignores NULLs)
  active_slot TINYINT GENERATED ALWAYS AS (IF(booking_status IN ('Pending','Confirmed','Completed','No-show'), 1, NULL)) STORED,
  CONSTRAINT fk_b_user  FOREIGN KEY (user_id)  REFERENCES users(id)  ON DELETE SET NULL,
  CONSTRAINT fk_b_court FOREIGN KEY (court_id) REFERENCES courts(id),
  CONSTRAINT chk_times CHECK (end_time > start_time),
  -- the double-booking guard: one live booking per court + date + hour, enforced by MySQL itself
  UNIQUE KEY uq_active_slot (court_id, booking_date, start_time, active_slot),
  KEY idx_b_user (user_id), KEY idx_b_status (booking_status, held_until), KEY idx_b_date (booking_date)
) ENGINE=InnoDB;

-- One row per reserved hour of every live booking: this is what makes multi-hour bookings safe.
-- (rows are removed when a booking is cancelled/expired). UNIQUE = no two bookings can ever own the same court-hour.
CREATE TABLE booking_slots (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  booking_id INT UNSIGNED NOT NULL,
  court_id INT UNSIGNED NOT NULL,
  slot_date DATE NOT NULL,
  slot_hour TINYINT UNSIGNED NOT NULL,
  CONSTRAINT fk_bs_booking FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE,
  CONSTRAINT fk_bs_court   FOREIGN KEY (court_id)   REFERENCES courts(id),
  UNIQUE KEY uq_slot (court_id, slot_date, slot_hour),
  KEY idx_bs_booking (booking_id)
) ENGINE=InnoDB;

CREATE TABLE payments (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  booking_id INT UNSIGNED NOT NULL,
  transaction_reference VARCHAR(30) NOT NULL UNIQUE,
  payment_method VARCHAR(30) NOT NULL,
  payment_type ENUM('deposit','full','balance') NOT NULL DEFAULT 'full',
  amount DECIMAL(10,2) NOT NULL CHECK (amount > 0),
  payment_status ENUM('Pending','Paid','Rejected','Refunded','Failed','Expired') NOT NULL DEFAULT 'Pending',
  is_test TINYINT(1) NOT NULL DEFAULT 1,
  gateway VARCHAR(20) NULL,               -- 'paymongo' for GCash; NULL for manual/legacy payments
  gateway_session_id VARCHAR(80) NULL UNIQUE,
  gateway_payment_id VARCHAR(80) NULL,
  checkout_url VARCHAR(600) NULL,
  expires_at DATETIME NULL,
  failure_reason VARCHAR(120) NULL,
  reference_no VARCHAR(40) NULL,            -- GCash reference number typed by the player (manual QR payments)
  proof_image VARCHAR(120) NULL,           -- optional receipt screenshot (served only to staff / the owner)
  ref_active VARCHAR(40) GENERATED ALWAYS AS (IF(payment_status IN ('Pending','Paid'), reference_no, NULL)) STORED,
  verified_by INT UNSIGNED NULL,
  payment_date DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_ref_active (ref_active),   -- the same GCash reference can't pay two bookings
  CONSTRAINT fk_p_booking  FOREIGN KEY (booking_id)  REFERENCES bookings(id) ON DELETE CASCADE,
  CONSTRAINT fk_p_verifier FOREIGN KEY (verified_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE court_blocks (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  court_id INT UNSIGNED NOT NULL,
  block_date DATE NOT NULL,
  start_time TIME NOT NULL,
  end_time TIME NOT NULL,
  reason VARCHAR(150) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_cb_court FOREIGN KEY (court_id) REFERENCES courts(id) ON DELETE CASCADE,
  CONSTRAINT chk_block_times CHECK (end_time > start_time),
  KEY idx_block (court_id, block_date)
) ENGINE=InnoDB;

CREATE TABLE pricing (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  court_id INT UNSIGNED NOT NULL,
  pricing_type ENUM('peak','off-peak') NOT NULL,
  start_time TIME NOT NULL,
  end_time TIME NOT NULL,
  hourly_rate DECIMAL(10,2) NOT NULL CHECK (hourly_rate >= 0),
  CONSTRAINT fk_pr_court FOREIGN KEY (court_id) REFERENCES courts(id) ON DELETE CASCADE,
  UNIQUE KEY uq_court_type (court_id, pricing_type)
) ENGINE=InnoDB;

CREATE TABLE notifications (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  title VARCHAR(120) NOT NULL,
  message VARCHAR(500) NOT NULL,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_n_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  KEY idx_n_user (user_id, is_read)
) ENGINE=InnoDB;

CREATE TABLE settings (setting_key VARCHAR(40) PRIMARY KEY, setting_value VARCHAR(40) NOT NULL) ENGINE=InnoDB;
CREATE TABLE login_attempts (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, email VARCHAR(150) NOT NULL, ip VARCHAR(45) NOT NULL, attempted_at DATETIME NOT NULL, KEY idx_la (email, ip, attempted_at)) ENGINE=InnoDB;

CREATE TABLE password_resets (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  token_hash CHAR(64) NOT NULL UNIQUE,     -- only a SHA-256 hash is stored, never the token itself
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  ip VARCHAR(45) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_pr_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  KEY idx_pr_user (user_id, created_at)
) ENGINE=InnoDB;
CREATE TABLE sms_log (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NULL, booking_id INT UNSIGNED NULL,
  phone VARCHAR(30) NOT NULL, message VARCHAR(480) NOT NULL,
  status ENUM('sent','failed','logged') NOT NULL, provider VARCHAR(20) NOT NULL, detail VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_sms_created (created_at)
) ENGINE=InnoDB;
CREATE TABLE mail_log (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  to_email VARCHAR(150) NOT NULL, subject VARCHAR(200) NOT NULL,
  body MEDIUMTEXT NULL,                    -- stored only in "log" (development) mode
  status ENUM('sent','failed','logged') NOT NULL, mode VARCHAR(10) NOT NULL, detail VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_mail_created (created_at)
) ENGINE=InnoDB;

-- ===== Starter data =====
INSERT INTO settings VALUES ('open_time','06:00'),('close_time','22:00'),('advance_days','14'),('hold_minutes','10'),
  ('verify_window_hours','24'),('deposit_percent','30'),('free_cancel_hours','24'),
  ('max_hours','8'),('gcash_window_minutes','30'),('max_pay_later','3'),
  ('reminder_minutes','60'),('reminders_last_run','2000-01-01 00:00:00'),
  ('gcash_mode','qr'),('gcash_qr_file','');

-- Demo accounts: admin@courtbook.test / Admin123!   staff@courtbook.test / Staff123!   maria@courtbook.test / Player123!
-- Change these passwords before any real use.
INSERT INTO users (full_name, email, password, phone_number, role) VALUES
 ('Venue Admin','admin@courtbook.test','$2y$10$3BnlvwS4cIeu6OE23.vuOeW55MBvp3HN2RqZijf54h0bawnWdpK6.','0917 000 0001','admin'),
 ('Front Desk Staff','staff@courtbook.test','$2y$10$ULv3g3koHhtREQ4AFbBIx.3w.18cVB.SxhdRfi2Z2phAfvZXCCK2G','0917 000 0002','staff'),
 ('Maria Santos','maria@courtbook.test','$2y$10$7u8iD.gmsUXumhiLprxESOW0VzfYCfmtj4JNozSUusfJrUIOrnuYy','0917 000 0003','player');

INSERT INTO courts (court_name, description, hourly_rate) VALUES
 ('Court 1','Indoor, featured court',250),('Court 2','Indoor',250),('Court 3','Indoor',250),('Court 4','Indoor',250);
INSERT INTO pricing (court_id, pricing_type, start_time, end_time, hourly_rate)
 SELECT id, 'peak', '17:00:00', '22:00:00', 350 FROM courts;
INSERT INTO pricing (court_id, pricing_type, start_time, end_time, hourly_rate)
 SELECT id, 'off-peak', '06:00:00', '17:00:00', 250 FROM courts;

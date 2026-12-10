-- CourtBook upgrade v2. Run this on an EXISTING database (phpMyAdmin > courtbook_db > Import). It keeps all your data.
-- Adds: avatars, multi-hour bookings, GCash/PayMongo payment fields, "Pay at Venue". Safe to run more than once. (XAMPP = MariaDB.)
USE courtbook_db;

ALTER TABLE users    ADD COLUMN IF NOT EXISTS avatar VARCHAR(120) NULL AFTER phone_number;
ALTER TABLE bookings ADD COLUMN IF NOT EXISTS duration_hours TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER total_amount;
ALTER TABLE bookings ADD COLUMN IF NOT EXISTS pay_at_venue TINYINT(1) NOT NULL DEFAULT 0 AFTER duration_hours;
ALTER TABLE bookings MODIFY payment_status ENUM('Unpaid','Pending','Partially Paid','Paid','Refunded','Pay at Venue') NOT NULL DEFAULT 'Unpaid';
ALTER TABLE payments MODIFY payment_status ENUM('Pending','Paid','Rejected','Refunded','Failed','Expired') NOT NULL DEFAULT 'Pending';
ALTER TABLE payments ADD COLUMN IF NOT EXISTS gateway VARCHAR(20) NULL;
ALTER TABLE payments ADD COLUMN IF NOT EXISTS gateway_session_id VARCHAR(80) NULL;
ALTER TABLE payments ADD COLUMN IF NOT EXISTS gateway_payment_id VARCHAR(80) NULL;
ALTER TABLE payments ADD COLUMN IF NOT EXISTS checkout_url VARCHAR(600) NULL;
ALTER TABLE payments ADD COLUMN IF NOT EXISTS expires_at DATETIME NULL;
ALTER TABLE payments ADD COLUMN IF NOT EXISTS failure_reason VARCHAR(120) NULL;
ALTER TABLE payments ADD UNIQUE INDEX IF NOT EXISTS uq_gateway_session (gateway_session_id);

CREATE TABLE IF NOT EXISTS booking_slots (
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

-- carry existing bookings over: duration + one slot row per hour they already occupy
UPDATE bookings SET duration_hours = GREATEST(1, HOUR(end_time) - HOUR(start_time)) WHERE duration_hours = 1 AND HOUR(end_time) - HOUR(start_time) > 1;
INSERT IGNORE INTO booking_slots (booking_id, court_id, slot_date, slot_hour)
  SELECT b.id, b.court_id, b.booking_date, HOUR(b.start_time) + n.i
  FROM bookings b JOIN (SELECT 0 i UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9 UNION SELECT 10 UNION SELECT 11) n ON n.i < b.duration_hours
  WHERE b.booking_status IN ('Pending','Confirmed','Completed','No-show');

INSERT IGNORE INTO settings VALUES ('max_hours','8'),('gcash_window_minutes','30'),('max_pay_later','3');

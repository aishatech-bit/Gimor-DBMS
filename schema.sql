-- ================================================================
--  GILMOR ENGINEERING (NIGERIA) LIMITED
--  MIS Database Schema  |  MySQL 8.0+  |  utf8mb4
-- ================================================================

-- NOTE: Hosted DB import tools often do not allow CREATE DATABASE/USE.
-- Remove or ignore the next two lines when importing into InfinityFree or other shared hosting.
-- CREATE DATABASE IF NOT EXISTS gilmor_mis
--   CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
-- USE gilmor_mis;

-- ── 1. REFERENCE / LOOKUP TABLES (3NF) ───────────────────────

CREATE TABLE services (
  id          TINYINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slug        VARCHAR(40)  NOT NULL UNIQUE,
  name        VARCHAR(120) NOT NULL,
  description TEXT,
  is_active   TINYINT(1)   NOT NULL DEFAULT 1,
  sort_order  TINYINT      NOT NULL DEFAULT 0,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

INSERT INTO services (slug, name, sort_order) VALUES
  ('civil',      'Civil & Structural Engineering', 1),
  ('electrical', 'Power & Electrical Installation', 2),
  ('water',      'Water Works',                    3),
  ('building',   'Building Construction',          4),
  ('roads',      'Roads & Infrastructure',         5),
  ('pm',         'Project Management',             6);

CREATE TABLE nigerian_states (
  id          TINYINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(60)   NOT NULL UNIQUE,
  region      VARCHAR(40),
  cost_index  DECIMAL(4,2)  NOT NULL DEFAULT 1.00
) ENGINE=InnoDB;

INSERT INTO nigerian_states (name, region, cost_index) VALUES
  ('Abuja (FCT)',   'North Central', 1.00),
  ('Lagos',         'South West',    1.10),
  ('Kano',          'North West',    0.90),
  ('Port Harcourt', 'South South',   0.85),
  ('Ibadan',        'South West',    0.80),
  ('Other',         'Various',       0.75);

-- ── 2. CONTACTS  (unified person/company record) ──────────────

CREATE TABLE contacts (
  id          INT UNSIGNED  AUTO_INCREMENT PRIMARY KEY,
  full_name   VARCHAR(120)  NOT NULL,
  email       VARCHAR(180)  NOT NULL,
  phone       VARCHAR(30),
  password_hash VARCHAR(255) NULL,
  company     VARCHAR(120),
  source      ENUM('booking','estimate','inquiry','chat') NOT NULL DEFAULT 'inquiry',
  lead_score  TINYINT UNSIGNED NOT NULL DEFAULT 0,
  ip_address  VARCHAR(45),
  user_agent  VARCHAR(300),
  created_at  TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_email (email),
  INDEX idx_source  (source),
  INDEX idx_created (created_at)
) ENGINE=InnoDB;

-- ── 3. CONSULTATION BOOKINGS ──────────────────────────────────

CREATE TABLE bookings (
  id              INT UNSIGNED    AUTO_INCREMENT PRIMARY KEY,
  contact_id      INT UNSIGNED    NOT NULL,
  service_id      TINYINT UNSIGNED NOT NULL,
  preferred_date  DATE,
  time_slot       VARCHAR(20),
  message         TEXT,
  status          ENUM('pending','confirmed','completed','cancelled','no_show')
                  NOT NULL DEFAULT 'pending',
  staff_notes     TEXT,
  confirmed_at    TIMESTAMP NULL,
  completed_at    TIMESTAMP NULL,
  email_sent      TINYINT(1) NOT NULL DEFAULT 0,
  created_at      TIMESTAMP  NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      TIMESTAMP  NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_bk_contact FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE CASCADE,
  CONSTRAINT fk_bk_service FOREIGN KEY (service_id) REFERENCES services(id),
  INDEX idx_status  (status),
  INDEX idx_date    (preferred_date),
  INDEX idx_created (created_at)
) ENGINE=InnoDB;

-- ── 4. COST ESTIMATES  (MIS demand logging) ───────────────────

CREATE TABLE estimates (
  id            INT UNSIGNED    AUTO_INCREMENT PRIMARY KEY,
  contact_id    INT UNSIGNED    NULL,
  service_id    TINYINT UNSIGNED NOT NULL,
  state_id      TINYINT UNSIGNED NOT NULL,
  project_scale ENUM('small','medium','large','mega') NOT NULL,
  timeline_pref ENUM('standard','accelerated','flexible') NOT NULL DEFAULT 'standard',
  timeline_mult DECIMAL(4,2)   NOT NULL DEFAULT 1.00,
  est_low       BIGINT UNSIGNED NOT NULL,
  est_high      BIGINT UNSIGNED NOT NULL,
  converted     TINYINT(1)     NOT NULL DEFAULT 0,
  ip_address    VARCHAR(45),
  created_at    TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_est_contact FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE SET NULL,
  CONSTRAINT fk_est_service FOREIGN KEY (service_id) REFERENCES services(id),
  CONSTRAINT fk_est_state   FOREIGN KEY (state_id)   REFERENCES nigerian_states(id),
  INDEX idx_service (service_id),
  INDEX idx_scale   (project_scale),
  INDEX idx_created (created_at)
) ENGINE=InnoDB;

-- ── 5. GENERAL INQUIRIES ─────────────────────────────────────

CREATE TABLE inquiries (
  id          INT UNSIGNED  AUTO_INCREMENT PRIMARY KEY,
  contact_id  INT UNSIGNED  NULL,
  channel     ENUM('website','chat','phone','email') NOT NULL DEFAULT 'website',
  subject     VARCHAR(200),
  message     TEXT          NOT NULL,
  status      ENUM('new','read','replied','closed') NOT NULL DEFAULT 'new',
  reply_text  TEXT,
  replied_at  TIMESTAMP NULL,
  ip_address  VARCHAR(45),
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_inq_contact FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE SET NULL,
  INDEX idx_status  (status),
  INDEX idx_created (created_at)
) ENGINE=InnoDB;

-- ── 6. ADMIN USERS ───────────────────────────────────────────

CREATE TABLE admin_users (
  id            INT UNSIGNED  AUTO_INCREMENT PRIMARY KEY,
  username      VARCHAR(60)   NOT NULL UNIQUE,
  email         VARCHAR(180)  NOT NULL UNIQUE,
  password_hash VARCHAR(255)  NOT NULL,
  full_name     VARCHAR(120)  NOT NULL,
  role          ENUM('super_admin','admin','staff') NOT NULL DEFAULT 'staff',
  last_login    TIMESTAMP NULL,
  is_active     TINYINT(1)   NOT NULL DEFAULT 1,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ── 7. AUDIT LOG ─────────────────────────────────────────────

CREATE TABLE audit_log (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  admin_id    INT UNSIGNED NULL,
  action      VARCHAR(80)  NOT NULL,
  entity      VARCHAR(60),
  entity_id   INT UNSIGNED,
  detail      JSON,
  ip_address  VARCHAR(45),
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_action  (action),
  INDEX idx_created (created_at),
  INDEX idx_ip      (ip_address)
) ENGINE=InnoDB;

-- ── 8. MIS VIEWS (disabled for shared hosting compatibility) ───
--
-- The hosting environment used by this deployment does not allow
-- CREATE VIEW privileges for the database user. The application
-- now runs equivalent queries directly in PHP instead of relying
-- on stored views.
--
-- If you want to enable views on a host that supports them, restore
-- the CREATE OR REPLACE VIEW definitions from source control.

-- ── 9. TRIGGER: auto-increment lead score ────────────────────

DELIMITER $$
CREATE TRIGGER trg_estimate_lead_score
AFTER INSERT ON estimates FOR EACH ROW
BEGIN
  IF NEW.contact_id IS NOT NULL THEN
    UPDATE contacts SET lead_score = lead_score + 5 WHERE id = NEW.contact_id;
  END IF;
END$$

CREATE TRIGGER trg_booking_lead_score
AFTER INSERT ON bookings FOR EACH ROW
BEGIN
  UPDATE contacts SET lead_score = lead_score + 20 WHERE id = NEW.contact_id;
END$$
DELIMITER ;

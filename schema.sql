-- Esquema inicial del Sistema de Control Horario QR.
-- Base nueva e independiente; no reutiliza la base de CONTROL_HORAS.

CREATE DATABASE IF NOT EXISTS control_horario_qr
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE control_horario_qr;

CREATE TABLE schedules (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(100) NOT NULL,
  schedule_type ENUM('fixed', 'flexible') NOT NULL,
  start_time TIME NULL,
  end_time TIME NULL,
  expected_minutes_per_day SMALLINT UNSIGNED NOT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_schedules_name (name),
  CONSTRAINT chk_schedules_times CHECK (
    (schedule_type = 'fixed' AND start_time IS NOT NULL AND end_time IS NOT NULL)
    OR (schedule_type = 'flexible' AND start_time IS NULL AND end_time IS NULL)
  )
) ENGINE=InnoDB;

CREATE TABLE schedule_work_days (
  schedule_id BIGINT UNSIGNED NOT NULL,
  weekday TINYINT UNSIGNED NOT NULL COMMENT '1 = lunes, ... 7 = domingo',
  PRIMARY KEY (schedule_id, weekday),
  CONSTRAINT chk_schedule_work_days_weekday CHECK (weekday BETWEEN 1 AND 7),
  CONSTRAINT fk_schedule_work_days_schedule
    FOREIGN KEY (schedule_id) REFERENCES schedules (id)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE admin_users (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  username VARCHAR(80) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_admin_users_username (username)
) ENGINE=InnoDB;

CREATE TABLE employees (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  full_name VARCHAR(150) NOT NULL,
  username VARCHAR(80) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  schedule_id BIGINT UNSIGNED NOT NULL,
  pay_day TINYINT UNSIGNED NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_employees_username (username),
  KEY ix_employees_schedule (schedule_id),
  CONSTRAINT fk_employees_schedule
    FOREIGN KEY (schedule_id) REFERENCES schedules (id)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE employee_schedule_history (
  employee_id BIGINT UNSIGNED NOT NULL,
  schedule_id BIGINT UNSIGNED NOT NULL,
  effective_from DATE NOT NULL,
  changed_by_admin_id BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (employee_id, effective_from),
  KEY ix_employee_schedule_history_schedule (schedule_id),
  CONSTRAINT fk_employee_schedule_history_employee
    FOREIGN KEY (employee_id) REFERENCES employees (id)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT fk_employee_schedule_history_schedule
    FOREIGN KEY (schedule_id) REFERENCES schedules (id)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT fk_employee_schedule_history_admin
    FOREIGN KEY (changed_by_admin_id) REFERENCES admin_users (id)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE attendance_days (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  employee_id BIGINT UNSIGNED NOT NULL,
  work_date DATE NOT NULL,
  entry_at DATETIME NULL,
  exit_at DATETIME NULL,
  worked_minutes SMALLINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_attendance_days_employee_date (employee_id, work_date),
  KEY ix_attendance_days_date (work_date),
  CONSTRAINT fk_attendance_days_employee
    FOREIGN KEY (employee_id) REFERENCES employees (id)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT chk_attendance_days_exit_after_entry CHECK (
    exit_at IS NULL OR entry_at IS NULL OR exit_at >= entry_at
  )
) ENGINE=InnoDB;

CREATE TABLE attendance_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  employee_id BIGINT UNSIGNED NOT NULL,
  occurred_at DATETIME NOT NULL,
  event_type ENUM('entry', 'exit') NOT NULL,
  source ENUM('qr', 'admin') NOT NULL DEFAULT 'qr',
  created_by_admin_id BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_attendance_events_employee_time (employee_id, occurred_at),
  CONSTRAINT fk_attendance_events_employee
    FOREIGN KEY (employee_id) REFERENCES employees (id)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT fk_attendance_events_admin
    FOREIGN KEY (created_by_admin_id) REFERENCES admin_users (id)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE absences (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  employee_id BIGINT UNSIGNED NOT NULL,
  absence_date DATE NOT NULL,
  explanation TEXT NOT NULL,
  evidence_type ENUM('medical_certificate', 'explanation') NOT NULL,
  status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
  reviewed_by_admin_id BIGINT UNSIGNED NULL,
  reviewed_at DATETIME NULL,
  review_note VARCHAR(500) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_absences_employee_date (employee_id, absence_date),
  KEY ix_absences_status_date (status, absence_date),
  CONSTRAINT fk_absences_employee
    FOREIGN KEY (employee_id) REFERENCES employees (id)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT fk_absences_reviewed_by
    FOREIGN KEY (reviewed_by_admin_id) REFERENCES admin_users (id)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT chk_absences_review_fields CHECK (
    (status = 'pending' AND reviewed_by_admin_id IS NULL AND reviewed_at IS NULL)
    OR (status IN ('approved', 'rejected') AND reviewed_by_admin_id IS NOT NULL AND reviewed_at IS NOT NULL)
  )
) ENGINE=InnoDB;

CREATE TABLE app_settings (
  setting_key VARCHAR(100) NOT NULL,
  setting_value VARCHAR(500) NOT NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (setting_key)
) ENGINE=InnoDB;

-- Horarios iniciales acordados.
INSERT INTO schedules (name, schedule_type, start_time, end_time, expected_minutes_per_day)
VALUES
  ('General 07:00-16:00', 'fixed', '07:00:00', '16:00:00', 540),
  ('Diseño 08:00-16:00', 'fixed', '08:00:00', '16:00:00', 480),
  ('Flexible 6 horas', 'flexible', NULL, NULL, 360);

-- La tolerancia se deja sin valor operativo hasta que se acuerde su regla.
INSERT INTO app_settings (setting_key, setting_value)
VALUES ('timezone', 'America/Argentina/Buenos_Aires');

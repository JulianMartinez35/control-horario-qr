-- Migración 003: legajo por empleado + vacaciones traídas del sistema de gestión de vacaciones.
-- Ejecutar UNA sola vez en phpMyAdmin, con la base del fichaje ya seleccionada,
-- ANTES de subir los archivos PHP nuevos.

-- 1) Legajo: texto (VARCHAR) para conservar los ceros adelante (001, 002...).
--    Único; los empleados sin legajo quedan en NULL (MySQL permite varios NULL).
ALTER TABLE employees
  ADD COLUMN legajo VARCHAR(20) NULL AFTER full_name,
  ADD UNIQUE KEY uq_employees_legajo (legajo);

-- 2) Vacaciones aprobadas (copia local, se refresca desde el sistema de vacaciones).
--    Se relacionan por legajo, no por nombre.
CREATE TABLE IF NOT EXISTS employee_vacations (
  request_id BIGINT UNSIGNED NOT NULL,
  legajo VARCHAR(20) NOT NULL,
  start_date DATE NOT NULL,
  end_date DATE NOT NULL,
  synced_at DATETIME NOT NULL,
  PRIMARY KEY (request_id),
  KEY ix_employee_vacations_legajo (legajo, start_date, end_date),
  CONSTRAINT chk_employee_vacations_range CHECK (end_date >= start_date)
) ENGINE=InnoDB;

-- 3) Estado de la última sincronización (una sola fila, id = 1).
CREATE TABLE IF NOT EXISTS vacation_sync (
  id TINYINT UNSIGNED NOT NULL,
  synced_at DATETIME NULL,
  attempted_at DATETIME NULL,
  last_count INT UNSIGNED NULL,
  last_error VARCHAR(255) NULL,
  PRIMARY KEY (id)
) ENGINE=InnoDB;

-- 4) Feriados: app/holidays.php usa estas dos tablas pero no estaban en ningún
--    schema ni migración del proyecto. Si ya existen en tu base, esto no hace nada.
CREATE TABLE IF NOT EXISTS holidays (
  holiday_date DATE NOT NULL,
  name VARCHAR(150) NOT NULL,
  holiday_type VARCHAR(20) NOT NULL DEFAULT 'inamovible',
  source VARCHAR(10) NOT NULL DEFAULT 'api',
  PRIMARY KEY (holiday_date)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS holiday_sync (
  year_number SMALLINT UNSIGNED NOT NULL,
  synced_at DATETIME NULL,
  attempted_at DATETIME NULL,
  PRIMARY KEY (year_number)
) ENGINE=InnoDB;

-- Día del mes en que cobra cada empleado (ej. 5 o 26). NULL = sin definir.
-- Ejecutar una sola vez sobre la base existente (phpMyAdmin con la base ya seleccionada).
ALTER TABLE employees
  ADD COLUMN pay_day TINYINT UNSIGNED NULL AFTER schedule_id;

USE control_horario_qr;

CREATE TABLE IF NOT EXISTS employee_schedule_history (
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

INSERT IGNORE INTO employee_schedule_history (employee_id, schedule_id, effective_from)
SELECT id, schedule_id, DATE(created_at)
FROM employees;

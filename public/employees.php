<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/auth.php';

start_app_session();
$user = current_user();

if ($user === null) {
    header('Location: login.php');
    exit;
}

if ($user['role'] !== 'admin') {
    http_response_code(403);
    exit('No tenés permiso para acceder a esta página.');
}

$error = null;
$success = $_SESSION['flash_success'] ?? null;
unset($_SESSION['flash_success']);
$fullName = '';
$username = '';
$password = '';
$formScheduleId = '';
$formPayDay = '';
$formLegajo = '';
$formActive = true;
$editingEmployeeId = null;
$formEmployeeId = '';
$formIsEdit = false;
$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($requestMethod === 'POST') {
    $formEmployeeId = trim((string) ($_POST['employee_id'] ?? ''));
    $formIsEdit = $formEmployeeId !== '';
    $parsedEmployeeId = $formIsEdit
        ? filter_var($formEmployeeId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
        : null;
    $editingEmployeeId = $parsedEmployeeId === false || $parsedEmployeeId === null ? null : (int) $parsedEmployeeId;
    $fullName = trim((string) ($_POST['full_name'] ?? ''));
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $formScheduleId = (string) ($_POST['schedule_id'] ?? '');
    $scheduleId = filter_var($formScheduleId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $formActive = isset($_POST['active']);
    $formPayDay = trim((string) ($_POST['pay_day'] ?? ''));
    $payDay = $formPayDay === ''
        ? null
        : filter_var($formPayDay, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 31]]);
    // Legajo: texto (conserva los ceros adelante, ej. 001). Vacío = sin legajo.
    $formLegajo = trim((string) ($_POST['legajo'] ?? ''));
    $legajo = $formLegajo === ''
        ? null
        : (preg_match('/^[A-Za-z0-9._-]{1,20}$/', $formLegajo) === 1 ? $formLegajo : false);

    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        $error = 'El formulario venció. Actualizá la página e intentá de nuevo.';
    } elseif ($legajo === false) {
        $error = 'El legajo solo puede tener letras, números, punto o guion (hasta 20 caracteres).';
    } elseif (($formIsEdit && $editingEmployeeId === null)
        || $fullName === '' || $username === '' || strlen($fullName) > 150 || strlen($username) > 80
        || ($formIsEdit && $password !== '' && strlen($password) < 8)
        || (!$formIsEdit && strlen($password) < 8)
        || $scheduleId === false || $scheduleId === null
        || $payDay === false) {
        $error = 'Completá los campos requeridos. La contraseña nueva debe tener al menos 8 caracteres.';
    } else {
        try {
            $pdo = database_connection();
            $scheduleCheck = $pdo->prepare('SELECT id FROM schedules WHERE id = :id AND active = 1');
            $scheduleCheck->execute(['id' => $scheduleId]);
            if ($scheduleCheck->fetch() === false) {
                throw new DomainException('Elegí un horario válido.');
            }

            if ($formIsEdit) {
                $employeeCheck = $pdo->prepare('SELECT id, schedule_id FROM employees WHERE id = :id');
                $employeeCheck->execute(['id' => $editingEmployeeId]);
                $existingEmployee = $employeeCheck->fetch();
                if ($existingEmployee === false) {
                    throw new DomainException('No se encontró el empleado que querés editar.');
                }

                $pdo->beginTransaction();
                try {
                    if ($password === '') {
                        $update = $pdo->prepare(
                            'UPDATE employees
                             SET full_name = :full_name, username = :username, schedule_id = :schedule_id,
                                 pay_day = :pay_day, legajo = :legajo, active = :active
                             WHERE id = :id'
                        );
                        $update->execute([
                            'full_name' => $fullName,
                            'username' => $username,
                            'schedule_id' => $scheduleId,
                            'pay_day' => $payDay,
                            'legajo' => $legajo,
                            'active' => $formActive ? 1 : 0,
                            'id' => $editingEmployeeId,
                        ]);
                    } else {
                        $update = $pdo->prepare(
                            'UPDATE employees
                             SET full_name = :full_name, username = :username, password_hash = :password_hash,
                                 schedule_id = :schedule_id, pay_day = :pay_day, legajo = :legajo, active = :active
                             WHERE id = :id'
                        );
                        $update->execute([
                            'full_name' => $fullName,
                            'username' => $username,
                            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                            'schedule_id' => $scheduleId,
                            'pay_day' => $payDay,
                            'legajo' => $legajo,
                            'active' => $formActive ? 1 : 0,
                            'id' => $editingEmployeeId,
                        ]);
                    }

                    if ((int) $existingEmployee['schedule_id'] !== (int) $scheduleId) {
                        $historyUpdate = $pdo->prepare(
                            'INSERT INTO employee_schedule_history
                                (employee_id, schedule_id, effective_from, changed_by_admin_id)
                             VALUES (:employee_id, :schedule_id, :effective_from, :admin_id)
                             ON DUPLICATE KEY UPDATE
                                schedule_id = :replacement_schedule_id,
                                changed_by_admin_id = :replacement_admin_id'
                        );
                        $adminId = (int) $user['id'];
                        $historyUpdate->execute([
                            'employee_id' => $editingEmployeeId,
                            'schedule_id' => $scheduleId,
                            'effective_from' => (new DateTimeImmutable('today'))->format('Y-m-d'),
                            'admin_id' => $adminId,
                            'replacement_schedule_id' => $scheduleId,
                            'replacement_admin_id' => $adminId,
                        ]);
                    }

                    $pdo->commit();
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $exception;
                }

                $_SESSION['flash_success'] = 'Empleado actualizado correctamente.';
            } else {
                $pdo->beginTransaction();
                try {
                    $insert = $pdo->prepare(
                        'INSERT INTO employees (full_name, legajo, username, password_hash, schedule_id, pay_day)
                         VALUES (:full_name, :legajo, :username, :password_hash, :schedule_id, :pay_day)'
                    );
                    $insert->execute([
                        'full_name' => $fullName,
                        'username' => $username,
                        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                        'schedule_id' => $scheduleId,
                        'pay_day' => $payDay,
                        'legajo' => $legajo,
                    ]);
                    $newEmployeeId = (int) $pdo->lastInsertId();

                    $historyInsert = $pdo->prepare(
                        'INSERT INTO employee_schedule_history
                            (employee_id, schedule_id, effective_from, changed_by_admin_id)
                         VALUES (:employee_id, :schedule_id, :effective_from, :admin_id)'
                    );
                    $historyInsert->execute([
                        'employee_id' => $newEmployeeId,
                        'schedule_id' => $scheduleId,
                        'effective_from' => (new DateTimeImmutable('today'))->format('Y-m-d'),
                        'admin_id' => (int) $user['id'],
                    ]);

                    $pdo->commit();
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $exception;
                }

                $_SESSION['flash_success'] = 'Empleado creado. Ya puede ingresar con su usuario y contraseña.';
            }

            header('Location: employees.php');
            exit;
        } catch (DomainException $exception) {
            $error = $exception->getMessage();
        } catch (PDOException $exception) {
            error_log($exception->getMessage());
            $error = (string) $exception->getCode() === '23000'
                ? (str_contains($exception->getMessage(), 'legajo')
                    ? 'Ese legajo ya está asignado a otro empleado.'
                    : 'Ese nombre de usuario ya está en uso. Elegí otro.')
                : 'No se pudo guardar el empleado. Revisá la conexión con la base de datos.';
        } catch (Throwable $exception) {
            error_log($exception->getMessage());
            $error = 'No se pudo guardar el empleado. Revisá la conexión con la base de datos.';
        }
    }
} else {
    $requestedEditValue = trim((string) ($_GET['edit'] ?? ''));
    if ($requestedEditValue !== '') {
        $requestedEditId = filter_var($requestedEditValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($requestedEditId === false) {
            $error = 'El empleado indicado no es válido.';
        } else {
            $editingEmployeeId = (int) $requestedEditId;
            $formEmployeeId = (string) $editingEmployeeId;
            $formIsEdit = true;
        }
    }
}

try {
    $pdo = database_connection();
    $scheduleCount = (int) $pdo->query('SELECT COUNT(*) FROM schedules')->fetchColumn();
    if ($scheduleCount === 0) {
        $pdo->exec(
            "INSERT IGNORE INTO schedules (name, schedule_type, start_time, end_time, expected_minutes_per_day) VALUES " .
            "('General 07:00-16:00', 'fixed', '07:00:00', '16:00:00', 540), " .
            "('Diseño 08:00-16:00', 'fixed', '08:00:00', '16:00:00', 480), " .
            "('Flexible 6 horas', 'flexible', NULL, NULL, 360)"
        );
    }
    $schedules = $pdo->query(
        'SELECT id, name, expected_minutes_per_day FROM schedules WHERE active = 1 ORDER BY id'
    )->fetchAll();
    $employees = $pdo->query(
        'SELECT e.id, e.full_name, e.legajo, e.username, e.active, e.pay_day,
                COALESCE(h.schedule_id, e.schedule_id) AS assigned_schedule_id,
                s.name AS schedule_name
         FROM employees e
         LEFT JOIN employee_schedule_history h
           ON h.employee_id = e.id
          AND h.effective_from = (
              SELECT MAX(h2.effective_from)
              FROM employee_schedule_history h2
              WHERE h2.employee_id = e.id AND h2.effective_from <= CURDATE()
          )
         INNER JOIN schedules s ON s.id = COALESCE(h.schedule_id, e.schedule_id)
         ORDER BY e.full_name'
    )->fetchAll();
} catch (Throwable $exception) {
    error_log($exception->getMessage());
    $error = $error ?? 'No se pudo cargar la información. Revisá la conexión con la base de datos.';
    $schedules = $schedules ?? [];
    $employees = $employees ?? [];
}

$editingEmployee = null;
if ($formIsEdit && $editingEmployeeId !== null) {
    foreach ($employees as $employee) {
        if ((int) $employee['id'] === $editingEmployeeId) {
            $editingEmployee = $employee;
            if ($requestMethod !== 'POST') {
                $fullName = (string) $employee['full_name'];
                $username = (string) $employee['username'];
                $formScheduleId = (string) $employee['assigned_schedule_id'];
                $formActive = (int) $employee['active'] === 1;
                $formPayDay = $employee['pay_day'] === null ? '' : (string) $employee['pay_day'];
                $formLegajo = (string) ($employee['legajo'] ?? '');
            }
            break;
        }
    }
    if ($editingEmployee === null) {
        $error = $error ?? 'No se encontró el empleado que querés editar.';
    }
}

function format_minutes(int $minutes): string
{
    $hours = intdiv($minutes, 60);
    $remainingMinutes = $minutes % 60;

    return $remainingMinutes === 0
        ? $hours . ' h por día'
        : $hours . ' h ' . $remainingMinutes . ' min por día';
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="assets/app.css">
    <title>Empleados | Sistema de Control Horario QR</title>
</head>
<body>
    <main>
        <p><a href="index.php">Volver al inicio</a></p>
        <h1>Empleados</h1>
        <p class="page-subtitle">Administrá los datos de acceso y el estado de cada cuenta.</p>
        <p><a href="vacations_sync.php">Vacaciones y legajos</a></p>

        <?php if ($success !== null): ?>
            <p role="status"><?= escape_html((string) $success) ?></p>
        <?php endif; ?>
        <?php if ($error !== null): ?>
            <p role="alert"><?= escape_html($error) ?></p>
        <?php endif; ?>

        <section>
            <h2><?= $formIsEdit ? 'Editar empleado' : 'Agregar empleado' ?></h2>
            <form method="post" action="employees.php">
                <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                <?php if ($formIsEdit): ?>
                    <input type="hidden" name="employee_id" value="<?= escape_html($formEmployeeId) ?>">
                <?php endif; ?>
                <p>
                    <label for="full_name">Nombre y apellido</label><br>
                    <input id="full_name" name="full_name" autocomplete="name" maxlength="150" required value="<?= escape_html($fullName) ?>">
                </p>
                <p>
                    <label for="legajo">Legajo</label><br>
                    <input id="legajo" name="legajo" autocomplete="off" maxlength="20" value="<?= escape_html($formLegajo) ?>">
                    <small>Es el mismo número que tiene en el sistema de vacaciones (ej. 001, con los ceros). Sirve para traer sus vacaciones.</small>
                </p>
                <p>
                    <label for="username">Usuario para ingresar</label><br>
                    <input id="username" name="username" autocomplete="off" maxlength="80" required value="<?= escape_html($username) ?>">
                </p>
                <p>
                    <label for="password"><?= $formIsEdit ? 'Nueva contraseña' : 'Contraseña inicial' ?></label><br>
                    <input id="password" name="password" type="password" minlength="8" autocomplete="new-password" <?= $formIsEdit ? '' : 'required' ?>>
                    <small><?= $formIsEdit ? 'Dejá este campo vacío para conservar la contraseña actual.' : 'Al menos 8 caracteres.' ?></small>
                </p>
                <p>
                    <label for="schedule_id">Horario asignado</label><br>
                    <select id="schedule_id" name="schedule_id" required>
                        <option value="">Elegí un horario</option>
                        <?php foreach ($schedules as $schedule): ?>
                            <option value="<?= (int) $schedule['id'] ?>" <?= $formScheduleId === (string) $schedule['id'] ? 'selected' : '' ?>>
                                <?= escape_html($schedule['name']) ?> — <?= escape_html(format_minutes((int) $schedule['expected_minutes_per_day'])) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </p>
                <p>
                    <label for="pay_day">Día de cobro (1 a 31)</label><br>
                    <input id="pay_day" name="pay_day" type="number" min="1" max="31" inputmode="numeric" value="<?= escape_html($formPayDay) ?>">
                    <small>Día del mes en que cobra (ej. 5 o 26). Si el mes tiene menos días, se usa el último día del mes.</small>
                </p>
                <?php if ($formIsEdit): ?>
                    <small>El nuevo horario se aplica desde hoy; los días anteriores conservan el horario que tenían. Para cambiar las horas de un horario para todos, usá <a href="schedules.php">Cambiar horarios</a>.</small>
                    <p>
                        <label for="active"><input id="active" name="active" type="checkbox" value="1" <?= $formActive ? 'checked' : '' ?>> Cuenta activa</label>
                    </p>
                <?php endif; ?>
                <button type="submit" <?= !$formIsEdit && $schedules === [] ? 'disabled' : '' ?>><?= $formIsEdit ? 'Guardar cambios' : 'Crear empleado' ?></button>
                <?php if ($formIsEdit): ?>
                    <a class="button-link secondary" href="employees.php">Cancelar</a>
                <?php endif; ?>
            </form>
        </section>

        <section>
            <h2>Empleados registrados</h2>
            <?php if ($employees === []): ?>
                <p>Todavía no hay empleados registrados.</p>
            <?php else: ?>
                <div class="table-wrap">
                <table>
                    <thead>
                        <tr><th>Nombre</th><th>Legajo</th><th>Usuario</th><th>Horario</th><th>Cobra el</th><th>Estado</th><th>Acción</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($employees as $employee): ?>
                            <tr>
                                <td><?= escape_html($employee['full_name']) ?></td>
                                <td><?= $employee['legajo'] === null ? '—' : escape_html((string) $employee['legajo']) ?></td>
                                <td><?= escape_html($employee['username']) ?></td>
                                <td><?= escape_html($employee['schedule_name']) ?></td>
                                <td><?= $employee['pay_day'] === null ? '—' : (int) $employee['pay_day'] ?></td>
                                <td><span class="status-badge <?= (int) $employee['active'] === 1 ? 'status-complete' : 'status-pending' ?>"><?= (int) $employee['active'] === 1 ? 'Activo' : 'Inactivo' ?></span></td>
                                <td><a class="button-link secondary action-link" href="employees.php?edit=<?= (int) $employee['id'] ?>">Editar</a> <a class="button-link secondary action-link" href="employee_dashboard.php?employee_id=<?= (int) $employee['id'] ?>">Horas extra</a></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            <?php endif; ?>
        </section>
    </main>
</body>
</html>
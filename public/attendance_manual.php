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

$timezone = new DateTimeZone(date_default_timezone_get());
$today = new DateTimeImmutable('today', $timezone);
$requestedDate = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? ($_POST['work_date'] ?? '')
    : ($_GET['date'] ?? $today->format('Y-m-d'));
$selectedDate = is_string($requestedDate) ? $requestedDate : '';
$error = null;
$success = $_SESSION['flash_success'] ?? null;
unset($_SESSION['flash_success']);
$selectedEmployeeId = '';
$entryTime = '';
$exitTime = '';

function is_valid_manual_time(string $value): bool
{
    if ($value === '') {
        return true;
    }

    $parsed = DateTimeImmutable::createFromFormat('!H:i', $value);
    return $parsed !== false && $parsed->format('H:i') === $value;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $selectedEmployeeId = (string) ($_POST['employee_id'] ?? '');
    $postedEntryTime = $_POST['entry_time'] ?? '';
    $postedExitTime = $_POST['exit_time'] ?? '';
    $entryTime = is_string($postedEntryTime) ? $postedEntryTime : '';
    $exitTime = is_string($postedExitTime) ? $postedExitTime : '';
    $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $selectedDate, $timezone);

    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        $error = 'El formulario venció. Actualizá la página e intentá de nuevo.';
    } elseif ($parsedDate === false || $parsedDate->format('Y-m-d') !== $selectedDate) {
        $error = 'Elegí una fecha válida.';
    } elseif ($parsedDate > $today) {
        $error = 'No se puede cargar asistencia para una fecha futura.';
    } elseif (filter_var($selectedEmployeeId, FILTER_VALIDATE_INT) === false) {
        $error = 'Elegí un empleado válido.';
    } elseif ($entryTime === '' && $exitTime === '') {
        $error = 'Ingresá al menos una hora: entrada o salida.';
    } elseif (!is_valid_manual_time($entryTime) || !is_valid_manual_time($exitTime)) {
        $error = 'Revisá el formato de las horas.';
    } elseif ($entryTime !== '' && $exitTime !== '' && $exitTime < $entryTime) {
        $error = 'La salida no puede ser anterior a la entrada.';
    } else {
        $pdo = null;
        try {
            $pdo = database_connection();
            $pdo->beginTransaction();

            $employeeQuery = $pdo->prepare('SELECT id, full_name FROM employees WHERE id = :id AND active = 1 FOR UPDATE');
            $employeeQuery->execute(['id' => (int) $selectedEmployeeId]);
            $employee = $employeeQuery->fetch();
            if ($employee === false) {
                throw new DomainException('El empleado no existe o está inactivo.');
            }

            $dayQuery = $pdo->prepare(
                'SELECT id, entry_at, exit_at FROM attendance_days
                 WHERE employee_id = :employee_id AND work_date = :work_date FOR UPDATE'
            );
            $dayQuery->execute(['employee_id' => (int) $selectedEmployeeId, 'work_date' => $selectedDate]);
            $day = $dayQuery->fetch();

            $entryAt = $entryTime === '' ? null : $selectedDate . ' ' . $entryTime . ':00';
            $exitAt = $exitTime === '' ? null : $selectedDate . ' ' . $exitTime . ':00';
            $storedEntry = $day === false ? null : $day['entry_at'];
            $storedExit = $day === false ? null : $day['exit_at'];

            if ($entryAt !== null && $storedEntry !== null && $entryAt !== $storedEntry) {
                throw new DomainException('Ya existe una entrada distinta para ese día. No se modificó el registro.');
            }
            if ($exitAt !== null && $storedExit !== null && $exitAt !== $storedExit) {
                throw new DomainException('Ya existe una salida distinta para ese día. No se modificó el registro.');
            }

            $finalEntry = $storedEntry ?? $entryAt;
            $finalExit = $storedExit ?? $exitAt;
            if ($finalExit !== null && $finalEntry === null) {
                throw new DomainException('Para cargar una salida, primero tiene que existir la entrada de ese día.');
            }
            if ($finalEntry !== null && $finalExit !== null && $finalExit < $finalEntry) {
                throw new DomainException('La salida no puede ser anterior a la entrada.');
            }

            $addEntry = $storedEntry === null && $entryAt !== null;
            $addExit = $storedExit === null && $exitAt !== null;
            if (!$addEntry && !$addExit) {
                throw new DomainException('No hay horarios nuevos para cargar.');
            }

            $eventInsert = $pdo->prepare(
                'INSERT INTO attendance_events (employee_id, occurred_at, event_type, source, created_by_admin_id)
                 VALUES (:employee_id, :occurred_at, :event_type, \'admin\', :admin_id)'
            );
            if ($addEntry) {
                $eventInsert->execute([
                    'employee_id' => (int) $selectedEmployeeId,
                    'occurred_at' => $entryAt,
                    'event_type' => 'entry',
                    'admin_id' => $user['id'],
                ]);
            }
            if ($addExit) {
                $eventInsert->execute([
                    'employee_id' => (int) $selectedEmployeeId,
                    'occurred_at' => $exitAt,
                    'event_type' => 'exit',
                    'admin_id' => $user['id'],
                ]);
            }

            $workedMinutes = null;
            if ($finalEntry !== null && $finalExit !== null) {
                $entryDateTime = new DateTimeImmutable($finalEntry, $timezone);
                $exitDateTime = new DateTimeImmutable($finalExit, $timezone);
                $workedMinutes = max(0, intdiv($exitDateTime->getTimestamp() - $entryDateTime->getTimestamp(), 60));
            }

            if ($day === false) {
                $dayInsert = $pdo->prepare(
                    'INSERT INTO attendance_days (employee_id, work_date, entry_at, exit_at, worked_minutes)
                     VALUES (:employee_id, :work_date, :entry_at, :exit_at, :worked_minutes)'
                );
                $dayInsert->execute([
                    'employee_id' => (int) $selectedEmployeeId,
                    'work_date' => $selectedDate,
                    'entry_at' => $finalEntry,
                    'exit_at' => $finalExit,
                    'worked_minutes' => $workedMinutes,
                ]);
            } else {
                $dayUpdate = $pdo->prepare(
                    'UPDATE attendance_days
                     SET entry_at = :entry_at, exit_at = :exit_at, worked_minutes = :worked_minutes
                     WHERE id = :id'
                );
                $dayUpdate->execute([
                    'entry_at' => $finalEntry,
                    'exit_at' => $finalExit,
                    'worked_minutes' => $workedMinutes,
                    'id' => $day['id'],
                ]);
            }

            $pdo->commit();
            $_SESSION['flash_success'] = 'Asistencia manual guardada para ' . $employee['full_name'] . ' el ' . $parsedDate->format('d/m/Y') . '.';
            header('Location: attendance.php?date=' . rawurlencode($selectedDate));
            exit;
        } catch (DomainException $exception) {
            if ($pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $exception->getMessage();
        } catch (Throwable $exception) {
            if ($pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log($exception->getMessage());
            $error = 'No se pudo guardar la asistencia. Intentá nuevamente.';
        }
    }
}

if (DateTimeImmutable::createFromFormat('!Y-m-d', $selectedDate, $timezone) === false
    || DateTimeImmutable::createFromFormat('!Y-m-d', $selectedDate, $timezone)->format('Y-m-d') !== $selectedDate) {
    $selectedDate = $today->format('Y-m-d');
}

try {
    $employees = database_connection()->query(
        'SELECT id, full_name FROM employees WHERE active = 1 ORDER BY full_name'
    )->fetchAll();
} catch (Throwable $exception) {
    error_log($exception->getMessage());
    $employees = [];
    $error = $error ?? 'No se pudieron cargar los empleados. Revisá la conexión con la base de datos.';
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="assets/app.css">
    <title>Cargar asistencia | Sistema de Control Horario QR</title>
</head>
<body>
    <main>
        <p><a href="attendance.php?date=<?= escape_html($selectedDate) ?>">Volver a asistencias</a></p>
        <h1>Cargar asistencia manual</h1>
        <p>Completá entrada, salida o ambas. Las horas ya registradas no se reemplazan desde esta pantalla.</p>

        <?php if ($success !== null): ?>
            <p role="status"><?= escape_html((string) $success) ?></p>
        <?php endif; ?>
        <?php if ($error !== null): ?>
            <p role="alert"><?= escape_html($error) ?></p>
        <?php endif; ?>

        <form method="post" action="attendance_manual.php">
            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
            <p>
                <label for="work_date">Fecha</label><br>
                <input id="work_date" name="work_date" type="date" max="<?= escape_html($today->format('Y-m-d')) ?>" value="<?= escape_html($selectedDate) ?>" required>
            </p>
            <p>
                <label for="employee_id">Empleado</label><br>
                <select id="employee_id" name="employee_id" required>
                    <option value="">Elegí un empleado</option>
                    <?php foreach ($employees as $employee): ?>
                        <option value="<?= (int) $employee['id'] ?>" <?= $selectedEmployeeId === (string) $employee['id'] ? 'selected' : '' ?>>
                            <?= escape_html($employee['full_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </p>
            <p>
                <label for="entry_time">Hora de entrada</label><br>
                <input id="entry_time" name="entry_time" type="time" value="<?= escape_html($entryTime) ?>">
            </p>
            <p>
                <label for="exit_time">Hora de salida</label><br>
                <input id="exit_time" name="exit_time" type="time" value="<?= escape_html($exitTime) ?>">
            </p>
            <button type="submit" <?= $employees === [] ? 'disabled' : '' ?>>Guardar asistencia</button>
        </form>
    </main>
</body>
</html>

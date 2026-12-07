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
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$source = $isPost ? $_POST : $_GET;

$employeeId = filter_var($source['employee_id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$selectedDate = is_string($source['date'] ?? null) ? $source['date'] : '';
$parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $selectedDate, $timezone);
$dateIsValid = $parsedDate !== false && $parsedDate->format('Y-m-d') === $selectedDate;

if ($employeeId === false || !$dateIsValid) {
    http_response_code(400);
    exit('Faltan el empleado o la fecha a editar. Volvé a asistencias y elegí "Editar" en la fila correspondiente.');
}
$employeeId = (int) $employeeId;

$error = null;
$entryTime = '';
$exitTime = '';
$employee = null;
$day = null;

function is_valid_edit_time(string $value): bool
{
    if ($value === '') {
        return true;
    }

    $parsed = DateTimeImmutable::createFromFormat('!H:i', $value);
    return $parsed !== false && $parsed->format('H:i') === $value;
}

function edit_time_from_datetime(?string $value): string
{
    return $value === null ? '' : (new DateTimeImmutable($value))->format('H:i');
}

if ($isPost) {
    $entryTime = is_string($_POST['entry_time'] ?? null) ? trim($_POST['entry_time']) : '';
    $exitTime = is_string($_POST['exit_time'] ?? null) ? trim($_POST['exit_time']) : '';

    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        $error = 'El formulario venció. Actualizá la página e intentá de nuevo.';
    } elseif ($parsedDate > $today) {
        $error = 'No se puede editar una fecha futura.';
    } elseif (!is_valid_edit_time($entryTime) || !is_valid_edit_time($exitTime)) {
        $error = 'Revisá el formato de las horas.';
    } elseif ($entryTime === '' && $exitTime !== '') {
        $error = 'Para guardar una salida tiene que haber una entrada ese día.';
    } elseif ($entryTime !== '' && $exitTime !== '' && $exitTime < $entryTime) {
        $error = 'La salida no puede ser anterior a la entrada.';
    } else {
        $pdo = null;
        try {
            $pdo = database_connection();
            $pdo->beginTransaction();

            $employeeQuery = $pdo->prepare('SELECT id, full_name FROM employees WHERE id = :id FOR UPDATE');
            $employeeQuery->execute(['id' => $employeeId]);
            $employeeRow = $employeeQuery->fetch();
            if ($employeeRow === false) {
                throw new DomainException('El empleado no existe.');
            }

            $dayQuery = $pdo->prepare(
                'SELECT id, entry_at, exit_at FROM attendance_days
                 WHERE employee_id = :employee_id AND work_date = :work_date FOR UPDATE'
            );
            $dayQuery->execute(['employee_id' => $employeeId, 'work_date' => $selectedDate]);
            $dayRow = $dayQuery->fetch();

            $newEntry = $entryTime === '' ? null : $selectedDate . ' ' . $entryTime . ':00';
            $newExit = $exitTime === '' ? null : $selectedDate . ' ' . $exitTime . ':00';
            $oldEntry = $dayRow === false ? null : $dayRow['entry_at'];
            $oldExit = $dayRow === false ? null : $dayRow['exit_at'];

            if ($newEntry === $oldEntry && $newExit === $oldExit) {
                throw new DomainException('No hiciste ningún cambio.');
            }

            $workedMinutes = null;
            if ($newEntry !== null && $newExit !== null) {
                $workedMinutes = max(0, intdiv(
                    (new DateTimeImmutable($newExit, $timezone))->getTimestamp()
                        - (new DateTimeImmutable($newEntry, $timezone))->getTimestamp(),
                    60
                ));
            }

            if ($dayRow === false) {
                $save = $pdo->prepare(
                    'INSERT INTO attendance_days (employee_id, work_date, entry_at, exit_at, worked_minutes)
                     VALUES (:employee_id, :work_date, :entry_at, :exit_at, :worked_minutes)'
                );
                $save->execute([
                    'employee_id' => $employeeId,
                    'work_date' => $selectedDate,
                    'entry_at' => $newEntry,
                    'exit_at' => $newExit,
                    'worked_minutes' => $workedMinutes,
                ]);
            } else {
                $save = $pdo->prepare(
                    'UPDATE attendance_days
                     SET entry_at = :entry_at, exit_at = :exit_at, worked_minutes = :worked_minutes
                     WHERE id = :id'
                );
                $save->execute([
                    'entry_at' => $newEntry,
                    'exit_at' => $newExit,
                    'worked_minutes' => $workedMinutes,
                    'id' => $dayRow['id'],
                ]);
            }

            // Se deja constancia de las horas corregidas por administración en el historial de eventos.
            $eventInsert = $pdo->prepare(
                'INSERT INTO attendance_events (employee_id, occurred_at, event_type, source, created_by_admin_id)
                 VALUES (:employee_id, :occurred_at, :event_type, \'admin\', :admin_id)'
            );
            if ($newEntry !== null && $newEntry !== $oldEntry) {
                $eventInsert->execute([
                    'employee_id' => $employeeId,
                    'occurred_at' => $newEntry,
                    'event_type' => 'entry',
                    'admin_id' => $user['id'],
                ]);
            }
            if ($newExit !== null && $newExit !== $oldExit) {
                $eventInsert->execute([
                    'employee_id' => $employeeId,
                    'occurred_at' => $newExit,
                    'event_type' => 'exit',
                    'admin_id' => $user['id'],
                ]);
            }

            $pdo->commit();
            $_SESSION['flash_success'] = 'Fichaje corregido para ' . $employeeRow['full_name'] . ' el ' . $parsedDate->format('d/m/Y') . '.';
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
            $error = 'No se pudo guardar el cambio. Intentá nuevamente.';
        }
    }
}

try {
    $pdo = database_connection();
    $employeeQuery = $pdo->prepare('SELECT id, full_name FROM employees WHERE id = :id');
    $employeeQuery->execute(['id' => $employeeId]);
    $employee = $employeeQuery->fetch() ?: null;

    $dayQuery = $pdo->prepare(
        'SELECT entry_at, exit_at, worked_minutes FROM attendance_days
         WHERE employee_id = :employee_id AND work_date = :work_date'
    );
    $dayQuery->execute(['employee_id' => $employeeId, 'work_date' => $selectedDate]);
    $day = $dayQuery->fetch() ?: null;
} catch (Throwable $exception) {
    error_log($exception->getMessage());
    $error = $error ?? 'No se pudo cargar el fichaje. Revisá la conexión con la base de datos.';
}

if ($employee === null && $error === null) {
    http_response_code(404);
    exit('No se encontró el empleado.');
}

if (!$isPost) {
    $entryTime = edit_time_from_datetime($day['entry_at'] ?? null);
    $exitTime = edit_time_from_datetime($day['exit_at'] ?? null);
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="assets/app.css">
    <title>Corregir fichaje | Sistema de Control Horario QR</title>
</head>
<body>
    <main>
        <p><a href="attendance.php?date=<?= escape_html($selectedDate) ?>">Volver a asistencias</a></p>
        <h1>Corregir fichaje</h1>
        <p class="page-subtitle">
            <?= escape_html((string) ($employee['full_name'] ?? '')) ?> · <?= escape_html($parsedDate->format('d/m/Y')) ?>
        </p>

        <?php if ($error !== null): ?>
            <p role="alert"><?= escape_html($error) ?></p>
        <?php endif; ?>

        <p>Cambiá la hora de entrada y/o de salida. Si dejás un campo vacío, ese horario se borra (por ejemplo, para que el empleado pueda volver a fichar).</p>

        <form method="post" action="attendance_edit.php">
            <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
            <input type="hidden" name="employee_id" value="<?= $employeeId ?>">
            <input type="hidden" name="date" value="<?= escape_html($selectedDate) ?>">
            <p>
                <label for="entry_time">Hora de entrada</label><br>
                <input id="entry_time" name="entry_time" type="time" value="<?= escape_html($entryTime) ?>">
            </p>
            <p>
                <label for="exit_time">Hora de salida</label><br>
                <input id="exit_time" name="exit_time" type="time" value="<?= escape_html($exitTime) ?>">
            </p>
            <button type="submit">Guardar corrección</button>
            <a class="button-link secondary" href="attendance.php?date=<?= escape_html($selectedDate) ?>">Cancelar</a>
        </form>
    </main>
</body>
</html>

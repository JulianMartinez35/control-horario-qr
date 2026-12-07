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
$error = null;
$success = $_SESSION['flash_success'] ?? null;
unset($_SESSION['flash_success']);

function is_valid_schedule_time(string $value): bool
{
    $parsed = DateTimeImmutable::createFromFormat('!H:i', $value);
    return $parsed !== false && $parsed->format('H:i') === $value;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $scheduleId = filter_var($_POST['schedule_id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $startTime = is_string($_POST['start_time'] ?? null) ? trim($_POST['start_time']) : '';
    $endTime = is_string($_POST['end_time'] ?? null) ? trim($_POST['end_time']) : '';
    $effectiveText = is_string($_POST['effective_from'] ?? null) ? trim($_POST['effective_from']) : '';
    $effectiveFrom = DateTimeImmutable::createFromFormat('!Y-m-d', $effectiveText, $timezone);

    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        $error = 'El formulario venció. Actualizá la página e intentá de nuevo.';
    } elseif ($scheduleId === false) {
        $error = 'Elegí un horario válido.';
    } elseif (!is_valid_schedule_time($startTime) || !is_valid_schedule_time($endTime)) {
        $error = 'Revisá el formato de las horas.';
    } elseif ($endTime <= $startTime) {
        $error = 'La salida tiene que ser posterior a la entrada.';
    } elseif ($effectiveFrom === false || $effectiveFrom->format('Y-m-d') !== $effectiveText) {
        $error = 'Elegí una fecha de inicio válida.';
    } else {
        $pdo = null;
        try {
            $pdo = database_connection();
            $pdo->beginTransaction();

            $oldQuery = $pdo->prepare('SELECT id, name, schedule_type, start_time, end_time FROM schedules WHERE id = :id FOR UPDATE');
            $oldQuery->execute(['id' => (int) $scheduleId]);
            $old = $oldQuery->fetch();
            if ($old === false || $old['schedule_type'] !== 'fixed') {
                throw new DomainException('Ese horario no se puede modificar desde acá.');
            }

            $start = substr($startTime, 0, 5);
            $end = substr($endTime, 0, 5);
            if (substr((string) $old['start_time'], 0, 5) === $start && substr((string) $old['end_time'], 0, 5) === $end) {
                throw new DomainException('Ese horario ya tiene esas horas. No hay nada para cambiar.');
            }

            $expectedMinutes = (int) ((strtotime($end) - strtotime($start)) / 60);
            $prefix = trim((string) preg_replace('/\s*\d{1,2}:\d{2}.*$/u', '', (string) $old['name']));
            $newName = ($prefix === '' ? 'Horario' : $prefix) . ' ' . $start . '-' . $end;

            // Se crea un horario nuevo (o se reutiliza uno igual) para no alterar los días ya trabajados con el horario anterior.
            $existing = $pdo->prepare('SELECT id FROM schedules WHERE name = :name');
            $existing->execute(['name' => $newName]);
            $newId = $existing->fetchColumn();
            if ($newId === false) {
                $insert = $pdo->prepare(
                    'INSERT INTO schedules (name, schedule_type, start_time, end_time, expected_minutes_per_day)
                     VALUES (:name, \'fixed\', :start_time, :end_time, :expected)'
                );
                $insert->execute([
                    'name' => $newName,
                    'start_time' => $start . ':00',
                    'end_time' => $end . ':00',
                    'expected' => $expectedMinutes,
                ]);
                $newId = (int) $pdo->lastInsertId();

                $copyDays = $pdo->prepare(
                    'INSERT INTO schedule_work_days (schedule_id, weekday)
                     SELECT :new_id, weekday FROM schedule_work_days WHERE schedule_id = :old_id'
                );
                $copyDays->execute(['new_id' => $newId, 'old_id' => (int) $old['id']]);
            } else {
                $newId = (int) $newId;
                $pdo->prepare('UPDATE schedules SET active = 1 WHERE id = :id')->execute(['id' => $newId]);
            }

            $effective = $effectiveFrom->format('Y-m-d');
            $assign = $pdo->prepare(
                'INSERT INTO employee_schedule_history (employee_id, schedule_id, effective_from, changed_by_admin_id)
                 SELECT e.id, :new_id, :effective_from, :admin_id
                 FROM employees e
                 WHERE COALESCE(
                     (SELECT h.schedule_id FROM employee_schedule_history h
                      WHERE h.employee_id = e.id AND h.effective_from <= :effective_lookup
                      ORDER BY h.effective_from DESC LIMIT 1),
                     e.schedule_id
                 ) = :old_id
                 ON DUPLICATE KEY UPDATE schedule_id = :replacement_id, changed_by_admin_id = :replacement_admin_id'
            );
            $assign->execute([
                'new_id' => $newId,
                'effective_from' => $effective,
                'admin_id' => (int) $user['id'],
                'effective_lookup' => $effective,
                'old_id' => (int) $old['id'],
                'replacement_id' => $newId,
                'replacement_admin_id' => (int) $user['id'],
            ]);
            $affected = $assign->rowCount();

            // Cambios ya programados para después de esa fecha con el horario viejo pasan al nuevo.
            $pdo->prepare(
                'UPDATE employee_schedule_history SET schedule_id = :new_id
                 WHERE schedule_id = :old_id AND effective_from > :effective_from'
            )->execute(['new_id' => $newId, 'old_id' => (int) $old['id'], 'effective_from' => $effective]);

            if ($effectiveFrom <= $today) {
                $pdo->prepare('UPDATE employees SET schedule_id = :new_id WHERE schedule_id = :old_id')
                    ->execute(['new_id' => $newId, 'old_id' => (int) $old['id']]);
                $pdo->prepare('UPDATE schedules SET active = 0 WHERE id = :id')->execute(['id' => (int) $old['id']]);
            }

            $pdo->commit();
            $_SESSION['flash_success'] = 'Horario actualizado: ' . $newName . ' desde el ' . $effectiveFrom->format('d/m/Y')
                . '. Empleados alcanzados: ' . $affected . '.';
            header('Location: schedules.php');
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
            $error = 'No se pudo cambiar el horario. Intentá nuevamente.';
        }
    }
}

$schedules = [];
$pendingBySchedule = [];
try {
    $pdo = database_connection();
    $todayText = $today->format('Y-m-d');

    // Cuenta a los empleados según el historial de horarios vigente hoy (no solo la asignación guardada).
    $statement = $pdo->prepare(
        'SELECT s.id, s.name, s.schedule_type, s.start_time, s.end_time, s.expected_minutes_per_day,
                (SELECT COUNT(*) FROM employees e
                 WHERE e.active = 1
                   AND COALESCE(
                       (SELECT h.schedule_id FROM employee_schedule_history h
                        WHERE h.employee_id = e.id AND h.effective_from <= :today
                        ORDER BY h.effective_from DESC LIMIT 1),
                       e.schedule_id
                   ) = s.id) AS employee_count
         FROM schedules s WHERE s.active = 1 ORDER BY s.id'
    );
    $statement->execute(['today' => $todayText]);
    $schedules = $statement->fetchAll();

    $pendingStatement = $pdo->prepare(
        'SELECT schedule_id, MIN(effective_from) AS starts_on, COUNT(*) AS employee_total
         FROM employee_schedule_history WHERE effective_from > :today GROUP BY schedule_id'
    );
    $pendingStatement->execute(['today' => $todayText]);
    foreach ($pendingStatement->fetchAll() as $pending) {
        $pendingBySchedule[(int) $pending['schedule_id']] = $pending;
    }
} catch (Throwable $exception) {
    error_log($exception->getMessage());
    $error = $error ?? 'No se pudieron cargar los horarios. Revisá la conexión con la base de datos.';
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="assets/app.css">
    <title>Horarios | Sistema de Control Horario QR</title>
</head>
<body>
    <main>
        <p><a href="index.php">Volver al inicio</a></p>
        <h1>Horarios</h1>
        <p class="page-subtitle">Cambiá la hora de entrada y salida de un horario. Se aplica a todos los empleados que lo tienen asignado.</p>

        <?php if ($success !== null): ?>
            <p role="status"><?= escape_html((string) $success) ?></p>
        <?php endif; ?>
        <?php if ($error !== null): ?>
            <p role="alert"><?= escape_html($error) ?></p>
        <?php endif; ?>

        <p><small>El campo "Rige desde" siempre aparece con la fecha de hoy al abrir la página: es solo el valor sugerido y no se guarda. Las fechas de los cambios ya hechos se ven en "Cambio programado".</small></p>
        <p><small>Elegí desde qué fecha rige el cambio. Los días anteriores a esa fecha conservan el horario viejo, así que las horas extra ya calculadas no cambian.</small></p>

        <?php foreach ($schedules as $schedule): ?>
            <section>
                <h2><?= escape_html($schedule['name']) ?></h2>
                <p>
                    <?= (int) $schedule['employee_count'] ?> empleado(s) activo(s) ·
                    <?= escape_html(sprintf('%d h %02d min', intdiv((int) $schedule['expected_minutes_per_day'], 60), (int) $schedule['expected_minutes_per_day'] % 60)) ?> por día
                </p>
                <?php if (isset($pendingBySchedule[(int) $schedule['id']])): ?>
                    <?php $pending = $pendingBySchedule[(int) $schedule['id']]; ?>
                    <p role="status">Cambio programado: <?= (int) $pending['employee_total'] ?> empleado(s) pasan a este horario desde el <?= escape_html((new DateTimeImmutable((string) $pending['starts_on']))->format('d/m/Y')) ?>.</p>
                <?php endif; ?>
                <?php if ($schedule['schedule_type'] === 'fixed'): ?>
                    <form method="post" action="schedules.php" class="date-filter">
                        <input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>">
                        <input type="hidden" name="schedule_id" value="<?= (int) $schedule['id'] ?>">
                        <p>
                            <label for="start_<?= (int) $schedule['id'] ?>">Entrada</label><br>
                            <input id="start_<?= (int) $schedule['id'] ?>" name="start_time" type="time" required value="<?= escape_html(substr((string) $schedule['start_time'], 0, 5)) ?>">
                        </p>
                        <p>
                            <label for="end_<?= (int) $schedule['id'] ?>">Salida</label><br>
                            <input id="end_<?= (int) $schedule['id'] ?>" name="end_time" type="time" required value="<?= escape_html(substr((string) $schedule['end_time'], 0, 5)) ?>">
                        </p>
                        <p>
                            <label for="from_<?= (int) $schedule['id'] ?>">Rige desde</label><br>
                            <input id="from_<?= (int) $schedule['id'] ?>" name="effective_from" type="date" required value="<?= escape_html($today->format('Y-m-d')) ?>">
                        </p>
                        <button type="submit">Cambiar horario</button>
                    </form>
                <?php else: ?>
                    <p><small>Horario flexible: no tiene hora fija de entrada y salida.</small></p>
                <?php endif; ?>
            </section>
        <?php endforeach; ?>
    </main>
</body>
</html>

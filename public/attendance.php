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

$success = $_SESSION['flash_success'] ?? null;
unset($_SESSION['flash_success']);

$today = new DateTimeImmutable('today');
$requestedDate = $_GET['date'] ?? $today->format('Y-m-d');
$error = null;

if (!is_string($requestedDate)) {
    $requestedDate = '';
}

$parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $requestedDate);
if ($parsedDate === false || $parsedDate->format('Y-m-d') !== $requestedDate) {
    $selectedDate = $today->format('Y-m-d');
    $error = 'La fecha indicada no es válida; se muestra el día de hoy.';
} else {
    $selectedDate = $requestedDate;
}

try {
    $statement = database_connection()->prepare(
        'SELECT e.id, e.full_name, e.active, s.id AS schedule_id, s.name AS schedule_name,
                s.expected_minutes_per_day,
                d.entry_at, d.exit_at, d.worked_minutes
         FROM employees e
         LEFT JOIN employee_schedule_history h
           ON h.employee_id = e.id
          AND h.effective_from = (
              SELECT MAX(h2.effective_from)
              FROM employee_schedule_history h2
              WHERE h2.employee_id = e.id AND h2.effective_from <= :schedule_date
          )
         INNER JOIN schedules s ON s.id = COALESCE(h.schedule_id, e.schedule_id)
         LEFT JOIN attendance_days d
           ON d.employee_id = e.id AND d.work_date = :work_date
         ORDER BY e.active DESC, e.full_name'
    );
    $statement->execute(['schedule_date' => $selectedDate, 'work_date' => $selectedDate]);
    $employees = $statement->fetchAll();

    $workDaysBySchedule = [];
    foreach (database_connection()->query('SELECT schedule_id, weekday FROM schedule_work_days')->fetchAll() as $workDayRow) {
        $workDaysBySchedule[(int) $workDayRow['schedule_id']][(int) $workDayRow['weekday']] = true;
    }
} catch (Throwable $exception) {
    error_log($exception->getMessage());
    $employees = [];
    $workDaysBySchedule = [];
    $error = 'No se pudieron cargar las asistencias. Revisá la conexión con la base de datos.';
}

$selectedWeekday = (int) (new DateTimeImmutable($selectedDate))->format('N');
foreach ($employees as $index => $employee) {
    $extraMinutes = null;
    if ($employee['worked_minutes'] !== null) {
        $scheduleDays = $workDaysBySchedule[(int) $employee['schedule_id']] ?? [];
        // Sin días configurados se asume lunes a viernes.
        $isWorkDay = $scheduleDays === [] ? $selectedWeekday <= 5 : isset($scheduleDays[$selectedWeekday]);
        $expectedMinutes = $isWorkDay ? (int) $employee['expected_minutes_per_day'] : 0;
        $extraMinutes = max(0, (int) $employee['worked_minutes'] - $expectedMinutes);
    }
    $employees[$index]['extra_minutes'] = $extraMinutes;
}

$withEntry = 0;
$withExit = 0;
$withoutEntry = 0;
foreach ($employees as $employee) {
    if ($employee['entry_at'] !== null) {
        $withEntry++;
    } else {
        $withoutEntry++;
    }
    if ($employee['exit_at'] !== null) {
        $withExit++;
    }
}

function safe_csv_value(string $value): string
{
    return preg_match('/^\s*[=+\-@]/u', $value) === 1 ? "'" . $value : $value;
}

if (($_GET['export'] ?? null) === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="asistencias_' . $selectedDate . '.csv"');
    header('X-Content-Type-Options: nosniff');

    $output = fopen('php://output', 'wb');
    if ($output === false) {
        exit;
    }

    fwrite($output, "\xEF\xBB\xBF");
    fputcsv($output, ['Fecha', 'Empleado', 'Horario', 'Entrada', 'Salida', 'Tiempo trabajado', 'Horas extra', 'Estado'], ';', '"', '\\');
    foreach ($employees as $employee) {
        $hasEntry = $employee['entry_at'] !== null;
        $hasExit = $employee['exit_at'] !== null;
        $status = !$hasEntry ? 'Sin entrada' : ($hasExit ? 'Completa' : 'En curso');

        $row = [
            $selectedDate,
            (string) $employee['full_name'],
            (string) $employee['schedule_name'],
            format_attendance_time($employee['entry_at']),
            format_attendance_time($employee['exit_at']),
            format_attendance_duration($employee['worked_minutes'] === null ? null : (int) $employee['worked_minutes']),
            format_attendance_duration($employee['extra_minutes'] === null ? null : (int) $employee['extra_minutes']),
            $status,
        ];
        fputcsv($output, array_map('safe_csv_value', $row), ';', '"', '\\');
    }

    fclose($output);
    exit;
}

function format_attendance_time(?string $value): string
{
    return $value === null ? '—' : (new DateTimeImmutable($value))->format('H:i');
}

function format_attendance_duration(?int $minutes): string
{
    if ($minutes === null) {
        return '—';
    }

    return sprintf('%d h %02d min', intdiv($minutes, 60), $minutes % 60);
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="assets/app.css">
    <title>Asistencias | Sistema de Control Horario QR</title>
</head>
<body>
    <main>
        <p><a href="index.php">Volver al inicio</a></p>
        <h1>Asistencias</h1>
        <p class="page-subtitle">Consulta y administra las marcas del personal por fecha.</p>

        <?php if ($success !== null): ?>
            <p role="status"><?= escape_html((string) $success) ?></p>
        <?php endif; ?>
        <?php if ($error !== null): ?>
            <p role="alert"><?= escape_html($error) ?></p>
        <?php endif; ?>

        <form class="date-filter" method="get" action="attendance.php">
            <p>
                <label for="date">Día a consultar</label><br>
                <input id="date" name="date" type="date" value="<?= escape_html($selectedDate) ?>" required>
            </p>
            <button type="submit">Consultar día</button>
        </form>
        <nav class="page-actions" aria-label="Acciones de asistencias">
            <a class="button-link" href="attendance_manual.php?date=<?= escape_html($selectedDate) ?>">Cargar asistencia manual</a>
            <a class="button-link secondary" href="attendance.php?date=<?= escape_html($selectedDate) ?>&amp;export=csv">Descargar planilla para Excel</a>
            <a class="button-link secondary" href="justifications.php?month=<?= escape_html(substr($selectedDate, 0, 7)) ?>">Justificar ausencia / novedad</a>
            <a class="button-link secondary" href="employee_dashboard.php">Horas extra por empleado</a>
            <a class="button-link secondary" href="attendance_month.php?month=<?= escape_html(substr($selectedDate, 0, 7)) ?>">Informe mensual PDF</a>
        </nav>

        <div class="summary-grid" aria-label="Resumen del día">
            <div class="summary-card">Empleados <strong><?= count($employees) ?></strong></div>
            <div class="summary-card">Con entrada <strong><?= $withEntry ?></strong></div>
            <div class="summary-card">Con salida <strong><?= $withExit ?></strong></div>
            <div class="summary-card">Sin entrada <strong><?= $withoutEntry ?></strong></div>
        </div>

        <h2 class="section-title">Registro del día</h2>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr><th>Empleado</th><th>Horario</th><th>Entrada</th><th>Salida</th><th>Tiempo</th><th>Horas extra</th><th>Estado</th><th>Acción</th></tr>
                </thead>
                <tbody>
                    <?php if ($employees === []): ?>
                        <tr><td colspan="8">No hay empleados registrados.</td></tr>
                    <?php else: ?>
                        <?php foreach ($employees as $employee): ?>
                            <?php
                                $hasEntry = $employee['entry_at'] !== null;
                                $hasExit = $employee['exit_at'] !== null;
                                $status = !$hasEntry ? 'Sin entrada' : ($hasExit ? 'Completa' : 'En curso');
                                $statusClass = !$hasEntry ? 'status-pending' : ($hasExit ? 'status-complete' : 'status-progress');
                            ?>
                            <tr>
                                <td><?= escape_html($employee['full_name']) ?><?= (int) $employee['active'] === 1 ? '' : ' (inactivo)' ?></td>
                                <td><?= escape_html($employee['schedule_name']) ?></td>
                                <td><?= escape_html(format_attendance_time($employee['entry_at'])) ?></td>
                                <td><?= escape_html(format_attendance_time($employee['exit_at'])) ?></td>
                                <td><?= escape_html(format_attendance_duration($employee['worked_minutes'] === null ? null : (int) $employee['worked_minutes'])) ?></td>
                                <td><?= $employee['extra_minutes'] === null ? '—' : ((int) $employee['extra_minutes'] > 0 ? '<strong>' . escape_html(format_attendance_duration((int) $employee['extra_minutes'])) . '</strong>' : '0 h 00 min') ?></td>
                                <td><span class="status-badge <?= $statusClass ?>"><?= escape_html($status) ?></span></td>
                                <td><a class="button-link secondary action-link" href="attendance_edit.php?employee_id=<?= (int) $employee['id'] ?>&amp;date=<?= escape_html($selectedDate) ?>">Editar</a></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </main>
</body>
</html>

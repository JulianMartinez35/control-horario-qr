<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/auth.php';
require_once dirname(__DIR__) . '/app/holidays.php';
require_once dirname(__DIR__) . '/app/vacations.php';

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

$currentMonth = new DateTimeImmutable('first day of this month');
$requestedMonth = $_GET['month'] ?? $currentMonth->format('Y-m');
$error = null;

if (!is_string($requestedMonth)) {
    $requestedMonth = '';
}

$firstDay = DateTimeImmutable::createFromFormat('!Y-m-d', $requestedMonth . '-01');
if ($firstDay === false || $firstDay->format('Y-m') !== $requestedMonth) {
    $firstDay = $currentMonth;
    $error = 'El mes indicado no es válido; se muestra el mes actual.';
}

$monthStart = $firstDay->format('Y-m-01');
$monthEnd = $firstDay->format('Y-m-t');
$spanishMonths = [
    'January' => 'enero', 'February' => 'febrero', 'March' => 'marzo', 'April' => 'abril',
    'May' => 'mayo', 'June' => 'junio', 'July' => 'julio', 'August' => 'agosto',
    'September' => 'septiembre', 'October' => 'octubre', 'November' => 'noviembre', 'December' => 'diciembre',
];
$monthName = $spanishMonths[$firstDay->format('F')] . ' ' . $firstDay->format('Y');

// Feriados del mes (API + caché en base). Un feriado sin fichaje se muestra como "F", nunca como ausente.
$holidays = holidays_for_range($monthStart, $monthEnd);

// Vacaciones aprobadas (sistema de vacaciones, por legajo): se muestran como "Vacaciones", no cuentan como ausencia ni descuentan horas.
$vacationsByEmployee = vacations_for_range($monthStart, $monthEnd);

try {
    $statement = database_connection()->prepare(
        'SELECT e.id, e.full_name, e.active, e.created_at, d.work_date, d.entry_at, d.exit_at
         FROM employees e
         LEFT JOIN attendance_days d
           ON d.employee_id = e.id AND d.work_date BETWEEN :month_start AND :month_end
         WHERE e.active = 1 OR d.id IS NOT NULL
         ORDER BY e.full_name, d.work_date'
    );
    $statement->execute(['month_start' => $monthStart, 'month_end' => $monthEnd]);
    $rows = $statement->fetchAll();
} catch (Throwable $exception) {
    error_log($exception->getMessage());
    $rows = [];
    $error = 'No se pudo cargar el mes. Revisá la conexión con la base de datos.';
}

// Justificaciones cargadas por administración (ausencias y novedades) para la columna Observación.
$observations = [];
try {
    $observationStatement = database_connection()->prepare(
        "SELECT employee_id, absence_date, explanation FROM absences
         WHERE status = 'approved' AND absence_date BETWEEN :month_start AND :month_end
         ORDER BY absence_date"
    );
    $observationStatement->execute(['month_start' => $monthStart, 'month_end' => $monthEnd]);
    foreach ($observationStatement->fetchAll() as $observationRow) {
        $observations[(int) $observationRow['employee_id']][] = [
            'date' => (string) $observationRow['absence_date'],
            'text' => (string) $observationRow['explanation'],
        ];
    }
} catch (Throwable $exception) {
    error_log($exception->getMessage());
}

function observation_text(array $items, string $from, string $to): string
{
    $parts = [];
    foreach ($items as $item) {
        if ($item['date'] >= $from && $item['date'] <= $to) {
            $parts[] = (new DateTimeImmutable($item['date']))->format('d/m') . ': ' . $item['text'];
        }
    }

    return implode(' | ', $parts);
}

$employeesById = [];
$attendanceByEmployeeAndDate = [];
foreach ($rows as $row) {
    $employeeId = (int) $row['id'];
    if (!isset($employeesById[$employeeId])) {
        $employeesById[$employeeId] = [
            'id' => $employeeId,
            'name' => (string) $row['full_name'],
            'active' => (int) $row['active'] === 1,
            'created' => substr((string) $row['created_at'], 0, 10),
        ];
    }

    if ($row['work_date'] !== null) {
        $attendanceByEmployeeAndDate[$employeeId][$row['work_date']] = [
            'entry' => $row['entry_at'],
            'exit' => $row['exit_at'],
        ];
    }
}

$employees = array_values($employeesById);
$workDates = [];
$daysInMonth = (int) $firstDay->format('t');
for ($dayNumber = 1; $dayNumber <= $daysInMonth; $dayNumber++) {
    $date = $firstDay->setDate((int) $firstDay->format('Y'), (int) $firstDay->format('m'), $dayNumber);
    if ((int) $date->format('N') <= 5) {
        $workDates[] = $date;
    }
}
$reportPages = array_chunk($workDates, 10);
if ($reportPages === []) {
    $reportPages = [[]];
}

$todayText = (new DateTimeImmutable('today'))->format('Y-m-d');
// Ausente: día laborable ya pasado, sin ninguna marca, desde que el empleado fue dado de alta.
// Si el día es feriado y no hay fichaje no es una ausencia: se muestra como feriado.
function month_cell_text(?array $day, string $date, array $employee, string $todayText, array $holidays = []): string
{
    $entry = $day === null ? '' : format_month_clock($day['entry']);
    $exit = $day === null ? '' : format_month_clock($day['exit']);
    if ($entry === '' && $exit === '') {
        if (isset($holidays[$date])) {
            return 'Feriado';
        }

        return $date < $todayText && $date >= $employee['created'] ? 'A' : '';
    }

    return $entry . ($entry !== '' && $exit !== '' ? ' / ' : "") . $exit;
}

$weekdayNames = [1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes'];
function format_month_clock(?string $value): string
{
    return $value === null ? '' : (new DateTimeImmutable($value))->format('H:i');
}

function safe_month_csv_value(string $value): string
{
    return preg_match('/^\s*[=+\-@]/u', $value) === 1 ? "'" . $value : $value;
}

if (($_GET['export'] ?? null) === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="asistencias_' . $firstDay->format('Y-m') . '.csv"');
    header('X-Content-Type-Options: nosniff');

    $output = fopen('php://output', 'wb');
    if ($output === false) {
        exit;
    }

    fwrite($output, "\xEF\xBB\xBF");
    $csvHeader = ['N', 'Nombre Apellido'];
    foreach ($workDates as $date) {
        $csvHeader[] = $weekdayNames[(int) $date->format('N')] . ' ' . $date->format('d/m') . ' (entrada/salida)';
    }
    $csvHeader[] = 'Observación';
    fputcsv($output, array_map('safe_month_csv_value', $csvHeader), ';', '"', '\\');

    $rowNumber = 0;
    foreach ($employeesById as $employeeId => $employee) {
        $rowNumber++;
        $row = [(string) $rowNumber, $employee['name']];
        foreach ($workDates as $date) {
            $day = $attendanceByEmployeeAndDate[$employeeId][$date->format('Y-m-d')] ?? null;
            $entry = $day === null ? '' : format_month_clock($day['entry']);
            $exit = $day === null ? '' : format_month_clock($day['exit']);
            $dateKey = $date->format('Y-m-d');
            if (isset($vacationsByEmployee[$employeeId][$dateKey]) && !isset($holidays[$dateKey])) {
                $row[] = 'Vacaciones';
                continue;
            }
            $row[] = $entry === '' && $exit === ''
                ? month_cell_text(null, $date->format('Y-m-d'), $employee, $todayText, $holidays)
                : ($entry !== '' ? $entry : '—') . ' / ' . ($exit !== '' ? $exit : '—');
        }
        $row[] = observation_text($observations[$employeeId] ?? [], $monthStart, $monthEnd);
        fputcsv($output, array_map('safe_month_csv_value', $row), ';', '"', '\\');
    }

    fclose($output);
    exit;
}
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="assets/app.css">
    <link rel="stylesheet" href="assets/month-report.css">
    <title>Asistencias del mes | Sistema de Control Horario QR</title>
</head>
<body class="monthly-report-body">
    <main class="monthly-report">
        <nav class="report-actions">
            <a href="attendance.php">Volver a asistencias</a>
            <form method="get" action="attendance_month.php">
                <label for="month">Mes</label>
                <input id="month" name="month" type="month" value="<?= escape_html($firstDay->format('Y-m')) ?>" required>
                <button type="submit">Consultar mes</button>
            </form>
            <a class="button-link" href="attendance_month.php?month=<?= escape_html($firstDay->format('Y-m')) ?>&amp;export=csv">Descargar planilla para Excel</a>
            <button type="button" onclick="window.print()">Descargar PDF</button>
            <p>En la ventana de impresión, elegí “Guardar como PDF”.</p>
        </nav>

        <?php if ($error !== null): ?>
            <p role="alert"><?= escape_html($error) ?></p>
        <?php endif; ?>

        <?php foreach ($reportPages as $pageIndex => $pageDates): ?>
            <?php
                $pageStart = $pageDates[0] ?? $firstDay;
                $pageEnd = $pageDates[count($pageDates) - 1] ?? $firstDay;
                $rowCount = max(18, count($employees));
                $previousPage = $pageIndex > 0 ? $reportPages[$pageIndex - 1] : [];
                $pageLower = $previousPage === []
                    ? $monthStart
                    : $previousPage[count($previousPage) - 1]->modify('+1 day')->format('Y-m-d');
                $pageUpper = $pageIndex === count($reportPages) - 1 ? $monthEnd : $pageEnd->format('Y-m-d');
            ?>
            <section class="report-page">
                <header class="report-heading">
                    <svg class="olive-mark" viewBox="0 0 64 64" role="img" aria-label="Black Olive">
                        <circle cx="32" cy="32" r="29" fill="white" stroke="#252525" stroke-width="1.4" />
                        <path d="M13 32c9-8 23-11 38-10-5 2-8 5-11 10-4 7-11 11-17 9-5-2-7-5-10-9Z" fill="#292929" />
                        <path d="M34 27c6-9 12-12 19-13-4 4-7 8-10 13" fill="#292929" />
                        <ellipse cx="40" cy="38" rx="8" ry="11" fill="#292929" transform="rotate(18 40 38)" />
                    </svg>
                    <div class="report-brand">
                        <div class="brand-name">Black Olive</div>
                        <div>Asistencia Personal</div>
                        <small><?= escape_html(ucfirst($monthName)) ?></small>
                    </div>
                    <div class="report-period">
                        <strong>Semanas:</strong>
                        <?= escape_html($pageStart->format('d/m')) ?> al <?= escape_html($pageEnd->format('d/m')) ?>
                    </div>
                </header>

                <?php
                    $pageHolidays = [];
                    foreach ($pageDates as $legendDate) {
                        $legendKey = $legendDate->format('Y-m-d');
                        if (isset($holidays[$legendKey])) {
                            $pageHolidays[] = $legendDate->format('d/m') . ' ' . $holidays[$legendKey];
                        }
                    }
                ?>
                <p class="report-legend">Cada casillero muestra entrada / salida; A = ausente (sin fichaje); Feriado y Vacaciones = no cuentan como ausencia ni descuentan horas. Las observaciones salen de las justificaciones cargadas por administración.<?php if ($pageHolidays !== []): ?> <strong>Feriados:</strong> <?= escape_html(implode(' · ', $pageHolidays)) ?>.<?php endif; ?></p>

                <table class="report-table">
                    <colgroup>
                        <col class="col-number">
                        <col class="col-name">
                        <?php for ($column = 0; $column < 10; $column++): ?><col class="col-day"><?php endfor; ?>
                        <col class="col-observation">
                    </colgroup>
                    <thead>
                        <tr>
                            <th rowspan="2">N</th>
                            <th rowspan="2">Nombre Apellido</th>
                            <?php for ($column = 0; $column < 10; $column++): ?>
                                <?php $date = $pageDates[$column] ?? null; ?>
                                <th<?= $date !== null && isset($holidays[$date->format('Y-m-d')]) ? ' class="holiday-head" title="' . escape_html($holidays[$date->format('Y-m-d')]) . '"' : '' ?>><?= $date === null ? '' : escape_html($weekdayNames[(int) $date->format('N')]) ?></th>
                            <?php endfor; ?>
                            <th rowspan="2">Observación</th>
                        </tr>
                        <tr>
                            <?php for ($column = 0; $column < 10; $column++): ?>
                                <?php $date = $pageDates[$column] ?? null; ?>
                                <th<?= $date !== null && isset($holidays[$date->format('Y-m-d')]) ? ' class="holiday-head"' : '' ?>><?= $date === null ? '' : escape_html($date->format('d/m')) ?></th>
                            <?php endfor; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php for ($rowIndex = 0; $rowIndex < $rowCount; $rowIndex++): ?>
                            <?php $employee = $employees[$rowIndex] ?? null; ?>
                            <tr>
                                <td><?= $employee === null ? '' : $rowIndex + 1 ?></td>
                                <td class="employee-name"><?= $employee === null ? '' : escape_html($employee['name']) ?></td>
                                <?php for ($column = 0; $column < 10; $column++): ?>
                                    <?php
                                        $date = $pageDates[$column] ?? null;
                                        $day = $employee !== null && $date !== null
                                            ? ($attendanceByEmployeeAndDate[$employee['id']][$date->format('Y-m-d')] ?? null)
                                            : null;
                                        $entry = $day === null ? '' : format_month_clock($day['entry']);
                                        $exit = $day === null ? '' : format_month_clock($day['exit']);
                                        $dateKey = $date === null ? '' : $date->format('Y-m-d');
                                        $holidayName = $dateKey !== '' ? ($holidays[$dateKey] ?? null) : null;
                                        $hasMarks = $entry !== '' || $exit !== '';
                                        $isHoliday = $employee !== null && $holidayName !== null;
                                        $isVacation = $employee !== null && $dateKey !== '' && !$isHoliday
                                            && isset($vacationsByEmployee[$employee['id']][$dateKey]);
                                        $isAbsent = $employee !== null && $date !== null && !$hasMarks && !$isHoliday && !$isVacation
                                            && $dateKey < $todayText && $dateKey >= $employee['created'];
                                    ?>
                                    <td class="time-cell<?= $isAbsent ? ' absent-cell' : '' ?><?= $isHoliday ? ' holiday-cell' : '' ?><?= $isVacation ? ' vacation-cell' : '' ?>"<?= $isHoliday ? ' title="' . escape_html($holidayName) . '"' : '' ?>><?php if ($isVacation): ?>Vacaciones<?php elseif ($hasMarks): ?><?= escape_html($entry) ?><?= $entry !== '' && $exit !== '' ? ' / ' : '' ?><?= escape_html($exit) ?><?php elseif ($isHoliday): ?>Feriado<?php elseif ($isAbsent): ?>A<?php endif; ?></td>
                                <?php endfor; ?>
                                <td class="observation-cell"><?= $employee === null ? '' : escape_html(observation_text($observations[$employee['id']] ?? [], $pageLower, $pageUpper)) ?></td>
                            </tr>
                        <?php endfor; ?>
                    </tbody>
                </table>
            </section>
        <?php endforeach; ?>
    </main>
</body>
</html>

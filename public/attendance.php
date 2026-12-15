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
$holidayName = holidays_for_range($selectedDate, $selectedDate)[$selectedDate] ?? null;
$vacationsToday = vacations_for_range($selectedDate, $selectedDate);
foreach ($employees as $index => $employee) {
    $extraMinutes = null;
    $scheduleDays = $workDaysBySchedule[(int) $employee['schedule_id']] ?? [];
    // Sin días configurados se asume lunes a viernes.
    $isWorkDay = $scheduleDays === [] ? $selectedWeekday <= 5 : isset($scheduleDays[$selectedWeekday]);
    // Vacaciones aprobadas: prevalecen sobre el fichaje y no suman ni descuentan horas.
    $onVacation = $isWorkDay && $holidayName === null && isset($vacationsToday[(int) $employee['id']][$selectedDate]);
    if ($employee['worked_minutes'] !== null && !$onVacation) {
        $expectedMinutes = $isWorkDay && $holidayName === null ? (int) $employee['expected_minutes_per_day'] : 0;
        $extraMinutes = max(0, (int) $employee['worked_minutes'] - $expectedMinutes);
    }
    $employees[$index]['extra_minutes'] = $extraMinutes;
    $employees[$index]['on_vacation'] = $onVacation;
}

$onVacationCount = 0;
$withEntry = 0;
$withExit = 0;
$withoutEntry = 0;
foreach ($employees as $employee) {
    if ($employee['on_vacation']) {
        $onVacationCount++;
        continue;
    }
    if ($employee['entry_at'] !== null) {
        $withEntry++;
    } elseif ($holidayName === null) {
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
        $status = $employee['on_vacation'] ? 'Vacaciones' : (!$hasEntry ? ($holidayName !== null ? 'Feriado' : 'Sin entrada') : ($hasExit ? 'Completa' : 'En curso'));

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
    <link rel="stylesheet" href="assets/app.css?v=2">
    <title>Asistencias | Sistema de Control Horario QR</title>
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap');

        body.att-page {
            margin: 0;
            min-height: 100dvh;
            padding: clamp(14px, 3vw, 32px) clamp(10px, 2.5vw, 22px);
            font-family: "Inter", system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif;
            color: #15201a;
            background:
                radial-gradient(circle at 10% 0%, rgba(45, 82, 61, 0.08) 0%, transparent 45%),
                radial-gradient(circle at 92% 8%, rgba(110, 140, 102, 0.08) 0%, transparent 40%),
                linear-gradient(180deg, #f3f6f3 0%, #eaf0ea 100%);
        }

        main.att-shell {
            width: min(100%, 1140px);
            margin: 0 auto;
            padding: clamp(20px, 3.2vw, 36px) clamp(16px, 3.4vw, 40px);
            background: #ffffff;
            border: 1px solid #dde5dd;
            border-radius: 22px;
            box-shadow:
                0 1px 2px rgba(18, 32, 24, 0.04),
                0 16px 40px -12px rgba(21, 38, 28, 0.1);
            animation: attFadeIn 0.35s cubic-bezier(0.22, 1, 0.36, 1) both;
        }

        main.att-shell::before {
            content: none !important;
            display: none !important;
        }

        @keyframes attFadeIn {
            from { opacity: 0; transform: translateY(8px); }
            to { opacity: 1; transform: translateY(0); }
        }

        .att-topbar {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding-bottom: 16px;
            margin-bottom: 22px;
            border-bottom: 1px solid #e9efe9;
        }

        .att-brand {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            color: #2d523d;
            font-family: "Plus Jakarta Sans", "Inter", system-ui, sans-serif;
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.13em;
            text-transform: uppercase;
        }

        .att-brand-icon {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 30px;
            height: 30px;
            border-radius: 9px;
            background: #e9f2eb;
            color: #2d523d;
        }

        .att-back-link {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 7px 14px;
            border-radius: 999px;
            background: #f5f8f5;
            border: 1px solid #dce5dc;
            color: #3d4d44;
            font-size: 0.84rem;
            font-weight: 600;
            text-decoration: none;
            transition: background-color 0.18s ease, border-color 0.18s ease, color 0.18s ease, transform 0.18s ease;
        }

        .att-back-link:hover {
            background: #e9f2eb;
            border-color: #c9decb;
            color: #2d523d;
            transform: translateX(-1px);
        }

        .att-header {
            display: flex;
            flex-wrap: wrap;
            align-items: flex-end;
            justify-content: space-between;
            gap: 16px;
            margin-bottom: 20px;
        }

        .att-header h1 {
            margin: 0 0 4px;
            font-family: "Plus Jakarta Sans", "Inter", system-ui, sans-serif;
            font-size: clamp(1.55rem, 3.2vw, 2rem);
            font-weight: 700;
            letter-spacing: -0.025em;
            line-height: 1.15;
            color: #15201a;
        }

        .att-header .page-subtitle {
            margin: 0;
            color: #5f6e65;
            font-size: 0.94rem;
        }

        .att-shell .date-filter {
            display: flex;
            flex-wrap: wrap;
            align-items: flex-end;
            gap: 10px;
            margin: 0;
            padding: 12px 14px;
            background: #f6f9f6;
            border: 1px solid #dfe7df;
            border-radius: 14px;
        }

        .att-shell .date-filter p {
            margin: 0;
        }

        .att-shell .date-filter br {
            display: none;
        }

        .att-shell .date-filter label {
            display: block;
            margin-bottom: 5px;
            font-size: 0.74rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: #5e6d64;
        }

        .att-shell .date-filter input[type="date"] {
            width: auto;
            min-width: 175px;
            min-height: 40px;
            padding: 7px 12px;
            border-radius: 9px;
            border: 1px solid #c5d1c5;
            background: #ffffff;
            font-size: 0.92rem;
        }

        .att-shell .date-filter button {
            min-height: 40px;
            padding: 8px 16px;
            border-radius: 9px;
            font-size: 0.88rem;
            background: linear-gradient(180deg, #356048 0%, #274a37 100%);
            border-color: #274a37;
        }

        .att-shell .page-actions {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 8px;
            margin: 0 0 22px;
            padding: 10px 12px;
            background: #f9fbf9;
            border: 1px solid #e4ece4;
            border-radius: 14px;
        }

        .att-shell .page-actions .button-link {
            min-height: 38px;
            padding: 7px 13px;
            gap: 7px;
            font-size: 0.84rem;
            font-weight: 600;
            border-radius: 9px;
            white-space: nowrap;
        }

        .att-shell .page-actions .button-link:first-child {
            margin-right: 0;
            background: linear-gradient(180deg, #356048 0%, #274a37 100%);
            border-color: #274a37;
            color: #ffffff;
        }

        .att-shell .page-actions .button-link.secondary {
            background: #ffffff;
            border-color: #d3ddd3;
            color: #29382f;
        }

        .att-shell .page-actions .button-link.secondary:hover {
            background: #eef5ef;
            border-color: #9cb39d;
            color: #234632;
        }

        .att-shell .summary-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 14px;
            margin: 0 0 26px;
        }

        .att-shell .summary-card {
            position: relative;
            min-height: 98px;
            padding: 16px 18px;
            background: linear-gradient(180deg, #ffffff 0%, #f8fbf8 100%);
            border: 1px solid #dfe7df;
            border-top: 3px solid #2d523d;
            border-radius: 14px;
            box-shadow: 0 2px 8px -2px rgba(21, 38, 28, 0.05);
            color: #5d6c63;
            font-size: 0.76rem;
            font-weight: 700;
            letter-spacing: 0.045em;
            text-transform: uppercase;
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }

        .att-shell .summary-card:nth-child(2) { border-top-color: #2e7d4f; }
        .att-shell .summary-card:nth-child(3) { border-top-color: #32707a; }
        .att-shell .summary-card:nth-child(4) { border-top-color: #b46a1e; }

        .att-shell .summary-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 22px -8px rgba(26, 52, 37, 0.13);
        }

        .att-shell .summary-card strong {
            display: block;
            margin-top: 10px;
            color: #15201a;
            font-family: "Plus Jakarta Sans", "Inter", system-ui, sans-serif;
            font-size: clamp(1.5rem, 2.5vw, 1.85rem);
            font-weight: 700;
            line-height: 1.05;
            text-transform: none;
            font-variant-numeric: tabular-nums;
        }

        .att-table-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            margin: 0 0 12px;
        }

        .att-shell .section-title {
            margin: 0;
            font-family: "Plus Jakarta Sans", "Inter", system-ui, sans-serif;
            font-size: 1.08rem;
            font-weight: 700;
            color: #15201a;
        }

        .att-date-chip {
            padding: 4px 11px;
            border-radius: 999px;
            background: #eef4ef;
            border: 1px solid #d4e2d5;
            color: #2d523d;
            font-size: 0.8rem;
            font-weight: 600;
            font-variant-numeric: tabular-nums;
        }

        .att-shell .table-wrap {
            overflow-x: auto;
            background: #ffffff;
            border: 1px solid #dce5dc;
            border-radius: 14px;
            box-shadow: 0 2px 10px -3px rgba(21, 38, 28, 0.05);
        }

        .att-shell table {
            width: 100%;
            min-width: 740px;
            border-collapse: collapse;
            text-align: left;
        }

        .att-shell th {
            padding: 13px 15px;
            background: #f6f9f6;
            border-bottom: 1px solid #dfe7df;
            color: #5b6a61;
            font-size: 0.73rem;
            font-weight: 700;
            letter-spacing: 0.055em;
            text-transform: uppercase;
            white-space: nowrap;
        }

        .att-shell td {
            padding: 13px 15px;
            border-bottom: 1px solid #edf2ed;
            color: #1b2820;
            font-size: 0.91rem;
            font-variant-numeric: tabular-nums;
        }

        .att-shell td:first-child {
            font-weight: 600;
            color: #15201a;
        }

        .att-shell tbody tr {
            transition: background-color 0.14s ease;
        }

        .att-shell tbody tr:hover {
            background: #f7faf7;
        }

        .att-shell tbody tr:last-child td {
            border-bottom: 0;
        }

        .att-shell .status-badge {
            display: inline-flex;
            min-height: 26px;
            align-items: center;
            gap: 6px;
            padding: 4px 11px;
            border-radius: 999px;
            font-size: 0.77rem;
            font-weight: 650;
            white-space: nowrap;
        }

        .att-shell .status-badge::before {
            content: "";
            width: 6px;
            height: 6px;
            border-radius: 50%;
            background: currentColor;
        }

        .att-shell .status-complete { color: #225438; background: #e6f4ea; }
        .att-shell .status-progress { color: #7c5410; background: #fff4d6; }
        .att-shell .status-pending { color: #56626c; background: #eef1f3; }

        .att-shell .action-link {
            width: auto !important;
            min-height: 32px;
            padding: 5px 12px;
            gap: 5px;
            font-size: 0.82rem;
            border-radius: 8px;
        }

        @media (max-width: 860px) {
            .att-shell .summary-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 640px) {
            main.att-shell {
                padding: 18px 14px;
                border-radius: 16px;
            }
            .att-header {
                align-items: stretch;
            }
            .att-shell .date-filter {
                width: 100%;
            }
            .att-shell .date-filter p,
            .att-shell .date-filter input[type="date"],
            .att-shell .date-filter button {
                width: 100%;
            }
            .att-shell .page-actions .button-link {
                width: 100%;
            }
            .att-shell .summary-grid {
                gap: 10px;
            }
            .att-shell .summary-card {
                min-height: 82px;
                padding: 13px 14px;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            *, *::before, *::after {
                animation-duration: 0.01ms !important;
                transition-duration: 0.01ms !important;
            }
        }
    </style>
</head>
<body class="att-page">
    <main class="att-shell">
        <header class="att-topbar">
            <div class="att-brand">
                <span class="att-brand-icon" aria-hidden="true">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M11 20A7 7 0 0 1 9.8 6.1C15.5 5 17 4.48 19 2c1 2 2 4.18 2 8 0 5.5-4.78 10-10 10Z"/><path d="M2 21c0-3 1.85-5.36 5.08-6C9.5 14.52 12 13 13 12"/></svg>
                </span>
                <span>Black Olive · Asistencia Personal</span>
            </div>
            <a class="att-back-link" href="index.php">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 19-7-7 7-7"/><path d="M19 12H5"/></svg>
                <span>Volver al inicio</span>
            </a>
        </header>

        <div class="att-header">
            <div>
                <h1>Asistencias</h1>
                <p class="page-subtitle">Consulta y administra las marcas del personal por fecha.</p>
            </div>
            <form class="date-filter" method="get" action="attendance.php">
                <p>
                    <label for="date">Día a consultar</label><br>
                    <input id="date" name="date" type="date" value="<?= escape_html($selectedDate) ?>" required>
                </p>
                <button type="submit">Consultar día</button>
            </form>
        </div>

        <?php if ($success !== null): ?>
            <p role="status"><?= escape_html((string) $success) ?></p>
        <?php endif; ?>
        <?php if ($error !== null): ?>
            <p role="alert"><?= escape_html($error) ?></p>
        <?php endif; ?>

        <nav class="page-actions" aria-label="Acciones de asistencias">
            <a class="button-link" href="attendance_manual.php?date=<?= escape_html($selectedDate) ?>">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 8v8"/><path d="M8 12h8"/></svg>
                <span>Cargar asistencia manual</span>
            </a>
            <a class="button-link secondary" href="attendance.php?date=<?= escape_html($selectedDate) ?>&amp;export=csv">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                <span>Descargar planilla para Excel</span>
            </a>
            <a class="button-link secondary" href="justifications.php?month=<?= escape_html(substr($selectedDate, 0, 7)) ?>">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><path d="M14 2v6h6"/><line x1="16" y1="13" x2="8" y2="13"/></svg>
                <span>Justificar ausencia / novedad</span>
            </a>
            <a class="button-link secondary" href="employee_dashboard.php">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><polyline points="12 7 12 12 15 14"/></svg>
                <span>Horas extra por empleado</span>
            </a>
            <a class="button-link secondary" href="attendance_month.php?month=<?= escape_html(substr($selectedDate, 0, 7)) ?>">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect width="12" height="8" x="6" y="14"/></svg>
                <span>Informe mensual PDF</span>
            </a>
        </nav>

        <div class="summary-grid" aria-label="Resumen del día">
            <div class="summary-card">Empleados <strong><?= count($employees) ?></strong></div>
            <div class="summary-card">Con entrada <strong><?= $withEntry ?></strong></div>
            <div class="summary-card">Con salida <strong><?= $withExit ?></strong></div>
            <div class="summary-card">Sin entrada <strong><?= $withoutEntry ?></strong></div>
            <?php if ($onVacationCount > 0): ?><div class="summary-card">De vacaciones <strong><?= $onVacationCount ?></strong></div><?php endif; ?>
            <?php if ($holidayName !== null): ?><div class="summary-card">Feriado <strong><?= escape_html($holidayName) ?></strong></div><?php endif; ?>
        </div>

        <div class="att-table-head">
            <h2 class="section-title">Registro del día</h2>
            <span class="att-date-chip"><?= escape_html((new DateTimeImmutable($selectedDate))->format('d/m/Y')) ?></span>
        </div>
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
                                $isHolidayWithoutEntry = !$hasEntry && $holidayName !== null;
                                $status = $isHolidayWithoutEntry ? 'Feriado' : (!$hasEntry ? 'Sin entrada' : ($hasExit ? 'Completa' : 'En curso'));
                                $statusClass = $isHolidayWithoutEntry ? 'status-holiday' : (!$hasEntry ? 'status-pending' : ($hasExit ? 'status-complete' : 'status-progress'));
                                if ($employee['on_vacation']) {
                                    $status = 'Vacaciones';
                                    $statusClass = 'status-holiday';
                                }
                            ?>
                            <tr>
                                <td><?= escape_html($employee['full_name']) ?><?= (int) $employee['active'] === 1 ? '' : ' (inactivo)' ?></td>
                                <td><?= escape_html($employee['schedule_name']) ?></td>
                                <td><?= escape_html(format_attendance_time($employee['entry_at'])) ?></td>
                                <td><?= escape_html(format_attendance_time($employee['exit_at'])) ?></td>
                                <td><?= escape_html(format_attendance_duration($employee['worked_minutes'] === null ? null : (int) $employee['worked_minutes'])) ?></td>
                                <td><?= $employee['extra_minutes'] === null ? '—' : ((int) $employee['extra_minutes'] > 0 ? '<strong>' . escape_html(format_attendance_duration((int) $employee['extra_minutes'])) . '</strong>' : '0 h 00 min') ?></td>
                                <td><span class="status-badge <?= $statusClass ?>"><?= escape_html($status) ?></span></td>
                                <td>
                                    <a class="button-link secondary action-link" href="attendance_edit.php?employee_id=<?= (int) $employee['id'] ?>&amp;date=<?= escape_html($selectedDate) ?>">
                                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg>
                                        <span>Editar</span>
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </main>
</body>
</html>
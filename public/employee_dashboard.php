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

$timezone = new DateTimeZone(date_default_timezone_get());
$today = new DateTimeImmutable('today', $timezone);
$error = null;

/** Fecha de cobro de un mes; si el mes es más corto que el día de cobro, usa el último día. */
function pay_date_for_month(int $year, int $month, int $payDay, DateTimeZone $timezone): DateTimeImmutable
{
    $firstOfMonth = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month), $timezone);
    $day = min($payDay, (int) $firstOfMonth->format('t'));

    return $firstOfMonth->setDate($year, $month, $day);
}

function shift_pay_date(DateTimeImmutable $payDate, int $payDay, int $months, DateTimeZone $timezone): DateTimeImmutable
{
    $firstOfMonth = $payDate->modify('first day of this month')->modify(sprintf('%+d months', $months));

    return pay_date_for_month((int) $firstOfMonth->format('Y'), (int) $firstOfMonth->format('n'), $payDay, $timezone);
}

function parse_dashboard_date(mixed $value, DateTimeZone $timezone): ?DateTimeImmutable
{
    if (!is_string($value) || $value === '') {
        return null;
    }

    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $timezone);

    return $parsed !== false && $parsed->format('Y-m-d') === $value ? $parsed : null;
}

function format_dashboard_minutes(int $minutes): string
{
    $sign = $minutes < 0 ? '-' : '';
    $minutes = abs($minutes);

    return sprintf('%s%d h %02d min', $sign, intdiv($minutes, 60), $minutes % 60);
}

function format_dashboard_time(?string $value): string
{
    return $value === null ? '—' : (new DateTimeImmutable($value))->format('H:i');
}

$employees = [];
try {
    $pdo = database_connection();
    $employees = $pdo->query(
        'SELECT id, full_name, active, pay_day FROM employees ORDER BY active DESC, full_name'
    )->fetchAll();
} catch (Throwable $exception) {
    error_log($exception->getMessage());
    $error = 'No se pudieron cargar los empleados. Revisá la conexión con la base de datos (¿ya ejecutaste la migración 002?).';
}

$employeeId = filter_var($_GET['employee_id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$employee = null;
foreach ($employees as $candidate) {
    if ($employeeId !== false && (int) $candidate['id'] === (int) $employeeId) {
        $employee = $candidate;
        break;
    }
}

$payDay = $employee !== null && $employee['pay_day'] !== null ? (int) $employee['pay_day'] : null;
$periods = [];
$from = null;
$to = null;
$periodLabel = '';

if ($employee !== null) {
    if ($payDay !== null) {
        // Último cobro ya ocurrido (hoy incluido) y el siguiente.
        $lastPay = pay_date_for_month((int) $today->format('Y'), (int) $today->format('n'), $payDay, $timezone);
        if ($lastPay > $today) {
            $lastPay = shift_pay_date($lastPay, $payDay, -1, $timezone);
        }
        $nextPay = shift_pay_date($lastPay, $payDay, 1, $timezone);

        // El período que termina en una fecha de cobro empieza el día siguiente al cobro anterior.
        $periods[$nextPay->format('Y-m-d')] = [
            'start' => $lastPay->modify('+1 day'),
            'end' => $nextPay,
            'label' => 'En curso: hasta el cobro del ' . $nextPay->format('d/m/Y'),
        ];
        $payCursor = $lastPay;
        for ($i = 0; $i < 6; $i++) {
            $previousPay = shift_pay_date($payCursor, $payDay, -1, $timezone);
            $periods[$payCursor->format('Y-m-d')] = [
                'start' => $previousPay->modify('+1 day'),
                'end' => $payCursor,
                'label' => 'Cobro del ' . $payCursor->format('d/m/Y'),
            ];
            $payCursor = $previousPay;
        }
    }

    $customFrom = parse_dashboard_date($_GET['from'] ?? null, $timezone);
    $customTo = parse_dashboard_date($_GET['to'] ?? null, $timezone);
    $requestedPeriod = is_string($_GET['period'] ?? null) ? $_GET['period'] : '';

    if ($customFrom !== null && $customTo !== null) {
        if ($customFrom > $customTo) {
            $error = 'La fecha "desde" no puede ser posterior a "hasta".';
        } elseif ($customFrom->diff($customTo)->days > 400) {
            $error = 'El rango máximo es de 400 días.';
        } else {
            $from = $customFrom;
            $to = $customTo;
            $periodLabel = 'Rango personalizado';
        }
    }

    if ($from === null && $periods !== []) {
        // Por defecto: el último período ya cerrado (el que corresponde cobrar).
        $selectedKey = isset($periods[$requestedPeriod]) ? $requestedPeriod : (string) array_key_first(array_slice($periods, 1, 1, true));
        $from = $periods[$selectedKey]['start'];
        $to = $periods[$selectedKey]['end'];
        $periodLabel = $periods[$selectedKey]['label'];
    }

    if ($from === null) {
        $from = $today->modify('first day of this month');
        $to = $today;
        $periodLabel = 'Mes actual (este empleado no tiene día de cobro cargado)';
    }
}

$rows = [];
$totalWorked = 0;
$totalExpected = 0;
$totalExtra = 0;
$incompleteDays = 0;

if ($employee !== null && $from !== null && $to !== null && $error === null) {
    try {
        $pdo = database_connection();
        $fromText = $from->format('Y-m-d');
        $toText = $to->format('Y-m-d');
        $employeeKey = (int) $employee['id'];

        $dayStatement = $pdo->prepare(
            'SELECT work_date, entry_at, exit_at, worked_minutes FROM attendance_days
             WHERE employee_id = :employee_id AND work_date BETWEEN :from_date AND :to_date'
        );
        $dayStatement->execute(['employee_id' => $employeeKey, 'from_date' => $fromText, 'to_date' => $toText]);
        $attendanceByDate = [];
        foreach ($dayStatement->fetchAll() as $dayRow) {
            $attendanceByDate[$dayRow['work_date']] = $dayRow;
        }

        // Feriados del período: no tienen horas previstas, así que ni suman ni descuentan.
        $holidays = holidays_for_range($fromText, $toText);

        // Vacaciones aprobadas (por legajo): ni suman ni descuentan horas.
        $vacationDates = vacations_for_range($fromText, $toText)[$employeeKey] ?? [];

        $absenceStatement = $pdo->prepare(
            "SELECT absence_date FROM absences
             WHERE employee_id = :employee_id AND status = 'approved' AND absence_date BETWEEN :from_date AND :to_date"
        );
        $absenceStatement->execute(['employee_id' => $employeeKey, 'from_date' => $fromText, 'to_date' => $toText]);
        $approvedAbsences = array_fill_keys($absenceStatement->fetchAll(PDO::FETCH_COLUMN), true);

        $historyStatement = $pdo->prepare(
            'SELECT schedule_id, effective_from FROM employee_schedule_history
             WHERE employee_id = :employee_id ORDER BY effective_from'
        );
        $historyStatement->execute(['employee_id' => $employeeKey]);
        $history = $historyStatement->fetchAll();

        $employeeScheduleStatement = $pdo->prepare('SELECT schedule_id FROM employees WHERE id = :id');
        $employeeScheduleStatement->execute(['id' => $employeeKey]);
        $currentScheduleId = (int) $employeeScheduleStatement->fetchColumn();

        $schedules = [];
        foreach ($pdo->query('SELECT id, name, expected_minutes_per_day FROM schedules')->fetchAll() as $scheduleRow) {
            $schedules[(int) $scheduleRow['id']] = [
                'name' => (string) $scheduleRow['name'],
                'expected' => (int) $scheduleRow['expected_minutes_per_day'],
                'days' => [],
            ];
        }
        foreach ($pdo->query('SELECT schedule_id, weekday FROM schedule_work_days')->fetchAll() as $workDayRow) {
            $schedules[(int) $workDayRow['schedule_id']]['days'][(int) $workDayRow['weekday']] = true;
        }

        $scheduleForDate = static function (string $date) use ($history, $currentScheduleId): int {
            $found = null;
            foreach ($history as $entry) {
                if ($entry['effective_from'] <= $date) {
                    $found = (int) $entry['schedule_id'];
                }
            }

            return $found ?? ($history !== [] ? (int) $history[0]['schedule_id'] : $currentScheduleId);
        };

        for ($cursor = $from; $cursor <= $to; $cursor = $cursor->modify('+1 day')) {
            $date = $cursor->format('Y-m-d');
            $weekday = (int) $cursor->format('N');
            $schedule = $schedules[$scheduleForDate($date)] ?? ['name' => '—', 'expected' => 0, 'days' => []];

            // Si el horario no tiene días configurados se asume lunes a viernes (igual que el informe mensual).
            $isWorkDay = $schedule['days'] === [] ? $weekday <= 5 : isset($schedule['days'][$weekday]);
            $attendance = $attendanceByDate[$date] ?? null;
            // Una justificación solo anula las horas previstas si ese día no hubo fichaje (si vino, es una novedad).
            $isAbsent = isset($approvedAbsences[$date]) && $attendance === null;
            $holidayName = $holidays[$date] ?? null;

            // Vacaciones: prevalecen sobre el fichaje. La administración lo corrige después y se pagan esos días.
            if ($isWorkDay && $holidayName === null && isset($vacationDates[$date])) {
                $rows[] = [
                    'date' => $cursor,
                    'entry' => $attendance['entry_at'] ?? null,
                    'exit' => $attendance['exit_at'] ?? null,
                    'worked' => null,
                    'expected' => 0,
                    'balance' => null,
                    'extra' => 0,
                    'note' => $attendance === null ? 'Vacaciones' : 'Vacaciones (hay fichaje cargado: revisar)',
                    'schedule' => $schedule['name'],
                ];
                continue;
            }
            $expected = $isWorkDay && !$isAbsent && $holidayName === null ? $schedule['expected'] : 0;

            if ($attendance === null && $expected === 0) {
                // Feriado en día laborable sin fichaje: se lista como feriado (sin balance), no como falta.
                if ($holidayName !== null && $isWorkDay && $cursor < $today) {
                    $rows[] = [
                        'date' => $cursor,
                        'entry' => null,
                        'exit' => null,
                        'worked' => null,
                        'expected' => 0,
                        'balance' => null,
                        'extra' => 0,
                        'note' => 'Feriado: ' . $holidayName,
                        'schedule' => $schedule['name'],
                    ];
                }
                continue;
            }

            $complete = $attendance !== null && $attendance['entry_at'] !== null && $attendance['exit_at'] !== null;
            $worked = $complete ? (int) $attendance['worked_minutes'] : null;
            $isFutureOrToday = $cursor >= $today;

            $extra = 0;
            $balance = null;
            $note = '';

            if ($attendance === null) {
                if ($isFutureOrToday) {
                    continue;
                }
                $balance = -$expected;
                $note = 'Sin fichaje';
            } elseif (!$complete) {
                $note = 'Incompleto (falta ' . ($attendance['entry_at'] === null ? 'entrada' : 'salida') . ')';
                $incompleteDays++;
            } else {
                $balance = $worked - $expected;
                $extra = max(0, $balance);
                if ($holidayName !== null) {
                    $note = 'Feriado trabajado: ' . $holidayName;
                } elseif (!$isWorkDay) {
                    $note = 'Día no laborable';
                }
                $totalWorked += $worked;
            }

            if ($balance !== null) {
                $totalExpected += $expected;
            }
            $totalExtra += $extra;

            $rows[] = [
                'date' => $cursor,
                'entry' => $attendance['entry_at'] ?? null,
                'exit' => $attendance['exit_at'] ?? null,
                'worked' => $worked,
                'expected' => $expected,
                'balance' => $balance,
                'extra' => $extra,
                'note' => $note,
                'schedule' => $schedule['name'],
            ];
        }
    } catch (Throwable $exception) {
        error_log($exception->getMessage());
        $rows = [];
        $error = 'No se pudo calcular el período. Revisá la conexión con la base de datos.';
    }
}

$totalBalance = array_sum(array_map(static fn (array $row): int => (int) ($row['balance'] ?? 0), $rows));
$weekdayNames = [1 => 'Lun', 2 => 'Mar', 3 => 'Mié', 4 => 'Jue', 5 => 'Vie', 6 => 'Sáb', 7 => 'Dom'];
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="assets/app.css?v=2">
    <title>Horas extra por empleado | Sistema de Control Horario QR</title>
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap');

        body.dash-page {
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

        main.dash-shell {
            width: min(100%, 1140px);
            margin: 0 auto;
            padding: clamp(20px, 3.2vw, 36px) clamp(16px, 3.4vw, 40px);
            background: #ffffff;
            border: 1px solid #dde5dd;
            border-radius: 22px;
            box-shadow:
                0 1px 2px rgba(18, 32, 24, 0.04),
                0 16px 40px -12px rgba(21, 38, 28, 0.1);
            animation: dashFadeIn 0.35s cubic-bezier(0.22, 1, 0.36, 1) both;
        }

        main.dash-shell::before {
            content: none !important;
            display: none !important;
        }

        @keyframes dashFadeIn {
            from { opacity: 0; transform: translateY(8px); }
            to { opacity: 1; transform: translateY(0); }
        }

        .dash-topbar {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding-bottom: 16px;
            margin-bottom: 22px;
            border-bottom: 1px solid #e9efe9;
        }

        .dash-brand {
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

        .dash-brand-icon {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 30px;
            height: 30px;
            border-radius: 9px;
            background: #e9f2eb;
            color: #2d523d;
        }

        .dash-back-link {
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

        .dash-back-link:hover {
            background: #e9f2eb;
            border-color: #c9decb;
            color: #2d523d;
            transform: translateX(-1px);
        }

        .dash-header {
            margin-bottom: 20px;
        }

        .dash-header h1 {
            margin: 0 0 6px;
            font-family: "Plus Jakarta Sans", "Inter", system-ui, sans-serif;
            font-size: clamp(1.55rem, 3.2vw, 2rem);
            font-weight: 700;
            letter-spacing: -0.025em;
            line-height: 1.15;
            color: #15201a;
        }

        .dash-header .page-subtitle {
            margin: 0;
            color: #5f6e65;
            font-size: 0.94rem;
        }

        .dash-filters {
            display: flex;
            flex-direction: column;
            gap: 12px;
            margin-bottom: 22px;
        }

        .dash-shell .date-filter {
            display: flex;
            flex-wrap: wrap;
            align-items: flex-end;
            gap: 12px;
            margin: 0;
            padding: 15px 18px;
            background: #f6f9f6;
            border: 1px solid #dfe7df;
            border-radius: 14px;
        }

        .dash-shell .date-filter.is-range {
            background: #fbfdfb;
            border-color: #e6ede6;
            padding: 13px 18px;
        }

        .dash-shell .date-filter p {
            margin: 0;
            flex: 1 1 220px;
        }

        .dash-shell .date-filter.is-range p {
            flex: 0 1 210px;
        }

        .dash-shell .date-filter br {
            display: none;
        }

        .dash-shell .date-filter label {
            display: block;
            margin-bottom: 6px;
            font-size: 0.74rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: #5e6d64;
        }

        .dash-shell .date-filter select,
        .dash-shell .date-filter input[type="date"] {
            width: 100%;
            min-height: 42px;
            padding: 8px 12px;
            border-radius: 9px;
            border: 1px solid #c5d1c5;
            background: #ffffff;
            color: #15201a;
            font-size: 0.92rem;
        }

        .dash-shell .date-filter button {
            min-height: 42px;
            padding: 9px 18px;
            border-radius: 9px;
            font-size: 0.88rem;
            font-weight: 600;
        }

        .dash-shell .date-filter button:not(.secondary) {
            background: linear-gradient(180deg, #356048 0%, #274a37 100%);
            border-color: #274a37;
            color: #ffffff;
        }

        .dash-shell .date-filter button.secondary {
            background: #ffffff;
            border-color: #cbd5cb;
            color: #29382f;
        }

        .dash-shell .date-filter button.secondary:hover {
            background: #eef5ef;
            border-color: #9cb39d;
            color: #234632;
        }

        .dash-period-head {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            margin: 24px 0 16px;
            padding-top: 20px;
            border-top: 1px solid #e9efe9;
        }

        .dash-period-head .section-title {
            margin: 0;
            font-family: "Plus Jakarta Sans", "Inter", system-ui, sans-serif;
            font-size: 1.2rem;
            font-weight: 700;
            color: #15201a;
        }

        .dash-period-pill {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            padding: 5px 13px;
            border-radius: 999px;
            background: #eef5ef;
            border: 1px solid #d1e2d3;
            color: #264a36;
            font-size: 0.82rem;
            font-weight: 600;
        }

        .dash-shell .summary-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 14px;
            margin: 0 0 16px;
        }

        .dash-shell .summary-card {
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

        .dash-shell .summary-card:nth-child(1) { border-top-color: #b87814; }
        .dash-shell .summary-card:nth-child(2) { border-top-color: #2e7d4f; }
        .dash-shell .summary-card:nth-child(3) { border-top-color: #32707a; }
        .dash-shell .summary-card:nth-child(4) { border-top-color: #2d523d; }

        .dash-shell .summary-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 22px -8px rgba(26, 52, 37, 0.13);
        }

        .dash-shell .summary-card strong {
            display: block;
            margin-top: 10px;
            color: #15201a;
            font-family: "Plus Jakarta Sans", "Inter", system-ui, sans-serif;
            font-size: clamp(1.32rem, 2.2vw, 1.65rem);
            font-weight: 700;
            line-height: 1.08;
            text-transform: none;
            font-variant-numeric: tabular-nums;
        }

        .dash-note {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            margin: 0 0 20px;
            padding: 12px 15px;
            background: #f7faf7;
            border: 1px solid #e3ebe3;
            border-radius: 12px;
            color: #57665d;
            font-size: 0.83rem;
            line-height: 1.48;
        }

        .dash-note svg {
            flex: 0 0 auto;
            margin-top: 2px;
            color: #2d523d;
        }

        .dash-note small {
            color: inherit;
            font-size: inherit;
            line-height: inherit;
        }

        .dash-shell .table-wrap {
            overflow-x: auto;
            background: #ffffff;
            border: 1px solid #dce5dc;
            border-radius: 14px;
            box-shadow: 0 2px 10px -3px rgba(21, 38, 28, 0.05);
        }

        .dash-shell table {
            width: 100%;
            min-width: 780px;
            border-collapse: collapse;
            text-align: left;
        }

        .dash-shell th {
            padding: 13px 14px;
            background: #f6f9f6;
            border-bottom: 1px solid #dfe7df;
            color: #5b6a61;
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.055em;
            text-transform: uppercase;
            white-space: nowrap;
        }

        .dash-shell td {
            padding: 12px 14px;
            border-bottom: 1px solid #edf2ed;
            color: #1b2820;
            font-size: 0.9rem;
            font-variant-numeric: tabular-nums;
        }

        .dash-shell td:first-child {
            font-weight: 600;
            white-space: nowrap;
        }

        .dash-shell tbody tr {
            transition: background-color 0.14s ease;
        }

        .dash-shell tbody tr:hover {
            background: #f7faf7;
        }

        .dash-shell tbody tr:last-child td {
            border-bottom: 0;
        }

        .dash-shell .action-link {
            width: auto !important;
            min-height: 32px;
            padding: 5px 12px;
            gap: 5px;
            font-size: 0.82rem;
            border-radius: 8px;
        }

        .dash-empty {
            padding: 28px 20px;
            text-align: center;
            background: #f8fbf8;
            border: 1px dashed #cdd8cd;
            border-radius: 14px;
            color: #5a6960;
            font-size: 0.93rem;
        }

        @media (max-width: 860px) {
            .dash-shell .summary-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 640px) {
            main.dash-shell {
                padding: 18px 14px;
                border-radius: 16px;
            }
            .dash-shell .date-filter p,
            .dash-shell .date-filter.is-range p,
            .dash-shell .date-filter select,
            .dash-shell .date-filter input[type="date"],
            .dash-shell .date-filter button {
                width: 100%;
                flex: 1 1 100%;
            }
            .dash-shell .summary-grid {
                gap: 10px;
            }
            .dash-shell .summary-card {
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
<body class="dash-page">
    <main class="dash-shell">
        <header class="dash-topbar">
            <div class="dash-brand">
                <span class="dash-brand-icon" aria-hidden="true">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M11 20A7 7 0 0 1 9.8 6.1C15.5 5 17 4.48 19 2c1 2 2 4.18 2 8 0 5.5-4.78 10-10 10Z"/><path d="M2 21c0-3 1.85-5.36 5.08-6C9.5 14.52 12 13 13 12"/></svg>
                </span>
                <span>Black Olive · Asistencia Personal</span>
            </div>
            <a class="dash-back-link" href="index.php">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 19-7-7 7-7"/><path d="M19 12H5"/></svg>
                <span>Volver al inicio</span>
            </a>
        </header>

        <div class="dash-header">
            <h1>Horas extra por empleado</h1>
            <p class="page-subtitle">Elegí un empleado y el período para ver sus horas trabajadas y extra.</p>
        </div>

        <?php if ($error !== null): ?>
            <p role="alert"><?= escape_html($error) ?></p>
        <?php endif; ?>

        <div class="dash-filters">
            <form class="date-filter" method="get" action="employee_dashboard.php">
                <p>
                    <label for="employee_id">Empleado</label><br>
                    <select id="employee_id" name="employee_id" required>
                        <option value="">Elegí un empleado</option>
                        <?php foreach ($employees as $candidate): ?>
                            <option value="<?= (int) $candidate['id'] ?>" <?= $employee !== null && (int) $employee['id'] === (int) $candidate['id'] ? 'selected' : '' ?>>
                                <?= escape_html($candidate['full_name']) ?><?= (int) $candidate['active'] === 1 ? '' : ' (inactivo)' ?><?= $candidate['pay_day'] === null ? '' : ' · cobra el ' . (int) $candidate['pay_day'] ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </p>
                <?php if ($periods !== []): ?>
                    <p>
                        <label for="period">Período de cobro</label><br>
                        <select id="period" name="period">
                            <?php foreach ($periods as $key => $period): ?>
                                <option value="<?= escape_html((string) $key) ?>" <?= $from !== null && $to !== null && $from->format('Y-m-d') === $period['start']->format('Y-m-d') && $to->format('Y-m-d') === $period['end']->format('Y-m-d') ? 'selected' : '' ?>>
                                    <?= escape_html($period['label']) ?> (<?= escape_html($period['start']->format('d/m')) ?> al <?= escape_html($period['end']->format('d/m')) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </p>
                <?php endif; ?>
                <button type="submit">Ver período</button>
            </form>

            <?php if ($employee !== null): ?>
                <form class="date-filter is-range" method="get" action="employee_dashboard.php">
                    <input type="hidden" name="employee_id" value="<?= (int) $employee['id'] ?>">
                    <p>
                        <label for="from">O elegí un rango: desde</label><br>
                        <input id="from" name="from" type="date" value="<?= $from !== null ? escape_html($from->format('Y-m-d')) : '' ?>" required>
                    </p>
                    <p>
                        <label for="to">hasta</label><br>
                        <input id="to" name="to" type="date" value="<?= $to !== null ? escape_html($to->format('Y-m-d')) : '' ?>" required>
                    </p>
                    <button type="submit" class="secondary">Ver rango</button>
                </form>
                <?php if ($payDay === null): ?>
                    <p role="alert">Este empleado no tiene día de cobro cargado. <a href="employees.php?edit=<?= (int) $employee['id'] ?>">Cargalo acá</a> para poder elegir períodos de cobro.</p>
                <?php endif; ?>
            <?php endif; ?>
        </div>

        <?php if ($employee === null && $error === null): ?>
            <div class="dash-empty">
                Seleccioná un empleado arriba para consultar el detalle diario, horas extra y balance neto del período.
            </div>
        <?php endif; ?>

        <?php if ($employee !== null && $from !== null && $to !== null && $error === null): ?>
            <div class="dash-period-head">
                <h2 class="section-title">
                    <?= escape_html($employee['full_name']) ?> · <?= escape_html($from->format('d/m/Y')) ?> al <?= escape_html($to->format('d/m/Y')) ?>
                </h2>
                <span class="dash-period-pill"><?= escape_html($periodLabel) ?></span>
            </div>

            <div class="summary-grid" aria-label="Resumen del período">
                <div class="summary-card">Horas extra <strong><?= escape_html(format_dashboard_minutes($totalExtra)) ?></strong></div>
                <div class="summary-card">Trabajadas <strong><?= escape_html(format_dashboard_minutes($totalWorked)) ?></strong></div>
                <div class="summary-card">Previstas <strong><?= escape_html(format_dashboard_minutes($totalExpected)) ?></strong></div>
                <div class="summary-card">Balance neto <strong><?= escape_html(format_dashboard_minutes($totalBalance)) ?></strong></div>
            </div>

            <div class="dash-note">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                <small>
                    Horas extra = suma de lo que cada día superó la jornada prevista (incluye lo trabajado en días no laborables).
                    Balance neto = trabajado − previsto, descontando también los días sin fichaje.
                    Las ausencias aprobadas no cuentan como horas previstas.
                    <?php if ($incompleteDays > 0): ?>
                        <strong><?= $incompleteDays ?> día(s) incompleto(s) no se calcularon: corregilos desde Asistencias.</strong>
                    <?php endif; ?>
                </small>
            </div>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr><th>Fecha</th><th>Entrada</th><th>Salida</th><th>Trabajado</th><th>Previsto</th><th>Diferencia</th><th>Extra</th><th>Nota</th><th>Acción</th></tr>
                    </thead>
                    <tbody>
                        <?php if ($rows === []): ?>
                            <tr><td colspan="9">No hay fichajes ni días laborables en este período.</td></tr>
                        <?php else: ?>
                            <?php foreach ($rows as $row): ?>
                                <tr>
                                    <td><?= escape_html($weekdayNames[(int) $row['date']->format('N')] . ' ' . $row['date']->format('d/m/Y')) ?></td>
                                    <td><?= escape_html(format_dashboard_time($row['entry'])) ?></td>
                                    <td><?= escape_html(format_dashboard_time($row['exit'])) ?></td>
                                    <td><?= $row['worked'] === null ? '—' : escape_html(format_dashboard_minutes($row['worked'])) ?></td>
                                    <td><?= escape_html(format_dashboard_minutes($row['expected'])) ?></td>
                                    <td><?= $row['balance'] === null ? '—' : escape_html(format_dashboard_minutes($row['balance'])) ?></td>
                                    <td><?= $row['extra'] > 0 ? '<strong>' . escape_html(format_dashboard_minutes($row['extra'])) . '</strong>' : '—' ?></td>
                                    <td><?= escape_html($row['note']) ?></td>
                                    <td>
                                        <a class="button-link secondary action-link" href="attendance_edit.php?employee_id=<?= (int) $employee['id'] ?>&amp;date=<?= escape_html($row['date']->format('Y-m-d')) ?>">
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
        <?php endif; ?>
    </main>
</body>
</html>
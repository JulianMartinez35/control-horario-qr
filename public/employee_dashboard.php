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
            $expected = $isWorkDay && !$isAbsent ? $schedule['expected'] : 0;

            if ($attendance === null && $expected === 0) {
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
                if (!$isWorkDay) {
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
    <link rel="stylesheet" href="assets/app.css">
    <title>Horas extra por empleado | Sistema de Control Horario QR</title>
</head>
<body>
    <main>
        <p><a href="index.php">Volver al inicio</a></p>
        <h1>Horas extra por empleado</h1>
        <p class="page-subtitle">Elegí un empleado y el período para ver sus horas trabajadas y extra.</p>

        <?php if ($error !== null): ?>
            <p role="alert"><?= escape_html($error) ?></p>
        <?php endif; ?>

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
            <form class="date-filter" method="get" action="employee_dashboard.php">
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

        <?php if ($employee !== null && $from !== null && $to !== null && $error === null): ?>
            <h2 class="section-title">
                <?= escape_html($employee['full_name']) ?> · <?= escape_html($from->format('d/m/Y')) ?> al <?= escape_html($to->format('d/m/Y')) ?>
            </h2>
            <p class="page-subtitle"><?= escape_html($periodLabel) ?></p>

            <div class="summary-grid" aria-label="Resumen del período">
                <div class="summary-card">Horas extra <strong><?= escape_html(format_dashboard_minutes($totalExtra)) ?></strong></div>
                <div class="summary-card">Trabajadas <strong><?= escape_html(format_dashboard_minutes($totalWorked)) ?></strong></div>
                <div class="summary-card">Previstas <strong><?= escape_html(format_dashboard_minutes($totalExpected)) ?></strong></div>
                <div class="summary-card">Balance neto <strong><?= escape_html(format_dashboard_minutes($totalBalance)) ?></strong></div>
            </div>
            <p><small>
                Horas extra = suma de lo que cada día superó la jornada prevista (incluye lo trabajado en días no laborables).
                Balance neto = trabajado − previsto, descontando también los días sin fichaje.
                Las ausencias aprobadas no cuentan como horas previstas.
                <?php if ($incompleteDays > 0): ?>
                    <strong><?= $incompleteDays ?> día(s) incompleto(s) no se calcularon: corregilos desde Asistencias.</strong>
                <?php endif; ?>
            </small></p>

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
                                    <td><a class="button-link secondary action-link" href="attendance_edit.php?employee_id=<?= (int) $employee['id'] ?>&amp;date=<?= escape_html($row['date']->format('Y-m-d')) ?>">Editar</a></td>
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

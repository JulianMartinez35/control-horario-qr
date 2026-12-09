<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/auth.php';

start_app_session();
$user = current_user();

if ($user === null) {
    header('Location: login.php?next=clock.php');
    exit;
}

if ($user['role'] !== 'employee') {
    http_response_code(403);
    exit('El fichaje está disponible para cuentas de empleados.');
}

$timezone = new DateTimeZone(app_env('APP_TIMEZONE', 'America/Argentina/Buenos_Aires'));
$now = new DateTimeImmutable('now', $timezone);
$workDate = $now->format('Y-m-d');
$error = null;
$success = null;
$siteLatitude = -34.62338684489083;
$siteLongitude = -58.47781966586684;
$allowedRadiusMeters = 50.0;
$maximumAccuracyMeters = 50.0;

function distance_between_coordinates_meters(float $latitude1, float $longitude1, float $latitude2, float $longitude2): float
{
    $earthRadiusMeters = 6371000.0;
    $latitudeDifference = deg2rad($latitude2 - $latitude1);
    $longitudeDifference = deg2rad($longitude2 - $longitude1);
    $a = sin($latitudeDifference / 2) ** 2
        + cos(deg2rad($latitude1)) * cos(deg2rad($latitude2)) * sin($longitudeDifference / 2) ** 2;

    return 2 * $earthRadiusMeters * atan2(sqrt($a), sqrt(max(0.0, 1 - $a)));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');

    $requestHost = (string) ($_SERVER['HTTP_HOST'] ?? '');
    $requestHostname = strtolower((string) (parse_url('http://' . $requestHost, PHP_URL_HOST) ?? ''));
    $isSecureRequest = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443
        || in_array($requestHostname, ['localhost', '127.0.0.1', '::1'], true);

    if (!$isSecureRequest) {
        $error = 'Para proteger la ubicación, abrí el sistema con una conexión segura (HTTPS).';
    } elseif (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        $error = 'El formulario venció. Actualizá la página e intentá de nuevo.';
    } elseif (!in_array($action, ['entry', 'exit'], true)) {
        $error = 'La acción de fichaje no es válida.';
    } else {
        $latitudeValue = $_POST['latitude'] ?? null;
        $longitudeValue = $_POST['longitude'] ?? null;
        $accuracyValue = $_POST['accuracy'] ?? null;

        if (!is_scalar($latitudeValue) || !is_scalar($longitudeValue) || !is_scalar($accuracyValue)
            || !is_numeric((string) $latitudeValue) || !is_numeric((string) $longitudeValue) || !is_numeric((string) $accuracyValue)) {
            $error = 'Para fichar, habilitá la ubicación del dispositivo e intentá nuevamente.';
        } else {
            $latitude = (float) $latitudeValue;
            $longitude = (float) $longitudeValue;
            $accuracy = (float) $accuracyValue;

            if (!is_finite($latitude) || !is_finite($longitude) || !is_finite($accuracy)
                || $latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180 || $accuracy < 0) {
                $error = 'No se pudo validar la ubicación del dispositivo. Activá el GPS e intentá nuevamente.';
            } elseif ($accuracy > $maximumAccuracyMeters) {
                $error = 'La ubicación no tiene precisión suficiente (±' . (int) round($accuracy) . ' m). Activá el GPS e intentá nuevamente.';
            } else {
                $distance = distance_between_coordinates_meters($latitude, $longitude, $siteLatitude, $siteLongitude);
                if ($distance > $allowedRadiusMeters) {
                    $error = sprintf('Estás a aproximadamente %d m del lugar de trabajo. El fichaje está permitido dentro de %d m.', (int) round($distance), (int) $allowedRadiusMeters);
                }
            }
        }

        if ($error === null) {
            $now = new DateTimeImmutable('now', $timezone);
            $occurredAt = $now->format('Y-m-d H:i:s');
            $workDate = $now->format('Y-m-d');
            $pdo = null;

            try {
                $pdo = database_connection();
                $pdo->beginTransaction();

                // Serializa los fichajes simultáneos del mismo empleado.
                $employeeLock = $pdo->prepare('SELECT id FROM employees WHERE id = :id AND active = 1 FOR UPDATE');
                $employeeLock->execute(['id' => $user['id']]);

                if ($employeeLock->fetch() === false) {
                    throw new DomainException('La cuenta de empleado está inactiva.');
                }

                $dayQuery = $pdo->prepare(
                    'SELECT id, entry_at, exit_at FROM attendance_days
                     WHERE employee_id = :employee_id AND work_date = :work_date
                     FOR UPDATE'
                );
                $dayQuery->execute(['employee_id' => $user['id'], 'work_date' => $workDate]);
                $day = $dayQuery->fetch();

                if ($action === 'entry') {
                    if ($day !== false && ($day['entry_at'] !== null || $day['exit_at'] !== null)) {
                        throw new DomainException('Ya hay un fichaje registrado para hoy.');
                    }

                    $event = $pdo->prepare(
                        'INSERT INTO attendance_events (employee_id, occurred_at, event_type, source)
                         VALUES (:employee_id, :occurred_at, \'entry\', \'qr\')'
                    );
                    $event->execute(['employee_id' => $user['id'], 'occurred_at' => $occurredAt]);

                    if ($day === false) {
                        $createDay = $pdo->prepare(
                            'INSERT INTO attendance_days (employee_id, work_date, entry_at)
                             VALUES (:employee_id, :work_date, :entry_at)'
                        );
                        $createDay->execute([
                            'employee_id' => $user['id'],
                            'work_date' => $workDate,
                            'entry_at' => $occurredAt,
                        ]);
                    } else {
                        $updateDay = $pdo->prepare('UPDATE attendance_days SET entry_at = :entry_at WHERE id = :id');
                        $updateDay->execute(['entry_at' => $occurredAt, 'id' => $day['id']]);
                    }

                    $success = 'Entrada registrada a las ' . $now->format('H:i') . '.';
                } else {
                    if ($day === false || $day['entry_at'] === null) {
                        throw new DomainException('Primero tenés que registrar la entrada de hoy.');
                    }
                    if ($day['exit_at'] !== null) {
                        throw new DomainException('La salida de hoy ya está registrada.');
                    }

                    $entryAt = new DateTimeImmutable($day['entry_at'], $timezone);
                    $workedMinutes = max(0, intdiv($now->getTimestamp() - $entryAt->getTimestamp(), 60));

                    $event = $pdo->prepare(
                        'INSERT INTO attendance_events (employee_id, occurred_at, event_type, source)
                         VALUES (:employee_id, :occurred_at, \'exit\', \'qr\')'
                    );
                    $event->execute(['employee_id' => $user['id'], 'occurred_at' => $occurredAt]);

                    $updateDay = $pdo->prepare(
                        'UPDATE attendance_days
                         SET exit_at = :exit_at, worked_minutes = :worked_minutes
                         WHERE id = :id'
                    );
                    $updateDay->execute([
                        'exit_at' => $occurredAt,
                        'worked_minutes' => $workedMinutes,
                        'id' => $day['id'],
                    ]);

                    $hours = intdiv($workedMinutes, 60);
                    $minutes = $workedMinutes % 60;
                    $success = sprintf('Salida registrada a las %s. Tiempo entre entrada y salida: %d h %02d min.', $now->format('H:i'), $hours, $minutes);
                }

                $pdo->commit();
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
                $error = 'No se pudo guardar el fichaje. Intentá nuevamente.';
            }
        }
    }
}

try {
    $pdo = database_connection();
    $dayQuery = $pdo->prepare(
        'SELECT entry_at, exit_at, worked_minutes FROM attendance_days
         WHERE employee_id = :employee_id AND work_date = :work_date'
    );
    $dayQuery->execute(['employee_id' => $user['id'], 'work_date' => $workDate]);
    $day = $dayQuery->fetch() ?: null;
} catch (Throwable $exception) {
    error_log($exception->getMessage());
    $day = null;
    $error = $error ?? 'No se pudo cargar el fichaje. Revisá la conexión con la base de datos.';
}

function escape_clock_value(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$hasEntry = $day !== null && $day['entry_at'] !== null;
$hasExit = $day !== null && $day['exit_at'] !== null;
$entryLabel = $hasEntry ? (new DateTimeImmutable($day['entry_at'], $timezone))->format('H:i') : 'Sin registrar';
$exitLabel = $hasExit ? (new DateTimeImmutable($day['exit_at'], $timezone))->format('H:i') : 'Sin registrar';
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="assets/app.css?v=2">
    <title>Mi fichaje | Sistema de Control Horario QR</title>
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap');

        body.clock-page {
            margin: 0;
            min-height: 100dvh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: clamp(14px, 3vw, 32px) clamp(10px, 2.5vw, 20px);
            font-family: "Inter", system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif;
            color: #15201a;
            background:
                radial-gradient(circle at 12% 0%, rgba(45, 82, 61, 0.09) 0%, transparent 45%),
                radial-gradient(circle at 90% 10%, rgba(110, 140, 102, 0.08) 0%, transparent 40%),
                linear-gradient(180deg, #f3f6f3 0%, #eaf0ea 100%);
        }

        main.clock-shell {
            width: min(100%, 540px);
            margin: 0 auto;
            padding: clamp(22px, 3.8vw, 34px) clamp(18px, 3.8vw, 34px);
            background: #ffffff;
            border: 1px solid #dde5dd;
            border-radius: 22px;
            box-shadow:
                0 1px 2px rgba(18, 32, 24, 0.04),
                0 18px 42px -12px rgba(21, 38, 28, 0.11);
            animation: clockFadeIn 0.35s cubic-bezier(0.22, 1, 0.36, 1) both;
        }

        main.clock-shell::before {
            content: none !important;
            display: none !important;
        }

        @keyframes clockFadeIn {
            from { opacity: 0; transform: translateY(8px); }
            to { opacity: 1; transform: translateY(0); }
        }

        .clock-topbar {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            padding-bottom: 16px;
            margin-bottom: 20px;
            border-bottom: 1px solid #e9efe9;
        }

        .clock-brand {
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

        .clock-brand-icon {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 30px;
            height: 30px;
            border-radius: 9px;
            background: #e9f2eb;
            color: #2d523d;
        }

        .clock-back-link {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 13px;
            border-radius: 999px;
            background: #f5f8f5;
            border: 1px solid #dce5dc;
            color: #3d4d44;
            font-size: 0.83rem;
            font-weight: 600;
            text-decoration: none;
            transition: background-color 0.18s ease, border-color 0.18s ease, color 0.18s ease, transform 0.18s ease;
        }

        .clock-back-link:hover {
            background: #e9f2eb;
            border-color: #c9decb;
            color: #2d523d;
            transform: translateX(-1px);
        }

        .clock-header {
            margin-bottom: 18px;
        }

        .clock-header h1 {
            margin: 0 0 10px;
            font-family: "Plus Jakarta Sans", "Inter", system-ui, sans-serif;
            font-size: clamp(1.55rem, 3.5vw, 1.95rem);
            font-weight: 700;
            letter-spacing: -0.025em;
            line-height: 1.15;
            color: #15201a;
        }

        .clock-meta {
            display: inline-flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 8px;
            padding: 6px 13px;
            border-radius: 999px;
            background: #eef5ef;
            border: 1px solid #d1e2d3;
            color: #264a36;
            font-size: 0.86rem;
            font-weight: 600;
        }

        .clock-gps-note {
            display: flex;
            align-items: flex-start;
            gap: 11px;
            margin: 0 0 18px;
            padding: 13px 15px;
            background: #f7faf7;
            border: 1px solid #dfe7df;
            border-left: 3px solid #2d523d;
            border-radius: 12px;
            font-size: 0.87rem;
            line-height: 1.48;
            color: #48574e;
        }

        .clock-gps-note svg {
            flex: 0 0 auto;
            margin-top: 2px;
            color: #2d523d;
        }

        .clock-alert,
        .clock-success,
        #location-status {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            margin: 0 0 16px;
            padding: 12px 14px;
            border-radius: 11px;
            font-size: 0.9rem;
            font-weight: 500;
            line-height: 1.45;
        }

        .clock-alert {
            color: #9e2a2b;
            background: #fdf2f1;
            border: 1px solid #efc8c5;
        }

        .clock-success {
            color: #225438;
            background: #ecf7ef;
            border: 1px solid #c3dfc8;
        }

        #location-status {
            color: #1c2b22;
            background: #f4f7f4;
            border: 1px solid #cdd8cd;
        }

        #location-status:not([hidden])::before {
            content: "";
            flex: 0 0 9px;
            width: 9px;
            height: 9px;
            margin-top: 5px;
            border-radius: 50%;
            background: #2d523d;
            box-shadow: 0 0 0 4px rgba(45, 82, 61, 0.16);
        }

        [hidden] {
            display: none !important;
        }

        .clock-times {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 12px;
            margin: 0 0 20px;
        }

        .clock-time-card {
            padding: 15px 16px;
            border-radius: 14px;
            background: #f8faf8;
            border: 1px solid #dfe7df;
            transition: border-color 0.2s ease, background-color 0.2s ease;
        }

        .clock-time-card.is-recorded {
            background: #f2f9f4;
            border-color: #c4dec9;
        }

        .clock-time-label {
            display: flex;
            align-items: center;
            gap: 7px;
            margin-bottom: 8px;
            color: #5b6a61;
            font-size: 0.74rem;
            font-weight: 700;
            letter-spacing: 0.06em;
            text-transform: uppercase;
        }

        .clock-time-card.is-recorded .clock-time-label {
            color: #28573c;
        }

        .clock-time-value {
            display: block;
            font-family: "Plus Jakarta Sans", "Inter", system-ui, sans-serif;
            font-size: 1.35rem;
            font-weight: 700;
            color: #15201a;
            font-variant-numeric: tabular-nums;
        }

        .clock-time-card:not(.is-recorded) .clock-time-value {
            font-size: 1rem;
            font-weight: 600;
            color: #6b7870;
        }

        .clock-form {
            margin: 0;
        }

        .clock-submit-btn {
            display: inline-flex;
            width: 100%;
            min-height: 54px;
            align-items: center;
            justify-content: center;
            gap: 10px;
            padding: 14px 20px;
            color: #ffffff;
            font: inherit;
            font-size: 1.02rem;
            font-weight: 650;
            background: linear-gradient(180deg, #356048 0%, #274a37 100%);
            border: 1px solid #274a37;
            border-radius: 13px;
            box-shadow: 0 10px 24px -6px rgba(34, 64, 47, 0.38);
            cursor: pointer;
            transition: transform 0.18s ease, box-shadow 0.18s ease, background 0.18s ease;
        }

        .clock-submit-btn:hover {
            background: linear-gradient(180deg, #2d523d 0%, #1f3d2d 100%);
            border-color: #1f3d2d;
            box-shadow: 0 14px 28px -6px rgba(26, 52, 37, 0.44);
            transform: translateY(-1px);
        }

        .clock-submit-btn:active {
            transform: translateY(0) scale(0.99);
        }

        .clock-submit-btn:disabled {
            opacity: 0.65;
            cursor: wait;
            transform: none;
        }

        .clock-complete {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            margin: 0;
            padding: 15px 16px;
            border-radius: 13px;
            background: #ecf7ef;
            border: 1px solid #c3dfc8;
            color: #225438;
            font-weight: 650;
            font-size: 0.95rem;
            text-align: center;
        }

        @media (max-width: 480px) {
            main.clock-shell {
                padding: 20px 15px;
                border-radius: 16px;
            }
            .clock-times {
                grid-template-columns: 1fr;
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
<body class="clock-page">
    <main class="clock-shell">
        <header class="clock-topbar">
            <div class="clock-brand">
                <span class="clock-brand-icon" aria-hidden="true">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"><path d="M11 20A7 7 0 0 1 9.8 6.1C15.5 5 17 4.48 19 2c1 2 2 4.18 2 8 0 5.5-4.78 10-10 10Z"/><path d="M2 21c0-3 1.85-5.36 5.08-6C9.5 14.52 12 13 13 12"/></svg>
                </span>
                <span>Black Olive · Asistencia Personal</span>
            </div>
            <a class="clock-back-link" href="index.php">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12 19-7-7 7-7"/><path d="M19 12H5"/></svg>
                <span>Volver al inicio</span>
            </a>
        </header>

        <div class="clock-header">
            <h1>Mi fichaje</h1>
            <div class="clock-meta">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                <span><?= escape_clock_value($user['name']) ?></span>
                <span aria-hidden="true">·</span>
                <span><?= escape_clock_value($now->format('d/m/Y')) ?></span>
            </div>
        </div>

        <?php if ($success !== null): ?>
            <p class="clock-success" role="status"><?= escape_clock_value($success) ?></p>
        <?php endif; ?>
        <?php if ($error !== null): ?>
            <p class="clock-alert" role="alert"><?= escape_clock_value($error) ?></p>
        <?php endif; ?>

        <p class="clock-gps-note">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg>
            <span>Para registrar la entrada o salida, el dispositivo debe estar dentro de los 50 metros del lugar de trabajo y tener el GPS activado. La ubicación se solicita solo al fichar y no se guarda en el registro de asistencia.</span>
        </p>

        <p id="location-status" role="status" aria-live="polite" hidden></p>

        <div class="clock-times" aria-label="Horarios registrados hoy">
            <div class="clock-time-card <?= $hasEntry ? 'is-recorded' : '' ?>">
                <span class="clock-time-label">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><polyline points="10 17 15 12 10 7"/><line x1="15" y1="12" x2="3" y2="12"/></svg>
                    <span>Entrada</span>
                </span>
                <strong class="clock-time-value"><?= escape_clock_value($entryLabel) ?></strong>
            </div>

            <div class="clock-time-card <?= $hasExit ? 'is-recorded' : '' ?>">
                <span class="clock-time-label">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
                    <span>Salida</span>
                </span>
                <strong class="clock-time-value"><?= escape_clock_value($exitLabel) ?></strong>
            </div>
        </div>

        <?php if ($day === null || $day['entry_at'] === null): ?>
            <form class="clock-form" method="post" action="clock.php">
                <input type="hidden" name="csrf_token" value="<?= escape_clock_value(csrf_token()) ?>">
                <input type="hidden" name="action" value="entry">
                <input type="hidden" name="latitude" value="">
                <input type="hidden" name="longitude" value="">
                <input type="hidden" name="accuracy" value="">
                <button class="clock-submit-btn" type="submit">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><polyline points="10 17 15 12 10 7"/><line x1="15" y1="12" x2="3" y2="12"/></svg>
                    <span>Registrar entrada</span>
                </button>
            </form>
        <?php elseif ($day['exit_at'] === null): ?>
            <form class="clock-form" method="post" action="clock.php">
                <input type="hidden" name="csrf_token" value="<?= escape_clock_value(csrf_token()) ?>">
                <input type="hidden" name="action" value="exit">
                <input type="hidden" name="latitude" value="">
                <input type="hidden" name="longitude" value="">
                <input type="hidden" name="accuracy" value="">
                <button class="clock-submit-btn" type="submit">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
                    <span>Registrar salida</span>
                </button>
            </form>
        <?php else: ?>
            <p class="clock-complete">
                <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
                <span>La jornada de hoy ya está completa.</span>
            </p>
        <?php endif; ?>
    </main>
    <script>
        (() => {
            const status = document.getElementById('location-status');

            document.querySelectorAll('form[action="clock.php"]').forEach((form) => {
                form.addEventListener('submit', (event) => {
                    if (form.dataset.locationReady === 'true') return;
                    event.preventDefault();

                    if (!window.isSecureContext || !('geolocation' in navigator)) {
                        status.hidden = false;
                        status.textContent = 'La ubicación requiere abrir el sistema con una conexión segura (HTTPS).';
                        return;
                    }

                    const button = form.querySelector('button[type="submit"]');
                    button.disabled = true;
                    status.hidden = false;
                    status.textContent = 'Obteniendo ubicación para validar el fichaje…';

                    navigator.geolocation.getCurrentPosition((position) => {
                        if (position.coords.accuracy > 50) {
                            button.disabled = false;
                            status.textContent = `La precisión del GPS es de ±${Math.round(position.coords.accuracy)} m. Activá la ubicación precisa e intentá nuevamente.`;
                            return;
                        }

                        form.elements.latitude.value = String(position.coords.latitude);
                        form.elements.longitude.value = String(position.coords.longitude);
                        form.elements.accuracy.value = String(position.coords.accuracy);
                        form.dataset.locationReady = 'true';
                        form.submit();
                    }, (error) => {
                        button.disabled = false;
                        status.textContent = error.code === error.PERMISSION_DENIED
                            ? 'No se otorgó permiso para usar la ubicación. Habilitala en el navegador para poder fichar.'
                            : 'No se pudo obtener la ubicación. Revisá que el GPS esté activado e intentá nuevamente.';
                    }, { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 });
                });
            });
        })();
    </script>
</body>
</html>
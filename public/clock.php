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
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="assets/app.css">
    <title>Mi fichaje | Sistema de Control Horario QR</title>
</head>
<body>
    <main>
        <p><a href="index.php">Volver al inicio</a></p>
        <h1>Mi fichaje</h1>
        <p><?= escape_clock_value($user['name']) ?> · <?= escape_clock_value($now->format('d/m/Y')) ?></p>

        <?php if ($success !== null): ?>
            <p role="status"><?= escape_clock_value($success) ?></p>
        <?php endif; ?>
        <?php if ($error !== null): ?>
            <p role="alert"><?= escape_clock_value($error) ?></p>
        <?php endif; ?>

        <p>Para registrar la entrada o salida, el dispositivo debe estar dentro de los 50 metros del lugar de trabajo y tener el GPS activado. La ubicación se solicita solo al fichar y no se guarda en el registro de asistencia.</p>
        <p id="location-status" role="status" aria-live="polite" hidden></p>

        <p>Entrada: <?= $day !== null && $day['entry_at'] !== null ? escape_clock_value((new DateTimeImmutable($day['entry_at'], $timezone))->format('H:i')) : 'Sin registrar' ?></p>
        <p>Salida: <?= $day !== null && $day['exit_at'] !== null ? escape_clock_value((new DateTimeImmutable($day['exit_at'], $timezone))->format('H:i')) : 'Sin registrar' ?></p>

        <?php if ($day === null || $day['entry_at'] === null): ?>
            <form method="post" action="clock.php">
                <input type="hidden" name="csrf_token" value="<?= escape_clock_value(csrf_token()) ?>">
                <input type="hidden" name="action" value="entry">
                <input type="hidden" name="latitude" value="">
                <input type="hidden" name="longitude" value="">
                <input type="hidden" name="accuracy" value="">
                <button type="submit">Registrar entrada</button>
            </form>
        <?php elseif ($day['exit_at'] === null): ?>
            <form method="post" action="clock.php">
                <input type="hidden" name="csrf_token" value="<?= escape_clock_value(csrf_token()) ?>">
                <input type="hidden" name="action" value="exit">
                <input type="hidden" name="latitude" value="">
                <input type="hidden" name="longitude" value="">
                <input type="hidden" name="accuracy" value="">
                <button type="submit">Registrar salida</button>
            </form>
        <?php else: ?>
            <p>La jornada de hoy ya está completa.</p>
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

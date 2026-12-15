<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';

/*
 * Vacaciones aprobadas del sistema de gestión de vacaciones.
 *
 * El sistema de vacaciones expone un JSON de solo lectura (api_fichaje.php). Acá se
 * guarda una copia local en `employee_vacations`, igual que se hace con los feriados:
 * las pantallas siempre leen de la base local, así que si el otro sistema o el hosting
 * fallan, todo sigue funcionando con lo último que se sincronizó.
 *
 * Los empleados se relacionan por LEGAJO (employees.legajo = employee_vacations.legajo).
 *
 * Config en .env:
 *   VACATIONS_API_URL=https://tu-sitio-de-vacaciones/api_fichaje.php
 *   VACATIONS_API_TOKEN=la-misma-clave-que-en-config.local.php-de-vacaciones
 *
 * Plan B (si el hosting bloquea las consultas automáticas): descargar el JSON desde el
 * navegador y subirlo en vacations_sync.php. Usa exactamente la misma importación.
 */

const VACATIONS_REFRESH_MINUTES = 15;   // cada cuánto se vuelve a consultar
const VACATIONS_RETRY_MINUTES = 5;      // espera mínima entre intentos fallidos
const VACATIONS_HTTP_TIMEOUT = 5;       // segundos
const VACATIONS_MAX_REQUESTS = 5000;    // tope de seguridad por importación

function vacations_api_configured(): bool
{
    $url = trim((string) app_env('VACATIONS_API_URL', ''));
    $token = trim((string) app_env('VACATIONS_API_TOKEN', ''));

    return $url !== '' && $token !== '' && !str_starts_with($url, 'COMPLETAR') && !str_starts_with($token, 'COMPLETAR');
}

function vacations_valid_date(mixed $value): bool
{
    if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
        return false;
    }
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

    return $parsed !== false && $parsed->format('Y-m-d') === $value;
}

/**
 * Descarga el JSON del sistema de vacaciones.
 *
 * @return array{body: ?string, error: ?string}
 */
function vacations_http_get(string $url, string $token): array
{
    $separator = str_contains($url, '?') ? '&' : '?';
    $fullUrl = $url . $separator . 'token=' . rawurlencode($token);

    if (function_exists('curl_init')) {
        $curl = curl_init($fullUrl);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => VACATIONS_HTTP_TIMEOUT,
            CURLOPT_TIMEOUT => VACATIONS_HTTP_TIMEOUT,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'X-Api-Token: ' . $token],
        ]);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $curlError = curl_error($curl);
        curl_close($curl);

        if (!is_string($body)) {
            return ['body' => null, 'error' => 'No se pudo conectar con el sistema de vacaciones' . ($curlError !== '' ? ' (' . $curlError . ')' : '') . '.'];
        }
        if ($status !== 200) {
            return ['body' => $body, 'error' => 'El sistema de vacaciones respondió con el código HTTP ' . $status . '.'];
        }

        return ['body' => $body, 'error' => null];
    }

    if (ini_get('allow_url_fopen')) {
        $context = stream_context_create(['http' => [
            'timeout' => VACATIONS_HTTP_TIMEOUT,
            'header' => "Accept: application/json\r\nX-Api-Token: " . $token . "\r\n",
            'ignore_errors' => true,
        ]]);
        $body = @file_get_contents($fullUrl, false, $context);

        return is_string($body)
            ? ['body' => $body, 'error' => null]
            : ['body' => null, 'error' => 'No se pudo conectar con el sistema de vacaciones.'];
    }

    return ['body' => null, 'error' => 'Este hosting no permite consultas HTTP salientes (ni cURL ni allow_url_fopen).'];
}

/**
 * Reemplaza TODA la copia local por la lista recibida (así también se reflejan las
 * vacaciones anuladas). Devuelve la cantidad de vacaciones guardadas.
 *
 * @param array<int, mixed> $requests  cada ítem: id, legajo, start, end
 * @throws DomainException si el contenido no es válido (no se modifica nada)
 */
function vacations_import(PDO $pdo, array $requests): int
{
    if (count($requests) > VACATIONS_MAX_REQUESTS) {
        throw new DomainException('El archivo trae demasiadas vacaciones (máximo ' . VACATIONS_MAX_REQUESTS . ').');
    }

    $clean = [];
    foreach ($requests as $index => $item) {
        $position = '#' . ($index + 1);
        if (!is_array($item)) {
            throw new DomainException('La vacación ' . $position . ' no tiene el formato esperado.');
        }
        $id = filter_var($item['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $legajo = trim((string) ($item['legajo'] ?? ''));
        $start = $item['start'] ?? null;
        $end = $item['end'] ?? null;

        if ($id === false || $id === null || $legajo === '' || strlen($legajo) > 20
            || !vacations_valid_date($start) || !vacations_valid_date($end) || $end < $start) {
            throw new DomainException('La vacación ' . $position . ' tiene datos inválidos (id, legajo o fechas).');
        }
        $clean[(int) $id] = ['legajo' => $legajo, 'start' => $start, 'end' => $end];
    }

    $now = date('Y-m-d H:i:s');
    $pdo->beginTransaction();
    try {
        $pdo->exec('DELETE FROM employee_vacations');
        $insert = $pdo->prepare(
            'INSERT INTO employee_vacations (request_id, legajo, start_date, end_date, synced_at)
             VALUES (:id, :legajo, :start_date, :end_date, :synced_at)'
        );
        foreach ($clean as $id => $row) {
            $insert->execute([
                'id' => $id,
                'legajo' => $row['legajo'],
                'start_date' => $row['start'],
                'end_date' => $row['end'],
                'synced_at' => $now,
            ]);
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }

    return count($clean);
}

function vacations_save_state(PDO $pdo, ?string $syncedAt, ?int $count, ?string $error): void
{
    $now = date('Y-m-d H:i:s');
    $pdo->prepare(
        'INSERT INTO vacation_sync (id, synced_at, attempted_at, last_count, last_error)
         VALUES (1, :synced_at, :attempted_at, :last_count, :last_error)
         ON DUPLICATE KEY UPDATE
            synced_at = COALESCE(VALUES(synced_at), synced_at),
            attempted_at = VALUES(attempted_at),
            last_count = COALESCE(VALUES(last_count), last_count),
            last_error = VALUES(last_error)'
    )->execute([
        'synced_at' => $syncedAt,
        'attempted_at' => $now,
        'last_count' => $count,
        'last_error' => $error === null ? null : vacations_cut($error, 255),
    ]);
}

function vacations_cut(string $value, int $length): string
{
    return function_exists('mb_substr') ? mb_substr($value, 0, $length) : substr($value, 0, $length);
}

/** @return array<string, mixed>|null */
function vacations_state(PDO $pdo): ?array
{
    $row = $pdo->query('SELECT synced_at, attempted_at, last_count, last_error FROM vacation_sync WHERE id = 1')->fetch();

    return $row === false ? null : $row;
}

/**
 * Consulta el sistema de vacaciones y actualiza la copia local.
 * Devuelve null si salió bien (o si no hacía falta consultar) y un mensaje si falló.
 *
 * @param bool $force  true = ignorar los tiempos de espera (botón "Sincronizar ahora")
 */
function vacations_sync(PDO $pdo, bool $force = false): ?string
{
    if (!vacations_api_configured()) {
        return $force ? 'Falta configurar VACATIONS_API_URL y VACATIONS_API_TOKEN en el archivo .env.' : null;
    }

    if (!$force) {
        $state = vacations_state($pdo);
        if ($state !== null) {
            $syncedAt = $state['synced_at'] === null ? null : strtotime((string) $state['synced_at']);
            $attemptedAt = $state['attempted_at'] === null ? null : strtotime((string) $state['attempted_at']);
            if ($syncedAt !== null && $syncedAt > time() - VACATIONS_REFRESH_MINUTES * 60) {
                return null; // copia vigente
            }
            if ($attemptedAt !== null && $attemptedAt > time() - VACATIONS_RETRY_MINUTES * 60) {
                return null; // se intentó hace poco; no frenar cada pantalla esperando
            }
        }
    }

    $response = vacations_http_get(trim((string) app_env('VACATIONS_API_URL')), trim((string) app_env('VACATIONS_API_TOKEN')));
    if ($response['error'] !== null || $response['body'] === null) {
        $message = $response['error'] ?? 'Sin respuesta del sistema de vacaciones.';
        vacations_save_state($pdo, null, null, $message);

        return $message;
    }

    $decoded = json_decode($response['body'], true);
    if (!is_array($decoded) || ($decoded['ok'] ?? false) !== true || !isset($decoded['requests']) || !is_array($decoded['requests'])) {
        // Típico de InfinityFree: devuelve una página HTML de verificación en vez del JSON.
        $looksHtml = stripos(ltrim($response['body']), '<') === 0;
        $message = $looksHtml
            ? 'El sistema de vacaciones devolvió una página web en lugar de datos (posible protección anti-robots del hosting). Usá la importación manual.'
            : 'La respuesta del sistema de vacaciones no tiene el formato esperado.';
        vacations_save_state($pdo, null, null, $message);

        return $message;
    }

    try {
        $count = vacations_import($pdo, array_values($decoded['requests']));
    } catch (DomainException $exception) {
        vacations_save_state($pdo, null, null, $exception->getMessage());

        return $exception->getMessage();
    }

    vacations_save_state($pdo, date('Y-m-d H:i:s'), $count, null);

    return null;
}

/**
 * Días de vacaciones aprobadas entre dos fechas (Y-m-d, inclusive), por empleado:
 * [employee_id => [fecha => true]]. Solo incluye empleados que tienen legajo.
 * Nunca lanza excepciones: si algo falla devuelve [] y el sistema se comporta
 * como antes de tener vacaciones.
 *
 * @return array<int, array<string, true>>
 */
function vacations_for_range(string $from, string $to): array
{
    try {
        $pdo = database_connection();

        try {
            vacations_sync($pdo);
        } catch (Throwable $exception) {
            error_log($exception->getMessage());
        }

        $statement = $pdo->prepare(
            'SELECT e.id AS employee_id, v.start_date, v.end_date
             FROM employee_vacations v
             INNER JOIN employees e ON e.legajo = v.legajo
             WHERE v.start_date <= :range_to AND v.end_date >= :range_from'
        );
        $statement->execute(['range_from' => $from, 'range_to' => $to]);

        $result = [];
        foreach ($statement->fetchAll() as $row) {
            $day = new DateTimeImmutable(max((string) $row['start_date'], $from));
            $last = new DateTimeImmutable(min((string) $row['end_date'], $to));
            while ($day <= $last) {
                $result[(int) $row['employee_id']][$day->format('Y-m-d')] = true;
                $day = $day->modify('+1 day');
            }
        }

        return $result;
    } catch (Throwable $exception) {
        error_log($exception->getMessage());

        return [];
    }
}

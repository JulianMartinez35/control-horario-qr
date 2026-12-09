<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';

/*
 * Feriados nacionales de Argentina.
 *
 * Se consultan a la API abierta ArgentinaDatos y se guardan en la tabla `holidays`
 * (caché). Las pantallas siempre leen de la base, así que si la API o el hosting
 * fallan el sistema sigue funcionando con lo ya guardado.
 *
 * Config opcional en .env:
 *   HOLIDAYS_INCLUDE_BRIDGES=1   -> también cuenta los "días no laborables con fines turísticos"
 *                                   (por defecto 0: solo feriados nacionales).
 *   HOLIDAYS_API_URL=...         -> otra API con el mismo formato (por defecto ArgentinaDatos).
 */

const HOLIDAYS_REFRESH_DAYS = 30;      // cada cuánto se vuelve a consultar un año ya guardado
const HOLIDAYS_RETRY_MINUTES = 60;     // espera mínima entre intentos fallidos
const HOLIDAYS_HTTP_TIMEOUT = 4;       // segundos

function holidays_api_url(int $year): string
{
    $base = app_env('HOLIDAYS_API_URL', 'https://api.argentinadatos.com/v1/feriados');

    return rtrim((string) $base, '/') . '/' . $year;
}

function holidays_included_types(): array
{
    $types = ['inamovible', 'trasladable', 'nolaborable', 'manual'];
    if (app_env('HOLIDAYS_INCLUDE_BRIDGES', '0') === '1') {
        $types[] = 'puente';
    }

    return $types;
}

function holidays_cut(string $value, int $length): string
{
    // mbstring no está en todos los hostings gratuitos.
    return function_exists('mb_substr') ? mb_substr($value, 0, $length) : (preg_match('/^.{0,' . $length . '}/su', $value, $m) === 1 ? $m[0] : substr($value, 0, $length));
}

function holidays_http_get(string $url): ?string
{
    if (function_exists('curl_init')) {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => HOLIDAYS_HTTP_TIMEOUT,
            CURLOPT_TIMEOUT => HOLIDAYS_HTTP_TIMEOUT,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        return is_string($body) && $status === 200 ? $body : null;
    }

    if (ini_get('allow_url_fopen')) {
        $context = stream_context_create(['http' => ['timeout' => HOLIDAYS_HTTP_TIMEOUT, 'header' => "Accept: application/json\r\n"]]);
        $body = @file_get_contents($url, false, $context);

        return is_string($body) ? $body : null;
    }

    return null;
}

/** @return array<int, array{date:string,name:string,type:string}>|null  null = la API no respondió bien */
function holidays_fetch_year(int $year): ?array
{
    $body = holidays_http_get(holidays_api_url($year));
    if ($body === null) {
        return null;
    }

    $decoded = json_decode($body, true);
    if (!is_array($decoded)) {
        return null;
    }

    $items = [];
    foreach ($decoded as $row) {
        if (!is_array($row) || !isset($row['fecha'], $row['nombre'])) {
            continue;
        }
        $date = (string) $row['fecha'];
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1 || substr($date, 0, 4) !== (string) $year) {
            continue;
        }
        $items[] = [
            'date' => $date,
            'name' => holidays_cut(trim((string) $row['nombre']), 150),
            'type' => holidays_cut(strtolower(trim((string) ($row['tipo'] ?? 'inamovible'))), 20),
        ];
    }

    // Una respuesta vacía no se guarda: es más probable que sea un error que un año sin feriados.
    return $items === [] ? null : $items;
}

function holidays_sync_year(PDO $pdo, int $year): void
{
    $now = date('Y-m-d H:i:s');

    $state = $pdo->prepare('SELECT synced_at, attempted_at FROM holiday_sync WHERE year_number = :year');
    $state->execute(['year' => $year]);
    $row = $state->fetch();

    if ($row !== false) {
        $syncedAt = $row['synced_at'] === null ? null : strtotime((string) $row['synced_at']);
        $attemptedAt = $row['attempted_at'] === null ? null : strtotime((string) $row['attempted_at']);

        if ($syncedAt !== null && $syncedAt > time() - HOLIDAYS_REFRESH_DAYS * 86400) {
            return; // caché vigente
        }
        if ($attemptedAt !== null && $attemptedAt > time() - HOLIDAYS_RETRY_MINUTES * 60) {
            return; // se intentó hace poco; no frenar cada pantalla esperando a la API
        }
    }

    $items = holidays_fetch_year($year);

    $pdo->prepare(
        'INSERT INTO holiday_sync (year_number, attempted_at) VALUES (:year, :now)
         ON DUPLICATE KEY UPDATE attempted_at = :now2'
    )->execute(['year' => $year, 'now' => $now, 'now2' => $now]);

    if ($items === null) {
        return; // se conserva lo que ya había en la base
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM holidays WHERE source = 'api' AND holiday_date BETWEEN :from AND :to")
            ->execute(['from' => $year . '-01-01', 'to' => $year . '-12-31']);

        $insert = $pdo->prepare(
            "INSERT INTO holidays (holiday_date, name, holiday_type, source) VALUES (:date, :name, :type, 'api')
             ON DUPLICATE KEY UPDATE name = VALUES(name), holiday_type = VALUES(holiday_type)"
        );
        foreach ($items as $item) {
            $insert->execute(['date' => $item['date'], 'name' => $item['name'], 'type' => $item['type']]);
        }

        $pdo->prepare('UPDATE holiday_sync SET synced_at = :now WHERE year_number = :year')
            ->execute(['now' => $now, 'year' => $year]);
        $pdo->commit();
    } catch (Throwable $exception) {
        $pdo->rollBack();
        error_log($exception->getMessage());
    }
}

/**
 * Feriados entre dos fechas (Y-m-d, inclusive) como [fecha => nombre].
 * Nunca lanza excepciones: si algo falla devuelve lo que haya (o nada) y el sistema
 * se comporta como antes de tener feriados.
 *
 * @return array<string, string>
 */
function holidays_for_range(string $from, string $to): array
{
    try {
        $pdo = database_connection();
        $firstYear = (int) substr($from, 0, 4);
        $lastYear = (int) substr($to, 0, 4);
        $maxYear = (int) date('Y') + 1;

        for ($year = max(2020, $firstYear); $year <= min($lastYear, $maxYear); $year++) {
            try {
                holidays_sync_year($pdo, $year);
            } catch (Throwable $exception) {
                error_log($exception->getMessage());
            }
        }

        $types = holidays_included_types();
        $placeholders = implode(',', array_fill(0, count($types), '?'));
        $statement = $pdo->prepare(
            "SELECT holiday_date, name FROM holidays
             WHERE holiday_date BETWEEN ? AND ? AND holiday_type IN ($placeholders)
             ORDER BY holiday_date"
        );
        $statement->execute(array_merge([$from, $to], $types));

        $result = [];
        foreach ($statement->fetchAll() as $row) {
            $result[(string) $row['holiday_date']] = (string) $row['name'];
        }

        return $result;
    } catch (Throwable $exception) {
        error_log($exception->getMessage());

        return [];
    }
}

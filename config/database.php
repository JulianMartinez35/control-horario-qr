<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

function database_connection(): PDO
{
    $requiredSettings = ['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'];
    $settings = [];

    foreach ($requiredSettings as $setting) {
        $value = app_env($setting);
        if ($value === null || trim($value) === '' || str_starts_with($value, 'COMPLETAR')) {
            throw new RuntimeException('Falta configurar ' . $setting . ' en el archivo .env.');
        }
        $settings[$setting] = $value;
    }

    $host = $settings['DB_HOST'];
    $port = app_env('DB_PORT', '3306');
    $name = $settings['DB_NAME'];
    $user = $settings['DB_USER'];
    $password = $settings['DB_PASSWORD'];

    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        $host,
        $port,
        $name
    );

    return new PDO($dsn, $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

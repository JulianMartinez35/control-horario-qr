<?php

declare(strict_types=1);

$environmentFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env';

if (is_file($environmentFile) && is_readable($environmentFile)) {
    foreach (file($environmentFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);

        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }

        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = trim($value);

        if ($key !== '') {
            $value = trim($value, "\"'");
            $currentValue = getenv($key);

            if ($currentValue === false || $currentValue === '') {
                $_ENV[$key] = $value;

                if ($currentValue === false && function_exists('putenv')) {
                    @putenv($key . '=' . $value);
                }
            }
        }
    }
}

function app_env(string $key, ?string $default = null): ?string
{
    $value = getenv($key);
    if ($value !== false && $value !== '') {
        return $value;
    }

    if (isset($_ENV[$key]) && is_string($_ENV[$key]) && $_ENV[$key] !== '') {
        return $_ENV[$key];
    }

    return $default;
}

$timezone = app_env('APP_TIMEZONE', 'America/Argentina/Buenos_Aires');
date_default_timezone_set($timezone);

if (app_env('APP_ENV', 'production') === 'production') {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
}

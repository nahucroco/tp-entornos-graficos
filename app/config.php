<?php
declare(strict_types=1);

/**
 * Carga de variables de entorno.
 * En local utiliza .env.local.
 * En Render utiliza .env o las variables del entorno.
 */
$envFile = __DIR__ . '/../.env.local';

if (!file_exists($envFile)) {
    $envFile = __DIR__ . '/../.env';
}

if (file_exists($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

    foreach ($lines as $line) {
        $line = trim($line);

        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }

        if (str_contains($line, '=')) {
            [$key, $value] = explode('=', $line, 2);

            $key = trim($key);
            $value = trim($value, " \t\n\r\0\x0B\"'");

            if (!array_key_exists($key, $_ENV)) {
                putenv("{$key}={$value}");
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
            }
        }
    }
}

/**
 * Definición de constantes de conexión a MySQL.
 * Las credenciales reales de producción deben definirse en .env / .env.local o variables de entorno del servidor.
 */
define('DB_HOST', getenv('DB_HOST') ?: '127.0.0.1');
define('DB_PORT', getenv('DB_PORT') ?: '3306');
define('DB_NAME', getenv('DB_NAME') ?: 'aeroreserva');
define('DB_USER', getenv('DB_USER') ?: 'root');
define('DB_PASS', getenv('DB_PASS') !== false ? getenv('DB_PASS') : '');
define('DB_SSL', filter_var(
    getenv('DB_SSL') !== false ? getenv('DB_SSL') : 'false',
    FILTER_VALIDATE_BOOLEAN
));

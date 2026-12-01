<?php
declare(strict_types=1);

if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(404);
    exit;
}

function connectDatabase(): PDO
{
    static $connection = null;
    if ($connection instanceof PDO) {
        return $connection;
    }

    $credentialsPath = getenv('POS_DB_CREDENTIALS');
    if ($credentialsPath !== false && $credentialsPath !== '') {
        if (!is_file($credentialsPath)) {
            throw new RuntimeException('POS database credentials file is missing.');
        }
        $credentials = require $credentialsPath;
    } else {
        $password = getenv('POS_DB_PASSWORD');
        $credentials = [
            'host' => getenv('POS_DB_HOST') ?: '127.0.0.1',
            'port' => getenv('POS_DB_PORT') ?: '3306',
            'database' => getenv('POS_DB_NAME') ?: 'wonder_db',
            'username' => getenv('POS_DB_USER') ?: 'root',
            'password' => $password === false ? '' : $password,
        ];
    }

    foreach (['host', 'database', 'username', 'password'] as $key) {
        if (!is_array($credentials) || !array_key_exists($key, $credentials) || !is_string($credentials[$key])) {
            throw new RuntimeException('POS database credentials are incomplete.');
        }
    }
    if ($credentials['host'] === '' || $credentials['database'] === '' || $credentials['username'] === '') {
        throw new RuntimeException('POS database credentials are incomplete.');
    }
    $port = $credentials['port'] ?? '3306';
    if (!is_string($port) && !is_int($port)) {
        throw new RuntimeException('POS database port is invalid.');
    }
    if (!ctype_digit((string)$port) || (int)$port < 1 || (int)$port > 65535) {
        throw new RuntimeException('POS database port is invalid.');
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        $credentials['host'],
        (int)$port,
        $credentials['database']
    );
    $connection = new PDO($dsn, $credentials['username'], $credentials['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    return $connection;
}

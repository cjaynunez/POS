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

    $credentialsPath = getenv('POS_DB_CREDENTIALS') ?: 'C:/xampp/pos-data/wonder_db_credentials.php';
    if (!is_file($credentialsPath)) {
        throw new RuntimeException('POS database credentials file is missing.');
    }

    $credentials = require $credentialsPath;
    foreach (['host', 'database', 'username', 'password'] as $key) {
        if (!is_array($credentials) || !isset($credentials[$key]) || !is_string($credentials[$key])) {
            throw new RuntimeException('POS database credentials are incomplete.');
        }
    }

    $dsn = sprintf(
        'mysql:host=%s;dbname=%s;charset=utf8mb4',
        $credentials['host'],
        $credentials['database']
    );
    $connection = new PDO($dsn, $credentials['username'], $credentials['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    return $connection;
}

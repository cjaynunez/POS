<?php
declare(strict_types=1);

require_once __DIR__ . '/dbconnect.php';

final class ApiError extends RuntimeException
{
    public function __construct(public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}

function sendJson(int $status, mixed $payload): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

function startAdminSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_strict_mode', '1');
    session_name('wonder_pos_admin');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    if (!session_start()) {
        throw new RuntimeException('Admin session could not be started.');
    }
}

function requireAdmin(): void
{
    startAdminSession();
    if (($_SESSION['admin_authenticated'] ?? false) !== true) {
        throw new ApiError(401, 'Admin login is required.');
    }
}

function readJson(): mixed
{
    $body = file_get_contents('php://input');
    if ($body === false || strlen($body) < 1 || strlen($body) > 1_000_000) {
        throw new ApiError(400, 'Request body is missing or too large.');
    }

    try {
        return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        throw new ApiError(400, 'Request body must be valid JSON.');
    }
}

function textLength(string $value): int
{
    $length = preg_match_all('/./us', $value);
    if ($length === false) {
        throw new ApiError(400, 'Text fields must contain valid UTF-8.');
    }
    return $length;
}

function validateProducts(mixed $value): array
{
    $categories = ['Burgers', 'Silog', 'Sides', 'Drinks'];
    if (!is_array($value) || !array_is_list($value) || count($value) > 500) {
        throw new ApiError(400, 'Menu must be a list of up to 500 products.');
    }

    $products = [];
    $seenIds = [];
    foreach ($value as $product) {
        if (!is_array($product) || array_is_list($product)) {
            throw new ApiError(400, 'Each product must be an object.');
        }

        $id = $product['id'] ?? null;
        $name = $product['name'] ?? null;
        $category = $product['category'] ?? null;
        $emoji = $product['emoji'] ?? '🍽️';
        $price = $product['price'] ?? null;
        if (
            !is_string($id) || $id === '' || textLength($id) > 100 || in_array($id, $seenIds, true) ||
            !is_string($name) || trim($name) === '' || textLength($name) > 40 ||
            !is_string($category) || !in_array($category, $categories, true) ||
            !is_string($emoji) || textLength($emoji) > 16 ||
            (!is_int($price) && !is_float($price)) || !is_finite((float)$price) ||
            $price <= 0 || $price > 1_000_000
        ) {
            throw new ApiError(400, 'One or more menu items have invalid fields.');
        }

        $seenIds[] = $id;
        $products[] = [
            'id' => $id,
            'name' => trim($name),
            'category' => $category,
            'price' => round((float)$price, 2),
            'emoji' => $emoji !== '' ? $emoji : '🍽️',
        ];
    }

    return $products;
}

function listProducts(PDO $database): array
{
    $rows = $database->query(
        'SELECT id, name, category, price, emoji FROM products ORDER BY sort_order, id'
    )->fetchAll();

    return array_map(static function (array $row): array {
        $row['price'] = (float)$row['price'];
        return $row;
    }, $rows);
}

function getDailySalesTotal(PDO $database): array
{
    $timezone = new DateTimeZone('Asia/Manila');
    $today = new DateTimeImmutable('today', $timezone);
    $tomorrow = $today->modify('+1 day');
    $rows = $database->query('SELECT created_at, total FROM sales')->fetchAll();
    $totalCents = 0;

    foreach ($rows as $row) {
        $createdAt = (new DateTimeImmutable($row['created_at'], $timezone))->setTimezone($timezone);
        if ($createdAt >= $today && $createdAt < $tomorrow) {
            $totalCents += (int)round((float)$row['total'] * 100);
        }
    }

    return [
        'date' => $today->format('Y-m-d'),
        'total' => $totalCents / 100,
    ];
}

function saveProducts(PDO $database, mixed $value): array
{
    $products = validateProducts($value);
    $database->beginTransaction();
    try {
        $database->exec('DELETE FROM products');
        $insert = $database->prepare(
            'INSERT INTO products (id, name, category, price, emoji, sort_order) VALUES (?, ?, ?, ?, ?, ?)'
        );
        foreach ($products as $index => $product) {
            $insert->execute([
                $product['id'],
                $product['name'],
                $product['category'],
                $product['price'],
                $product['emoji'],
                $index,
            ]);
        }
        $database->commit();
    } catch (Throwable $error) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $error;
    }

    return $products;
}

function saleResponse(array $row): array
{
    return [
        'receipt_number' => 'WPK-' . str_pad((string)$row['id'], 6, '0', STR_PAD_LEFT),
        'created_at' => $row['created_at'],
        'total' => (float)$row['total'],
        'received' => (float)$row['received'],
        'change' => round((float)$row['received'] - (float)$row['total'], 2),
        'lines' => json_decode($row['lines_json'], true, 512, JSON_THROW_ON_ERROR),
    ];
}

function findSaleByKey(PDO $database, string $key): ?array
{
    $query = $database->prepare(
        'SELECT id, created_at, total, received, lines_json FROM sales WHERE idempotency_key = ?'
    );
    $query->execute([$key]);
    $row = $query->fetch();
    return $row === false ? null : $row;
}

function createSale(PDO $database, mixed $value): array
{
    if (!is_array($value) || array_is_list($value)) {
        throw new ApiError(400, 'Sale must be an object.');
    }
    $key = $value['idempotency_key'] ?? null;
    $items = $value['items'] ?? null;
    $received = $value['received'] ?? null;
    if (!is_string($key) || $key === '' || textLength($key) > 100) {
        throw new ApiError(400, 'A valid sale request key is required.');
    }
    if (!is_array($items) || !array_is_list($items) || count($items) < 1 || count($items) > 100) {
        throw new ApiError(400, 'Sale must contain between 1 and 100 items.');
    }
    if (
        (!is_int($received) && !is_float($received)) || !is_finite((float)$received) ||
        $received <= 0 || $received > 1_000_000_000
    ) {
        throw new ApiError(400, 'Amount received must be a valid positive amount.');
    }

    $database->beginTransaction();
    try {
        $previous = findSaleByKey($database, $key);
        if ($previous !== null) {
            $database->commit();
            return saleResponse($previous);
        }

        $productQuery = $database->prepare('SELECT name, price FROM products WHERE id = ?');
        $lines = [];
        $total = 0.0;
        foreach ($items as $item) {
            if (!is_array($item) || array_is_list($item)) {
                throw new ApiError(400, 'Sale items must be objects.');
            }
            $productId = $item['product_id'] ?? null;
            $quantity = $item['quantity'] ?? null;
            if (
                !is_string($productId) || !is_int($quantity) ||
                $quantity < 1 || $quantity > 999
            ) {
                throw new ApiError(400, 'A sale item has invalid fields.');
            }

            $productQuery->execute([$productId]);
            $product = $productQuery->fetch();
            if ($product === false) {
                throw new ApiError(400, 'A product in this order is no longer on the menu.');
            }

            $price = (float)$product['price'];
            $lines[] = ['name' => $product['name'], 'quantity' => $quantity, 'price' => $price];
            $total += $price * $quantity;
        }

        $total = round($total, 2);
        $received = round((float)$received, 2);
        if ($received < $total) {
            throw new ApiError(400, 'Amount received is less than the sale total.');
        }

        $createdAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
        $insert = $database->prepare(
            'INSERT INTO sales (idempotency_key, created_at, total, received, lines_json) VALUES (?, ?, ?, ?, ?)'
        );
        $insert->execute([
            $key,
            $createdAt,
            $total,
            $received,
            json_encode($lines, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
        $row = [
            'id' => $database->lastInsertId(),
            'created_at' => $createdAt,
            'total' => $total,
            'received' => $received,
            'lines_json' => json_encode($lines, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ];
        $database->commit();
        return saleResponse($row);
    } catch (Throwable $error) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        if ($error instanceof PDOException && $error->getCode() === '23000') {
            $previous = findSaleByKey($database, $key);
            if ($previous !== null) {
                return saleResponse($previous);
            }
        }
        throw $error;
    }
}

try {
    $resource = $_GET['resource'] ?? '';
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($resource === 'admin/session' && $method === 'GET') {
        startAdminSession();
        sendJson(200, ['authenticated' => ($_SESSION['admin_authenticated'] ?? false) === true]);
    }
    if ($resource === 'admin/login' && $method === 'POST') {
        $adminPassword = getenv('POS_ADMIN_PASSWORD');
        if ($adminPassword === false || $adminPassword === '') {
            throw new ApiError(503, 'Admin login is not configured on the server.');
        }

        $payload = readJson();
        $password = is_array($payload) ? ($payload['password'] ?? null) : null;
        if (
            !is_string($password) || $password === '' || strlen($password) > 1024 ||
            !hash_equals($adminPassword, $password)
        ) {
            throw new ApiError(401, 'The admin password is incorrect.');
        }

        startAdminSession();
        if (!session_regenerate_id(true)) {
            throw new RuntimeException('Admin session could not be renewed.');
        }
        $_SESSION['admin_authenticated'] = true;
        sendJson(200, ['authenticated' => true]);
    }
    if ($resource === 'admin/logout' && $method === 'POST') {
        startAdminSession();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $cookie = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $cookie['path'],
                'domain' => $cookie['domain'],
                'secure' => $cookie['secure'],
                'httponly' => $cookie['httponly'],
                'samesite' => $cookie['samesite'] ?? 'Strict',
            ]);
        }
        session_destroy();
        sendJson(200, ['authenticated' => false]);
    }

    if ($resource === 'products' && $method === 'PUT') {
        requireAdmin();
    }

    $database = connectDatabase();
    if ($resource === 'health' && $method === 'GET') {
        $database->query('SELECT 1');
        sendJson(200, ['status' => 'ok']);
    }
    if ($resource === 'products' && $method === 'GET') {
        sendJson(200, listProducts($database));
    }
    if ($resource === 'products' && $method === 'PUT') {
        sendJson(200, saveProducts($database, readJson()));
    }
    if ($resource === 'sales' && $method === 'GET') {
        $rows = $database->query(
            'SELECT id, created_at, total, received, lines_json
             FROM (
                 SELECT id, created_at, total, received, lines_json
                 FROM sales
                 ORDER BY id DESC
                 LIMIT 100
             ) AS recent_sales
             ORDER BY id ASC'
        )->fetchAll();
        sendJson(200, array_map('saleResponse', $rows));
    }
    if ($resource === 'sales/daily-total' && $method === 'GET') {
        sendJson(200, getDailySalesTotal($database));
    }
    if ($resource === 'sales' && $method === 'POST') {
        sendJson(201, createSale($database, readJson()));
    }

    sendJson(404, ['error' => 'Not found.']);
} catch (ApiError $error) {
    sendJson($error->status, ['error' => $error->getMessage()]);
} catch (PDOException $error) {
    error_log('POS database request failed: ' . $error->getMessage());
    sendJson(500, ['error' => 'The POS database request failed.']);
} catch (Throwable $error) {
    error_log('POS API request failed: ' . $error->getMessage());
    sendJson(500, ['error' => 'The POS request could not be completed.']);
}

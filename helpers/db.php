<?php
define('DB_HOST', 'localhost');
define('DB_NAME', 'volunteer');
define('DB_USER', 'volunteer');
define('DB_PASS', 'volunteer123');
define('DB_CHARSET', 'utf8mb4');

define('SITE_NAME', 'ДоброДел');

function getDB(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];
        try {
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
        } catch (PDOException $e) {
            error_log('DB connect error: ' . $e->getMessage());
            http_response_code(500);
            if (defined('API_MODE')) {
                header('Content-Type: application/json; charset=utf-8');
                die(json_encode(['error' => ['code' => 'db_unavailable', 'message' => 'База данных недоступна.']], JSON_UNESCAPED_UNICODE));
            }
            die('Не удалось подключиться к базе данных. Проверьте настройки в helpers/db.php');
        }
    }
    return $pdo;
}

// Сессия стартует здесь, поэтому все страницы подключают именно этот файл.
// API работает по токенам, поэтому сессия ему не нужна (API_MODE).
if (!defined('API_MODE') && session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

require_once __DIR__ . '/functions.php';

<?php
/**
 * Ядро API: ответы JSON, ошибки, чтение тела запроса, токены, сериализаторы.
 */
define('API_MODE', true);
require_once __DIR__ . '/../helpers/db.php';

ini_set('display_errors', '0');   // предупреждения PHP не должны ломать JSON

const STATUS_NEW      = 1;
const STATUS_APPROVED = 2;
const STATUS_REJECTED = 3;
const STATUS_DONE     = 4;
const TOKEN_TTL_DAYS  = 30;

// ---------- Ответы ----------
function api_headers(): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: Authorization, Content-Type');
    header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
}

function api_json($payload, int $status): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

/** Успешный ответ: {"data": ..., "meta": ...} */
function api_ok($data, int $status = 200, array $meta = []): void
{
    $out = ['data' => $data];
    if ($meta) {
        $out['meta'] = $meta;
    }
    api_json($out, $status);
}

/** 204 No Content — без тела */
function api_no_content(): void
{
    http_response_code(204);
    exit;
}

/** Ошибка: {"error": {"code": ..., "message": ..., "fields": {...}}} */
function api_error(string $code, string $message, int $status, array $fields = []): void
{
    $err = ['code' => $code, 'message' => $message];
    if ($fields) {
        $err['fields'] = $fields;
    }
    api_json(['error' => $err], $status);
}

function api_validation_error(array $fields): void
{
    api_error('validation_failed', 'Данные не прошли проверку.', 422, $fields);
}

// ---------- Вход ----------
/** Тело запроса: JSON (приоритет) или обычная форма */
function api_input(): array
{
    static $data = null;
    if ($data !== null) {
        return $data;
    }
    $raw = file_get_contents('php://input');
    if ($raw !== false && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return $data = $decoded;
        }
        if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'json') !== false) {
            api_error('invalid_json', 'Тело запроса должно быть корректным JSON-объектом.', 400);
        }
    }
    return $data = $_POST;
}

/** Строковое поле из тела запроса (всё, что не строка/число, считается пустым) */
function api_str(array $in, string $key): string
{
    $v = $in[$key] ?? '';
    return is_string($v) || is_int($v) || is_float($v) ? trim((string)$v) : '';
}

function api_path(): string
{
    if (isset($_GET['route'])) {                       // запасной вариант: ?route=/events
        return '/' . trim((string)$_GET['route'], '/');
    }
    $uri  = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
    $base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
    if ($base !== '' && str_starts_with($uri, $base)) {
        $uri = substr($uri, strlen($base));
    }
    if (str_starts_with($uri, '/index.php')) {
        $uri = substr($uri, strlen('/index.php'));
    }
    return '/' . trim($uri, '/');
}

/** [страница, на странице, смещение] из ?page= и ?per_page= */
function api_page(): array
{
    $per  = min(50, max(1, (int)($_GET['per_page'] ?? 10)));
    $page = max(1, (int)($_GET['page'] ?? 1));
    return [$page, $per, ($page - 1) * $per];
}

function api_meta(int $page, int $per, int $total): array
{
    return ['page' => $page, 'per_page' => $per, 'total' => $total, 'pages' => max(1, (int)ceil($total / $per))];
}

// ---------- Токены ----------
function api_bearer_token(): ?string
{
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($h === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strcasecmp($k, 'Authorization') === 0) {
                $h = $v;
            }
        }
    }
    return preg_match('/^Bearer\s+([A-Fa-f0-9]{64})$/', $h, $m) ? strtolower($m[1]) : null;
}

/** Создаёт токен, возвращает [токен, срок действия]. В БД хранится только SHA-256. */
function api_issue_token(PDO $db, int $userId): array
{
    $db->exec("DELETE FROM api_tokens WHERE expires_at < NOW()");
    $token = bin2hex(random_bytes(32));
    $stmt = $db->prepare("
        INSERT INTO api_tokens (user_id, token_hash, expires_at)
        VALUES (:u, :h, DATE_ADD(NOW(), INTERVAL " . TOKEN_TTL_DAYS . " DAY))
    ");
    $stmt->execute([':u' => $userId, ':h' => hash('sha256', $token)]);

    $stmt = $db->prepare("SELECT expires_at FROM api_tokens WHERE token_hash = :h");
    $stmt->execute([':h' => hash('sha256', $token)]);
    return [$token, $stmt->fetchColumn()];
}

/** Пользователь по токену из заголовка или null */
function api_current_user(PDO $db): ?array
{
    $token = api_bearer_token();
    if ($token === null) {
        return null;
    }
    $stmt = $db->prepare("
        SELECT u.id_user, u.login, u.fio, u.phone, u.email, u.role_id
        FROM api_tokens t JOIN users u ON u.id_user = t.user_id
        WHERE t.token_hash = :h AND t.expires_at > NOW()
    ");
    $stmt->execute([':h' => hash('sha256', $token)]);
    return $stmt->fetch() ?: null;
}

/** Проверка пароля. Старые MD5-хеши принимаются и сразу заменяются на password_hash */
function api_verify_password(PDO $db, array $user, string $password): bool
{
    $stored = (string)$user['password'];
    if (str_starts_with($stored, '$')) {
        return password_verify($password, $stored);
    }
    if (hash_equals($stored, md5($password))) {
        $stmt = $db->prepare("UPDATE users SET password = :p WHERE id_user = :id");
        $stmt->execute([':p' => password_hash($password, PASSWORD_DEFAULT), ':id' => $user['id_user']]);
        return true;
    }
    return false;
}

// ---------- Сериализаторы ----------
function ser_user(array $u): array
{
    return [
        'id'    => (int)$u['id_user'],
        'login' => $u['login'],
        'fio'   => $u['fio'],
        'phone' => $u['phone'],
        'email' => $u['email'],
        'role'  => (int)$u['role_id'] === 1 ? 'admin' : 'volunteer',
    ];
}

function ser_event(array $r, bool $full = false): array
{
    $out = [
        'id'          => (int)$r['id_event'],
        'title'       => $r['title'],
        'category'    => ['id' => (int)$r['category_id'], 'name' => $r['name_category'], 'icon' => $r['icon']],
        'city'        => $r['city'],
        'address'     => $r['address'],
        'date'        => $r['event_date'],
        'time'        => format_time($r['event_time']),
        'places'      => (int)$r['places'],
        'taken'       => (int)$r['taken'],
        'places_left' => max(0, (int)$r['places'] - (int)$r['taken']),
        'is_past'     => $r['event_date'] < date('Y-m-d'),
    ];
    if ($full) {
        $out['description'] = $r['description'];
    }
    return $out;
}

function ser_application(array $r, bool $withUser = false): array
{
    $out = [
        'id'         => (int)$r['id_application'],
        'status'     => ['id' => (int)$r['status_id'], 'name' => $r['name_status']],
        'message'    => $r['message'],
        'created_at' => $r['created_at'],
        'event'      => [
            'id'    => (int)$r['id_event'],
            'title' => $r['title'],
            'date'  => $r['event_date'],
            'time'  => format_time($r['event_time']),
            'city'  => $r['city'],
        ],
        'review'     => $r['comment'] !== null ? ['comment' => $r['comment'], 'stars' => (int)$r['stars']] : null,
    ];
    if ($withUser) {
        $out['user'] = ['id' => (int)$r['id_user'], 'fio' => $r['fio'], 'phone' => $r['phone'], 'email' => $r['email']];
    }
    return $out;
}

// ---------- Общие запросы ----------
const SQL_APPLICATION_SELECT = "
    SELECT ap.id_application, ap.status_id, s.name_status, ap.message, ap.created_at,
           e.id_event, e.title, e.event_date, e.event_time, e.city,
           u.id_user, u.fio, u.phone, u.email,
           rv.comment, rv.stars
    FROM applications ap
    JOIN statuses s ON s.id_status = ap.status_id
    JOIN events   e ON e.id_event  = ap.event_id
    JOIN users    u ON u.id_user   = ap.user_id
    LEFT JOIN reviews rv ON rv.application_id = ap.id_application
";

function api_fetch_application(PDO $db, int $id): ?array
{
    $stmt = $db->prepare(SQL_APPLICATION_SELECT . " WHERE ap.id_application = :id");
    $stmt->execute([':id' => $id]);
    return $stmt->fetch() ?: null;
}

function api_fetch_event(PDO $db, int $id): ?array
{
    $stmt = $db->prepare("
        SELECT e.*, c.name_category, c.icon, " . SQL_TAKEN . " AS taken
        FROM events e JOIN categories c ON c.id_category = e.category_id
        WHERE e.id_event = :id
    ");
    $stmt->execute([':id' => $id]);
    return $stmt->fetch() ?: null;
}

/** Проверка и нормализация данных мероприятия. Возвращает [ошибки, данные для БД] */
function api_validate_event(array $in, array $categories, int $taken = 0): array
{
    $errors = [];
    $title = api_str($in, 'title');
    $descr = api_str($in, 'description');
    $city  = api_str($in, 'city');
    $addr  = api_str($in, 'address');
    $cat   = (int)($in['category_id'] ?? 0);

    if (mb_strlen($title) < 3 || mb_strlen($title) > 120)   $errors['title'] = 'От 3 до 120 символов.';
    if (mb_strlen($descr) < 10 || mb_strlen($descr) > 3000) $errors['description'] = 'От 10 до 3000 символов.';
    if (!isset($categories[$cat]))                          $errors['category_id'] = 'Неизвестное направление.';
    if (mb_strlen($city) < 2 || mb_strlen($city) > 60)      $errors['city'] = 'От 2 до 60 символов.';
    if (mb_strlen($addr) < 3 || mb_strlen($addr) > 150)     $errors['address'] = 'От 3 до 150 символов.';

    $date = parse_date(api_str($in, 'date'));
    if ($date === null) $errors['date'] = 'Формат ГГГГ-ММ-ДД.';
    $time = parse_time(api_str($in, 'time'));
    if ($time === null) $errors['time'] = 'Формат ЧЧ:ММ.';

    $places = filter_var($in['places'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
    if ($places === false) {
        $errors['places'] = 'Число от 1 до 1000.';
    } elseif ($places < $taken) {
        $errors['places'] = "Нельзя поставить меньше, чем уже занято ($taken).";
    }

    return [$errors, [
        ':title' => $title, ':descr' => $descr, ':cat' => $cat, ':city' => $city,
        ':addr' => $addr, ':date' => $date, ':time' => $time, ':places' => $places,
    ]];
}

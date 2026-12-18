<?php
/**
 * REST API «ДоброДел». Единая точка входа, документация — в API.md.
 * Адреса работают в двух видах:  /api/events  и  /api/index.php/events
 */
require_once __DIR__ . '/bootstrap.php';

api_headers();

set_exception_handler(function (Throwable $e) {
    error_log('API error: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    api_error('server_error', 'Внутренняя ошибка сервера.', 500);
});

// =====================================================================
//  ПУБЛИЧНЫЕ МЕТОДЫ
// =====================================================================

function h_root(PDO $db, array $m, ?array $user): void
{
    api_ok([
        'name'    => SITE_NAME . ' API',
        'version' => '1.0',
        'docs'    => 'См. файл API.md в корне проекта',
    ]);
}

function h_categories(PDO $db, array $m, ?array $user): void
{
    $rows = [];
    foreach (get_categories($db) as $id => $c) {
        $rows[] = ['id' => (int)$id, 'name' => $c['name_category'], 'icon' => $c['icon']];
    }
    api_ok($rows);
}

function h_statuses(PDO $db, array $m, ?array $user): void
{
    $rows = [];
    foreach (get_statuses($db) as $id => $name) {
        $rows[] = ['id' => (int)$id, 'name' => $name];
    }
    api_ok($rows);
}

function h_register(PDO $db, array $m, ?array $user): void
{
    $in = api_input();
    $login = api_str($in, 'login');
    $password = is_string($in['password'] ?? null) ? $in['password'] : '';
    $fio   = preg_replace('/\s+/u', ' ', api_str($in, 'fio'));
    $phone = api_str($in, 'phone');
    $email = api_str($in, 'email');

    $errors = [];
    if (!preg_match('/^[A-Za-z0-9]{6,50}$/', $login))            $errors['login'] = 'Только латиница и цифры, не менее 6 символов.';
    if (mb_strlen($password) < 8)                                $errors['password'] = 'Не менее 8 символов.';
    if (!preg_match('/^[А-Яа-яЁё ]+$/u', $fio) || mb_strlen($fio) > 255) $errors['fio'] = 'Только кириллица и пробелы.';
    if (!preg_match('/^8\(\d{3}\)\d{3}-\d{2}-\d{2}$/', $phone))  $errors['phone'] = 'Формат 8(XXX)XXX-XX-XX.';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 255) $errors['email'] = 'Некорректный email.';
    if ($errors) {
        api_validation_error($errors);
    }

    try {
        $stmt = $db->prepare("
            INSERT INTO users (login, password, fio, phone, email, role_id)
            VALUES (:l, :p, :f, :ph, :e, 2)
        ");
        $stmt->execute([':l' => $login, ':p' => password_hash($password, PASSWORD_DEFAULT),
                        ':f' => $fio, ':ph' => $phone, ':e' => $email]);
    } catch (PDOException $e) {
        if (($e->errorInfo[1] ?? 0) === 1062) {
            api_error('conflict', 'Логин или email уже заняты.', 409);
        }
        throw $e;
    }

    $id = (int)$db->lastInsertId();
    [$token, $expires] = api_issue_token($db, $id);
    $stmt = $db->prepare("SELECT id_user, login, fio, phone, email, role_id FROM users WHERE id_user = :id");
    $stmt->execute([':id' => $id]);

    api_ok(['token' => $token, 'token_type' => 'Bearer', 'expires_at' => $expires, 'user' => ser_user($stmt->fetch())], 201);
}

function h_login(PDO $db, array $m, ?array $user): void
{
    $in = api_input();
    $login = api_str($in, 'login');
    $password = is_string($in['password'] ?? null) ? $in['password'] : '';

    if ($login === '' || $password === '') {
        api_validation_error(['login' => 'Обязательное поле.', 'password' => 'Обязательное поле.']);
    }

    $stmt = $db->prepare("SELECT id_user, login, password, fio, phone, email, role_id FROM users WHERE login = :l");
    $stmt->execute([':l' => $login]);
    $u = $stmt->fetch();

    if (!$u || !api_verify_password($db, $u, $password)) {
        api_error('invalid_credentials', 'Неверный логин или пароль.', 401);
    }

    [$token, $expires] = api_issue_token($db, (int)$u['id_user']);
    api_ok(['token' => $token, 'token_type' => 'Bearer', 'expires_at' => $expires, 'user' => ser_user($u)]);
}

function h_events(PDO $db, array $m, ?array $user): void
{
    $today = date('Y-m-d');
    $categories = get_categories($db);

    $where  = [];
    $params = [];
    if (empty($_GET['past'])) {                       // по умолчанию только предстоящие
        $where[] = "e.event_date >= :today";
        $params[':today'] = $today;
    }
    $q = trim((string)($_GET['q'] ?? ''));
    if ($q !== '') {
        $like = '%' . addcslashes(mb_substr($q, 0, 100), '%_\\') . '%';
        $where[] = "(e.title LIKE :q1 OR e.description LIKE :q2)";
        $params[':q1'] = $params[':q2'] = $like;
    }
    $cat = (int)($_GET['category'] ?? 0);
    if ($cat > 0) {
        if (!isset($categories[$cat])) {
            api_validation_error(['category' => 'Неизвестное направление.']);
        }
        $where[] = "e.category_id = :cat";
        $params[':cat'] = $cat;
    }
    $city = trim((string)($_GET['city'] ?? ''));
    if ($city !== '') {
        $where[] = "e.city = :city";
        $params[':city'] = $city;
    }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    [$page, $per, $offset] = api_page();

    $stmt = $db->prepare("SELECT COUNT(*) FROM events e $whereSql");
    $stmt->execute($params);
    $total = (int)$stmt->fetchColumn();

    $stmt = $db->prepare("
        SELECT e.*, c.name_category, c.icon, " . SQL_TAKEN . " AS taken
        FROM events e JOIN categories c ON c.id_category = e.category_id
        $whereSql
        ORDER BY e.event_date, e.event_time
        LIMIT $per OFFSET $offset
    ");
    $stmt->execute($params);

    api_ok(array_map('ser_event', $stmt->fetchAll()), 200, api_meta($page, $per, $total));
}

function h_event(PDO $db, array $m, ?array $user): void
{
    $id = (int)$m[1];
    $ev = api_fetch_event($db, $id);
    if (!$ev) {
        api_error('not_found', 'Мероприятие не найдено.', 404);
    }

    $stmt = $db->prepare("
        SELECT rv.comment, rv.stars, rv.created_at, u.fio
        FROM reviews rv
        JOIN applications ap ON ap.id_application = rv.application_id
        JOIN users u ON u.id_user = ap.user_id
        WHERE ap.event_id = :e
        ORDER BY rv.id_review DESC
    ");
    $stmt->execute([':e' => $id]);
    $reviews = $stmt->fetchAll();

    $data = ser_event($ev, true);
    $data['rating'] = [
        'average' => $reviews ? round(array_sum(array_column($reviews, 'stars')) / count($reviews), 2) : null,
        'count'   => count($reviews),
    ];
    $data['reviews'] = array_map(fn($r) => [
        'author' => short_name($r['fio']), 'stars' => (int)$r['stars'],
        'comment' => $r['comment'], 'created_at' => $r['created_at'],
    ], $reviews);

    api_ok($data);
}

// =====================================================================
//  МЕТОДЫ ВОЛОНТЁРА (нужен токен)
// =====================================================================

function h_me(PDO $db, array $m, ?array $user): void
{
    api_ok(ser_user($user));
}

function h_logout(PDO $db, array $m, ?array $user): void
{
    $stmt = $db->prepare("DELETE FROM api_tokens WHERE token_hash = :h");
    $stmt->execute([':h' => hash('sha256', (string)api_bearer_token())]);
    api_no_content();
}

function h_apply(PDO $db, array $m, ?array $user): void
{
    $id = (int)$m[1];
    $ev = api_fetch_event($db, $id);
    if (!$ev) {
        api_error('not_found', 'Мероприятие не найдено.', 404);
    }
    if ($ev['event_date'] < date('Y-m-d')) {
        api_error('event_past', 'Это мероприятие уже прошло.', 409);
    }

    $message = api_str(api_input(), 'message');
    if (mb_strlen($message) > 255) {
        api_validation_error(['message' => 'Не длиннее 255 символов.']);
    }

    try {
        $db->beginTransaction();

        $stmt = $db->prepare("SELECT places FROM events WHERE id_event = :id FOR UPDATE");
        $stmt->execute([':id' => $id]);
        $places = (int)$stmt->fetchColumn();

        $stmt = $db->prepare("SELECT COUNT(*) FROM applications WHERE event_id = :id AND status_id <> " . STATUS_REJECTED);
        $stmt->execute([':id' => $id]);
        if ((int)$stmt->fetchColumn() >= $places) {
            $db->rollBack();
            api_error('no_places', 'Свободных мест не осталось.', 409);
        }

        $stmt = $db->prepare("INSERT INTO applications (user_id, event_id, status_id, message) VALUES (:u, :e, 1, :m)");
        $stmt->execute([':u' => $user['id_user'], ':e' => $id, ':m' => $message !== '' ? $message : null]);
        $newId = (int)$db->lastInsertId();
        $db->commit();
    } catch (PDOException $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        if (($e->errorInfo[1] ?? 0) === 1062) {
            api_error('already_applied', 'Вы уже откликались на это мероприятие.', 409);
        }
        throw $e;
    }

    api_ok(ser_application(api_fetch_application($db, $newId)), 201);
}

function h_my_applications(PDO $db, array $m, ?array $user): void
{
    $where  = "ap.user_id = :u";
    $params = [':u' => $user['id_user']];
    $status = (int)($_GET['status'] ?? 0);
    if ($status > 0) {
        $where .= " AND ap.status_id = :s";
        $params[':s'] = $status;
    }

    [$page, $per, $offset] = api_page();
    $stmt = $db->prepare("SELECT COUNT(*) FROM applications ap WHERE $where");
    $stmt->execute($params);
    $total = (int)$stmt->fetchColumn();

    $stmt = $db->prepare(SQL_APPLICATION_SELECT . " WHERE $where ORDER BY ap.id_application DESC LIMIT $per OFFSET $offset");
    $stmt->execute($params);

    api_ok(array_map('ser_application', $stmt->fetchAll()), 200, api_meta($page, $per, $total));
}

function h_cancel_application(PDO $db, array $m, ?array $user): void
{
    $id = (int)$m[1];
    $app = api_fetch_application($db, $id);
    if (!$app || (int)$app['id_user'] !== (int)$user['id_user']) {
        api_error('not_found', 'Заявка не найдена.', 404);
    }
    if ((int)$app['status_id'] !== STATUS_NEW) {
        api_error('not_cancellable', 'Отменить можно только новую заявку.', 409);
    }
    $stmt = $db->prepare("DELETE FROM applications WHERE id_application = :id");
    $stmt->execute([':id' => $id]);
    api_no_content();
}

function h_review(PDO $db, array $m, ?array $user): void
{
    $id = (int)$m[1];
    $app = api_fetch_application($db, $id);
    if (!$app || (int)$app['id_user'] !== (int)$user['id_user']) {
        api_error('not_found', 'Заявка не найдена.', 404);
    }
    if ((int)$app['status_id'] !== STATUS_DONE) {
        api_error('review_not_allowed', 'Отзыв можно оставить только после завершения участия.', 409);
    }
    if ($app['comment'] !== null) {
        api_error('already_reviewed', 'Отзыв на это мероприятие уже оставлен.', 409);
    }

    $in = api_input();
    $comment = api_str($in, 'comment');
    $stars = filter_var($in['stars'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5]]);

    $errors = [];
    if (mb_strlen($comment) < 3 || mb_strlen($comment) > 255) $errors['comment'] = 'От 3 до 255 символов.';
    if ($stars === false)                                     $errors['stars'] = 'Целое число от 1 до 5.';
    if ($errors) {
        api_validation_error($errors);
    }

    try {
        $stmt = $db->prepare("INSERT INTO reviews (application_id, comment, stars) VALUES (:a, :c, :s)");
        $stmt->execute([':a' => $id, ':c' => $comment, ':s' => $stars]);
    } catch (PDOException $e) {
        if (($e->errorInfo[1] ?? 0) === 1062) {
            api_error('already_reviewed', 'Отзыв на это мероприятие уже оставлен.', 409);
        }
        throw $e;
    }
    api_ok(ser_application(api_fetch_application($db, $id)), 201);
}

// =====================================================================
//  МЕТОДЫ АДМИНИСТРАТОРА
// =====================================================================

function h_admin_stats(PDO $db, array $m, ?array $user): void
{
    $byStatus = $db->query("
        SELECT s.id_status AS id, s.name_status AS name, COUNT(ap.id_application) AS count
        FROM statuses s LEFT JOIN applications ap ON ap.status_id = s.id_status
        GROUP BY s.id_status, s.name_status ORDER BY s.id_status
    ")->fetchAll();
    foreach ($byStatus as &$row) {
        $row = ['id' => (int)$row['id'], 'name' => $row['name'], 'count' => (int)$row['count']];
    }
    unset($row);

    $stmt = $db->prepare("
        SELECT (SELECT COUNT(*) FROM events)                          AS events_total,
               (SELECT COUNT(*) FROM events WHERE event_date >= :t)   AS events_upcoming,
               (SELECT COUNT(*) FROM users WHERE role_id = 2)         AS volunteers,
               (SELECT COUNT(*) FROM applications)                    AS applications,
               (SELECT COUNT(*) FROM reviews)                         AS reviews,
               (SELECT AVG(stars) FROM reviews)                       AS avg_stars
    ");
    $stmt->execute([':t' => date('Y-m-d')]);
    $r = $stmt->fetch();

    api_ok([
        'events'       => ['total' => (int)$r['events_total'], 'upcoming' => (int)$r['events_upcoming']],
        'volunteers'   => (int)$r['volunteers'],
        'applications' => ['total' => (int)$r['applications'], 'by_status' => $byStatus],
        'reviews'      => ['count' => (int)$r['reviews'], 'average_stars' => $r['avg_stars'] !== null ? round((float)$r['avg_stars'], 2) : null],
    ]);
}

function h_admin_applications(PDO $db, array $m, ?array $user): void
{
    $where = '1=1';
    $params = [];
    $status = (int)($_GET['status'] ?? 0);
    if ($status > 0) {
        $where .= " AND ap.status_id = :s";
        $params[':s'] = $status;
    }
    $eventId = (int)($_GET['event_id'] ?? 0);
    if ($eventId > 0) {
        $where .= " AND ap.event_id = :e";
        $params[':e'] = $eventId;
    }

    [$page, $per, $offset] = api_page();
    $stmt = $db->prepare("SELECT COUNT(*) FROM applications ap WHERE $where");
    $stmt->execute($params);
    $total = (int)$stmt->fetchColumn();

    $stmt = $db->prepare(SQL_APPLICATION_SELECT . " WHERE $where ORDER BY ap.id_application DESC LIMIT $per OFFSET $offset");
    $stmt->execute($params);

    api_ok(array_map(fn($r) => ser_application($r, true), $stmt->fetchAll()), 200, api_meta($page, $per, $total));
}

function h_admin_set_status(PDO $db, array $m, ?array $user): void
{
    $id  = (int)$m[1];
    $new = filter_var(api_input()['status_id'] ?? null, FILTER_VALIDATE_INT);
    $statuses = get_statuses($db);

    if ($new === false || !isset($statuses[$new])) {
        api_validation_error(['status_id' => 'Допустимые значения: ' . implode(', ', array_keys($statuses)) . '.']);
    }

    $app = api_fetch_application($db, $id);
    if (!$app) {
        api_error('not_found', 'Заявка не найдена.', 404);
    }
    if ($app['comment'] !== null && $new !== STATUS_DONE) {
        api_error('has_review', 'К заявке уже оставлен отзыв — статус менять нельзя.', 409);
    }
    // Возвращаем отклонённую заявку в работу — нужно свободное место
    if ((int)$app['status_id'] === STATUS_REJECTED && $new !== STATUS_REJECTED) {
        $ev = api_fetch_event($db, (int)$app['id_event']);
        if ((int)$ev['taken'] >= (int)$ev['places']) {
            api_error('no_places', 'На это мероприятие нет свободных мест.', 409);
        }
    }

    $stmt = $db->prepare("UPDATE applications SET status_id = :s WHERE id_application = :id");
    $stmt->execute([':s' => $new, ':id' => $id]);
    api_ok(ser_application(api_fetch_application($db, $id), true));
}

function h_admin_delete_application(PDO $db, array $m, ?array $user): void
{
    $stmt = $db->prepare("DELETE FROM applications WHERE id_application = :id");
    $stmt->execute([':id' => (int)$m[1]]);
    if ($stmt->rowCount() === 0) {
        api_error('not_found', 'Заявка не найдена.', 404);
    }
    api_no_content();
}

function h_admin_create_event(PDO $db, array $m, ?array $user): void
{
    [$errors, $data] = api_validate_event(api_input(), get_categories($db));
    if ($errors) {
        api_validation_error($errors);
    }
    $stmt = $db->prepare("
        INSERT INTO events (title, description, category_id, city, address, event_date, event_time, places)
        VALUES (:title, :descr, :cat, :city, :addr, :date, :time, :places)
    ");
    $stmt->execute($data);
    api_ok(ser_event(api_fetch_event($db, (int)$db->lastInsertId()), true), 201);
}

/** PUT и PATCH: присланные поля накладываются на текущие значения */
function h_admin_update_event(PDO $db, array $m, ?array $user): void
{
    $id = (int)$m[1];
    $ev = api_fetch_event($db, $id);
    if (!$ev) {
        api_error('not_found', 'Мероприятие не найдено.', 404);
    }
    $current = [
        'title' => $ev['title'], 'description' => $ev['description'], 'category_id' => $ev['category_id'],
        'city' => $ev['city'], 'address' => $ev['address'], 'date' => $ev['event_date'],
        'time' => format_time($ev['event_time']), 'places' => $ev['places'],
    ];
    [$errors, $data] = api_validate_event(array_merge($current, api_input()), get_categories($db), (int)$ev['taken']);
    if ($errors) {
        api_validation_error($errors);
    }
    $stmt = $db->prepare("
        UPDATE events SET title=:title, description=:descr, category_id=:cat, city=:city,
               address=:addr, event_date=:date, event_time=:time, places=:places
        WHERE id_event=:id
    ");
    $stmt->execute($data + [':id' => $id]);
    api_ok(ser_event(api_fetch_event($db, $id), true));
}

function h_admin_delete_event(PDO $db, array $m, ?array $user): void
{
    $stmt = $db->prepare("DELETE FROM events WHERE id_event = :id");
    $stmt->execute([':id' => (int)$m[1]]);
    if ($stmt->rowCount() === 0) {
        api_error('not_found', 'Мероприятие не найдено.', 404);
    }
    api_no_content();
}

// =====================================================================
//  МАРШРУТИЗАЦИЯ
//  доступ: public — без токена, auth — любой вошедший, volunteer — только
//  волонтёр (не админ), admin — только администратор
// =====================================================================
$routes = [
    ['GET',    '#^/$#',                                 'h_root',                      'public'],
    ['GET',    '#^/categories$#',                       'h_categories',                'public'],
    ['GET',    '#^/statuses$#',                         'h_statuses',                  'public'],
    ['POST',   '#^/auth/register$#',                    'h_register',                  'public'],
    ['POST',   '#^/auth/login$#',                       'h_login',                     'public'],
    ['GET',    '#^/events$#',                           'h_events',                    'public'],
    ['GET',    '#^/events/(\d+)$#',                     'h_event',                     'public'],

    ['GET',    '#^/me$#',                               'h_me',                        'auth'],
    ['POST',   '#^/auth/logout$#',                      'h_logout',                    'auth'],
    ['POST',   '#^/events/(\d+)/apply$#',               'h_apply',                     'volunteer'],
    ['GET',    '#^/applications$#',                     'h_my_applications',           'volunteer'],
    ['DELETE', '#^/applications/(\d+)$#',               'h_cancel_application',        'volunteer'],
    ['POST',   '#^/applications/(\d+)/review$#',        'h_review',                    'volunteer'],

    ['GET',    '#^/admin/stats$#',                      'h_admin_stats',               'admin'],
    ['GET',    '#^/admin/applications$#',               'h_admin_applications',        'admin'],
    ['PATCH',  '#^/admin/applications/(\d+)$#',         'h_admin_set_status',          'admin'],
    ['DELETE', '#^/admin/applications/(\d+)$#',         'h_admin_delete_application',  'admin'],
    ['POST',   '#^/admin/events$#',                     'h_admin_create_event',        'admin'],
    ['PUT',    '#^/admin/events/(\d+)$#',               'h_admin_update_event',        'admin'],
    ['PATCH',  '#^/admin/events/(\d+)$#',               'h_admin_update_event',        'admin'],
    ['DELETE', '#^/admin/events/(\d+)$#',               'h_admin_delete_event',        'admin'],
];

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'OPTIONS') {          // предзапрос CORS
    api_no_content();
}

$path = api_path();
$matched = null;
$allowed = [];
foreach ($routes as [$rMethod, $regex, $handler, $access]) {
    if (preg_match($regex, $path, $groups)) {
        if ($rMethod === $method) {
            $matched = [$handler, $access, $groups];
            break;
        }
        $allowed[] = $rMethod;
    }
}

if (!$matched) {
    if ($allowed) {
        header('Allow: ' . implode(', ', array_unique($allowed)));
        api_error('method_not_allowed', 'Метод не поддерживается для этого адреса.', 405);
    }
    api_error('not_found', 'Маршрут не найден.', 404);
}

[$handler, $access, $groups] = $matched;
$db = getDB();
$user = null;

if ($access !== 'public') {
    $user = api_current_user($db);
    if (!$user) {
        header('WWW-Authenticate: Bearer');
        api_error('unauthorized', 'Нужен токен: заголовок Authorization: Bearer <token>.', 401);
    }
    $isAdmin = (int)$user['role_id'] === 1;
    if ($access === 'admin' && !$isAdmin) {
        api_error('forbidden', 'Только для администратора.', 403);
    }
    if ($access === 'volunteer' && $isAdmin) {
        api_error('forbidden', 'Этот метод доступен только волонтёрам.', 403);
    }
}

$handler($db, $groups, $user);

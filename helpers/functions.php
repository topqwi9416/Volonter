<?php
/**
 * Общие функции: пути, экранирование, flash-сообщения, CSRF, доступ,
 * даты, пагинация, места на мероприятиях.
 */

// ---------- Пути ----------
// BASE_URL определяется автоматически, проект можно класть в любую папку сайта
if (!defined('BASE_URL')) {
    $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    define('BASE_URL', rtrim(dirname(dirname($script)), '/'));
}

function url(string $path = ''): string
{
    return BASE_URL . '/' . ltrim($path, '/');
}

function page_url(string $page): string
{
    return url('pages/' . ltrim($page, '/'));
}

function redirect(string $page): void
{
    header('Location: ' . page_url($page));
    exit;
}

// ---------- Вывод ----------
function e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** «Тестов Тест Тестович» → «Тестов Т.» (для публичных отзывов) */
function short_name(string $fio): string
{
    $parts = preg_split('/\s+/u', trim($fio));
    if (count($parts) < 2) {
        return $parts[0] ?? '';
    }
    return $parts[0] . ' ' . mb_substr($parts[1], 0, 1) . '.';
}

/** Склонение: plural(5, 'место', 'места', 'мест') */
function plural(int $n, string $one, string $few, string $many): string
{
    $n = abs($n) % 100;
    $n1 = $n % 10;
    if ($n > 10 && $n < 20) return $many;
    if ($n1 > 1 && $n1 < 5) return $few;
    if ($n1 === 1) return $one;
    return $many;
}

// ---------- Flash-сообщения ----------
function set_flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function get_flash(): array
{
    $flash = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $flash;
}

// ---------- CSRF ----------
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

/** Вызывать в начале обработки любого POST-запроса */
function csrf_verify(): void
{
    $sent = $_POST['csrf'] ?? '';
    if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
        http_response_code(403);
        die('Недействительный токен формы. Вернитесь назад, обновите страницу и повторите действие.');
    }
}

// ---------- Доступ ----------
function is_logged_in(): bool
{
    return !empty($_SESSION['user_id']);
}

function is_admin(): bool
{
    return is_logged_in() && (int)($_SESSION['role_id'] ?? 0) === 1;
}

function require_login(): void
{
    if (!is_logged_in()) {
        set_flash('info', 'Для этого действия нужно войти в аккаунт.');
        redirect('auth.php');
    }
}

function require_admin(): void
{
    require_login();
    if (!is_admin()) {
        http_response_code(403);
        set_flash('error', 'Доступ только для администратора.');
        redirect('index.php');
    }
}

// ---------- Даты ----------
const MONTHS_RU = ['', 'января', 'февраля', 'марта', 'апреля', 'мая', 'июня',
                   'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];

/** '2027-01-17' → '17 января 2027' */
function format_date(?string $ymd): string
{
    $d = $ymd ? DateTime::createFromFormat('Y-m-d', $ymd) : false;
    if (!$d) {
        return '—';
    }
    return (int)$d->format('j') . ' ' . MONTHS_RU[(int)$d->format('n')] . ' ' . $d->format('Y');
}

/** '11:00:00' → '11:00' */
function format_time(?string $t): string
{
    return $t ? substr($t, 0, 5) : '';
}

/** Принимает 'ГГГГ-ММ-ДД' или 'ДД.ММ.ГГГГ', возвращает 'ГГГГ-ММ-ДД' или null */
function parse_date(string $input): ?string
{
    $input = trim($input);
    foreach (['Y-m-d', 'd.m.Y'] as $format) {
        $d = DateTime::createFromFormat($format, $input);
        $errors = DateTime::getLastErrors();
        if ($d && (!$errors || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
            return $d->format('Y-m-d');
        }
    }
    return null;
}

/** 'ЧЧ:ММ' → 'ЧЧ:ММ:00' или null */
function parse_time(string $input): ?string
{
    return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', trim($input)) ? trim($input) . ':00' : null;
}

// ---------- Справочники ----------
function get_statuses(PDO $db): array
{
    return $db->query("SELECT id_status, name_status FROM statuses ORDER BY id_status")
              ->fetchAll(PDO::FETCH_KEY_PAIR);
}

function get_categories(PDO $db): array
{
    return $db->query("SELECT id_category, name_category, icon FROM categories ORDER BY id_category")
              ->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
}

// ---------- Места ----------
/**
 * SQL-подзапрос: сколько мест занято на мероприятии.
 * Занимают место заявки «Новая», «Одобрена» и «Участие завершено» (не «Отклонена»).
 */
const SQL_TAKEN = "(SELECT COUNT(*) FROM applications a WHERE a.event_id = e.id_event AND a.status_id <> 3)";

// ---------- Пагинация ----------
const PER_PAGE = 6;

/** Возвращает [текущая страница, всего страниц, смещение] */
function paginate(int $total, int $perPage = PER_PAGE): array
{
    $pages = max(1, (int)ceil($total / $perPage));
    $page  = min(max(1, (int)($_GET['page'] ?? 1)), $pages);
    return [$page, $pages, ($page - 1) * $perPage];
}

/** $query — остальные параметры адресной строки (фильтры), которые нужно сохранить */
function render_pagination(int $page, int $pages, string $base, array $query = []): string
{
    if ($pages <= 1) {
        return '';
    }
    $link = function (int $p) use ($base, $query): string {
        return e($base . '?' . http_build_query($query + ['page' => $p]));
    };
    $html = '<nav class="pagination" aria-label="Страницы">';
    if ($page > 1) {
        $html .= '<a href="' . $link($page - 1) . '">&laquo;</a>';
    }
    for ($i = 1; $i <= $pages; $i++) {
        $html .= '<a' . ($i === $page ? ' class="active"' : '') . ' href="' . $link($i) . '">' . $i . '</a>';
    }
    if ($page < $pages) {
        $html .= '<a href="' . $link($page + 1) . '">&raquo;</a>';
    }
    return $html . '</nav>';
}

// ---------- Звёзды ----------
function render_stars(int $n): string
{
    $n = max(0, min(5, $n));
    return str_repeat('★', $n) . str_repeat('☆', 5 - $n);
}

// ---------- Карточка мероприятия (используется на главной и в каталоге) ----------
/** Ожидает поля: id_event, title, city, event_date, event_time, places, taken, name_category, icon */
function render_event_card(array $ev): string
{
    $left = max(0, (int)$ev['places'] - (int)$ev['taken']);
    $seats = $left > 0
        ? 'Осталось ' . $left . ' ' . plural($left, 'место', 'места', 'мест')
        : 'Мест нет';
    $href = e(page_url('event.php?id=' . (int)$ev['id_event']));

    return '
    <article class="event-card">
        <span class="badge">' . e($ev['icon']) . ' ' . e($ev['name_category']) . '</span>
        <h3 class="event-card-title"><a href="' . $href . '">' . e($ev['title']) . '</a></h3>
        <ul class="event-meta">
            <li><span>📅</span> ' . e(format_date($ev['event_date'])) . ', ' . e(format_time($ev['event_time'])) . '</li>
            <li><span>📍</span> ' . e($ev['city']) . '</li>
        </ul>
        <div class="event-card-foot">
            <span class="seats' . ($left === 0 ? ' seats-none' : '') . '">' . e($seats) . '</span>
            <a class="btn btn-primary btn-sm" href="' . $href . '">Подробнее</a>
        </div>
    </article>';
}

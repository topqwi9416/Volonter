<?php
require_once __DIR__ . '/../helpers/db.php';

$db    = getDB();
$today = date('Y-m-d');

$pageTitle   = 'Мероприятия';
$breadcrumbs = [['Главная', page_url('index.php')], ['Мероприятия', null]];

$categories = get_categories($db);
$stmt = $db->prepare("SELECT DISTINCT city FROM events WHERE event_date >= :t ORDER BY city");
$stmt->execute([':t' => $today]);
$cities = $stmt->fetchAll(PDO::FETCH_COLUMN);

// ---------- Фильтры ----------
$q        = trim((string)($_GET['q'] ?? ''));
$category = (int)($_GET['category'] ?? 0);
$city     = trim((string)($_GET['city'] ?? ''));

$where  = ["e.event_date >= :today"];
$params = [':today' => $today];
$query  = [];   // что сохранять в ссылках пагинации

if ($q !== '') {
    $like = '%' . addcslashes(mb_substr($q, 0, 100), '%_\\') . '%';
    $where[] = "(e.title LIKE :q1 OR e.description LIKE :q2)";
    $params[':q1'] = $like;
    $params[':q2'] = $like;
    $query['q'] = $q;
}
if ($category > 0 && isset($categories[$category])) {
    $where[] = "e.category_id = :cat";
    $params[':cat'] = $category;
    $query['category'] = $category;
} else {
    $category = 0;
}
if ($city !== '' && in_array($city, $cities, true)) {
    $where[] = "e.city = :city";
    $params[':city'] = $city;
    $query['city'] = $city;
} else {
    $city = '';
}
$whereSql = implode(' AND ', $where);

// ---------- Данные ----------
$stmt = $db->prepare("SELECT COUNT(*) FROM events e WHERE $whereSql");
$stmt->execute($params);
$total = (int)$stmt->fetchColumn();

[$page, $pages, $offset] = paginate($total);
$limit = PER_PAGE;

$stmt = $db->prepare("
    SELECT e.*, c.name_category, c.icon, " . SQL_TAKEN . " AS taken
    FROM events e
    JOIN categories c ON c.id_category = e.category_id
    WHERE $whereSql
    ORDER BY e.event_date, e.event_time
    LIMIT $limit OFFSET $offset
");
$stmt->execute($params);
$events = $stmt->fetchAll();

ob_start();
?>
<h1 class="page-title">Волонтёрские мероприятия</h1>

<form class="filter-bar" method="get">
    <div class="filter-field filter-grow">
        <label for="q">Поиск</label>
        <input type="search" id="q" name="q" value="<?= e($q) ?>" placeholder="Название или описание">
    </div>
    <div class="filter-field">
        <label for="category">Направление</label>
        <select id="category" name="category">
            <option value="">Любое</option>
            <?php foreach ($categories as $id => $c): ?>
                <option value="<?= (int)$id ?>"<?= $category === (int)$id ? ' selected' : '' ?>><?= e($c['icon'] . ' ' . $c['name_category']) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="filter-field">
        <label for="city">Город</label>
        <select id="city" name="city">
            <option value="">Любой</option>
            <?php foreach ($cities as $c): ?>
                <option value="<?= e($c) ?>"<?= $city === $c ? ' selected' : '' ?>><?= e($c) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <button type="submit" class="btn btn-primary">Найти</button>
    <?php if ($query): ?>
        <a class="btn btn-ghost" href="<?= e(page_url('events.php')) ?>">Сбросить</a>
    <?php endif; ?>
</form>

<p class="result-count">Найдено: <strong><?= $total ?></strong> <?= plural($total, 'мероприятие', 'мероприятия', 'мероприятий') ?></p>

<?php if (!$events): ?>
    <div class="alert alert-info">По вашему запросу ничего не найдено. Попробуйте изменить фильтры.</div>
<?php else: ?>
    <div class="event-grid">
        <?php foreach ($events as $ev): ?>
            <?= render_event_card($ev) ?>
        <?php endforeach; ?>
    </div>
    <?= render_pagination($page, $pages, page_url('events.php'), $query) ?>
<?php endif; ?>
<?php
$content = ob_get_clean();
require __DIR__ . '/layout.php';

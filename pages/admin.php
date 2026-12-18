<?php
require_once __DIR__ . '/../helpers/db.php';
require_admin();

$db = getDB();
$statuses = get_statuses($db);

$pageTitle   = 'Заявки волонтёров';
$breadcrumbs = [['Главная', page_url('index.php')], ['Заявки волонтёров', null]];

// ---------- Обработка действий ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $app_id = (int)($_POST['application_id'] ?? 0);

    // Возврат на ту же страницу списка с тем же фильтром
    $backQuery = [];
    if (!empty($_POST['filter']))  { $backQuery['status'] = (int)$_POST['filter']; }
    if (!empty($_POST['page']))    { $backQuery['page']   = (int)$_POST['page']; }
    $back = 'admin.php' . ($backQuery ? '?' . http_build_query($backQuery) : '');

    try {
        if (isset($_POST['update_status'])) {
            $new = (int)($_POST['status_id'] ?? 0);

            $stmt = $db->prepare("
                SELECT ap.status_id, ap.event_id, e.places,
                       (SELECT COUNT(*) FROM reviews rv WHERE rv.application_id = ap.id_application) AS has_review
                FROM applications ap JOIN events e ON e.id_event = ap.event_id
                WHERE ap.id_application = :id
            ");
            $stmt->execute([':id' => $app_id]);
            $app = $stmt->fetch();

            if (!$app) {
                set_flash('error', 'Заявка не найдена.');
            } elseif (!isset($statuses[$new])) {
                set_flash('error', 'Выбран несуществующий статус.');
            } elseif ((int)$app['has_review'] > 0 && $new !== 4) {
                set_flash('error', "К заявке №{$app_id} уже оставлен отзыв — статус нельзя изменить.");
            } else {
                $blocked = false;
                // Возвращаем отклонённую заявку в работу — нужно свободное место
                if ((int)$app['status_id'] === 3 && $new !== 3) {
                    $stmt = $db->prepare("SELECT COUNT(*) FROM applications WHERE event_id = :e AND status_id <> 3");
                    $stmt->execute([':e' => $app['event_id']]);
                    if ((int)$stmt->fetchColumn() >= (int)$app['places']) {
                        set_flash('error', 'На это мероприятие уже нет свободных мест.');
                        $blocked = true;
                    }
                }
                if (!$blocked) {
                    $stmt = $db->prepare("UPDATE applications SET status_id = :s WHERE id_application = :id");
                    $stmt->execute([':s' => $new, ':id' => $app_id]);
                    set_flash('success', "Статус заявки №{$app_id}: «{$statuses[$new]}».");
                }
            }
        } elseif (isset($_POST['delete_application'])) {
            // Отзыв удалится каскадом
            $stmt = $db->prepare("DELETE FROM applications WHERE id_application = :id");
            $stmt->execute([':id' => $app_id]);
            set_flash('success', "Заявка №{$app_id} удалена.");
        }
    } catch (PDOException $e) {
        error_log('admin: ' . $e->getMessage());
        set_flash('error', 'Не удалось выполнить действие. Попробуйте позже.');
    }

    redirect($back);
}

// ---------- Статистика ----------
$counts = $db->query("SELECT status_id, COUNT(*) FROM applications GROUP BY status_id")
             ->fetchAll(PDO::FETCH_KEY_PAIR);
$totalAll = array_sum($counts);

// ---------- Фильтр по статусу ----------
$filter = (int)($_GET['status'] ?? 0);
if (!isset($statuses[$filter])) {
    $filter = 0;
}
$total = $filter ? (int)($counts[$filter] ?? 0) : (int)$totalAll;

[$page, $pages, $offset] = paginate($total);
$limit = PER_PAGE;

$sql = "
    SELECT ap.id_application, ap.status_id, ap.message, ap.created_at, s.name_status,
           u.fio, u.phone, u.email,
           e.title, e.event_date, e.city,
           rv.comment, rv.stars
    FROM applications ap
    JOIN statuses s ON s.id_status = ap.status_id
    JOIN users    u ON u.id_user   = ap.user_id
    JOIN events   e ON e.id_event  = ap.event_id
    LEFT JOIN reviews rv ON rv.application_id = ap.id_application
";
$params = [];
if ($filter) {
    $sql .= " WHERE ap.status_id = :f";
    $params[':f'] = $filter;
}
$sql .= " ORDER BY ap.id_application DESC LIMIT $limit OFFSET $offset";
$stmt = $db->prepare($sql);
$stmt->execute($params);
$apps = $stmt->fetchAll();

$statClass = [1 => 'stat-new', 2 => 'stat-approved', 3 => 'stat-rejected', 4 => 'stat-done'];

ob_start();
?>
<h1 class="page-title">Заявки волонтёров</h1>

<div class="stats-grid">
    <div class="stat-card stat-total">
        <div class="stat-number"><?= (int)$totalAll ?></div>
        <div class="stat-label">Всего заявок</div>
    </div>
    <?php foreach ($statuses as $id => $name): ?>
        <div class="stat-card <?= e($statClass[$id] ?? '') ?>">
            <div class="stat-number"><?= (int)($counts[$id] ?? 0) ?></div>
            <div class="stat-label"><?= e($name) ?></div>
        </div>
    <?php endforeach; ?>
</div>

<div class="chips">
    <a class="chip<?= $filter === 0 ? ' active' : '' ?>" href="<?= e(page_url('admin.php')) ?>">Все</a>
    <?php foreach ($statuses as $id => $name): ?>
        <a class="chip<?= $filter === (int)$id ? ' active' : '' ?>" href="<?= e(page_url('admin.php?status=' . (int)$id)) ?>"><?= e($name) ?></a>
    <?php endforeach; ?>
</div>

<?php if (!$apps): ?>
    <div class="alert alert-info">Заявок нет.</div>
<?php else: ?>
    <div class="card-grid">
        <?php foreach ($apps as $a): ?>
            <article class="info-card">
                <h2 class="info-card-title">№<?= (int)$a['id_application'] ?> · <?= e($a['title']) ?></h2>

                <div class="info-row info-row-block">
                    <span>Волонтёр</span>
                    <span><?= e($a['fio']) ?><br><small class="muted"><?= e($a['phone']) ?> · <?= e($a['email']) ?></small></span>
                </div>
                <div class="info-row"><span>Статус</span><span class="status status-<?= (int)$a['status_id'] ?>"><?= e($a['name_status']) ?></span></div>
                <div class="info-row"><span>Дата</span><span><?= e(format_date($a['event_date'])) ?>, <?= e($a['city']) ?></span></div>
                <?php if ($a['message'] !== null && $a['message'] !== ''): ?>
                    <div class="info-row info-row-block"><span>Сообщение</span><span>«<?= e($a['message']) ?>»</span></div>
                <?php endif; ?>
                <?php if ($a['comment'] !== null): ?>
                    <div class="info-row info-row-block">
                        <span>Отзыв</span>
                        <span><span class="stars"><?= e(render_stars((int)$a['stars'])) ?></span><br><?= e($a['comment']) ?></span>
                    </div>
                <?php endif; ?>

                <form class="info-actions" method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="application_id" value="<?= (int)$a['id_application'] ?>">
                    <input type="hidden" name="page" value="<?= (int)$page ?>">
                    <input type="hidden" name="filter" value="<?= (int)$filter ?>">
                    <select name="status_id" aria-label="Статус заявки №<?= (int)$a['id_application'] ?>">
                        <?php foreach ($statuses as $id => $name): ?>
                            <option value="<?= (int)$id ?>"<?= (int)$id === (int)$a['status_id'] ? ' selected' : '' ?>><?= e($name) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" name="update_status" class="btn btn-primary btn-sm">Сохранить</button>
                    <button type="submit" name="delete_application" class="btn btn-danger btn-sm"
                            data-confirm="Удалить заявку №<?= (int)$a['id_application'] ?> вместе с отзывом?">Удалить</button>
                </form>
            </article>
        <?php endforeach; ?>
    </div>
    <?= render_pagination($page, $pages, page_url('admin.php'), $filter ? ['status' => $filter] : []) ?>
<?php endif; ?>
<?php
$content = ob_get_clean();
require __DIR__ . '/layout.php';

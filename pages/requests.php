<?php
require_once __DIR__ . '/../helpers/db.php';
require_login();

if (is_admin()) {
    redirect('admin.php');
}

$db  = getDB();
$uid = (int)$_SESSION['user_id'];

$pageTitle   = 'Мои заявки';
$breadcrumbs = [['Главная', page_url('index.php')], ['Мои заявки', null]];

// ---------- Отмена заявки (только пока она «Новая») ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancel'])) {
    csrf_verify();
    $app_id = (int)($_POST['application_id'] ?? 0);

    $stmt = $db->prepare("DELETE FROM applications WHERE id_application = :id AND user_id = :u AND status_id = 1");
    $stmt->execute([':id' => $app_id, ':u' => $uid]);

    if ($stmt->rowCount() > 0) {
        set_flash('success', 'Заявка отменена.');
    } else {
        set_flash('error', 'Отменить можно только новую заявку.');
    }
    redirect('requests.php');
}

$stmt = $db->prepare("SELECT COUNT(*) FROM applications WHERE user_id = :u");
$stmt->execute([':u' => $uid]);
[$page, $pages, $offset] = paginate((int)$stmt->fetchColumn());
$limit = PER_PAGE;

$stmt = $db->prepare("
    SELECT ap.id_application, ap.status_id, ap.message, s.name_status,
           e.id_event, e.title, e.city, e.event_date, e.event_time,
           c.name_category, c.icon,
           rv.comment, rv.stars
    FROM applications ap
    JOIN statuses   s ON s.id_status   = ap.status_id
    JOIN events     e ON e.id_event    = ap.event_id
    JOIN categories c ON c.id_category = e.category_id
    LEFT JOIN reviews rv ON rv.application_id = ap.id_application
    WHERE ap.user_id = :u
    ORDER BY ap.id_application DESC
    LIMIT $limit OFFSET $offset
");
$stmt->execute([':u' => $uid]);
$apps = $stmt->fetchAll();

ob_start();
?>
<h1 class="page-title">Мои заявки</h1>

<?php if (!$apps): ?>
    <div class="alert alert-info">Вы пока не откликались на мероприятия.</div>
    <a class="btn btn-primary" href="<?= e(page_url('events.php')) ?>">Найти мероприятие</a>
<?php else: ?>
    <div class="card-grid">
        <?php foreach ($apps as $a): ?>
            <article class="info-card">
                <span class="badge"><?= e($a['icon']) ?> <?= e($a['name_category']) ?></span>
                <h2 class="info-card-title"><a href="<?= e(page_url('event.php?id=' . (int)$a['id_event'])) ?>"><?= e($a['title']) ?></a></h2>

                <div class="info-row"><span>Статус</span><span class="status status-<?= (int)$a['status_id'] ?>"><?= e($a['name_status']) ?></span></div>
                <div class="info-row"><span>Дата</span><span><?= e(format_date($a['event_date'])) ?>, <?= e(format_time($a['event_time'])) ?></span></div>
                <div class="info-row"><span>Город</span><span><?= e($a['city']) ?></span></div>

                <div class="info-row info-row-block">
                    <span>Отзыв</span>
                    <span>
                        <?php if ($a['comment'] !== null): ?>
                            <span class="stars"><?= e(render_stars((int)$a['stars'])) ?></span><br>
                            <?= e($a['comment']) ?>
                        <?php elseif ((int)$a['status_id'] === 4): ?>
                            <a class="btn btn-accent btn-sm" href="<?= e(page_url('review.php?id=' . (int)$a['id_application'])) ?>">Оставить отзыв</a>
                        <?php else: ?>
                            <span class="muted">после завершения участия</span>
                        <?php endif; ?>
                    </span>
                </div>

                <?php if ((int)$a['status_id'] === 1): ?>
                    <form class="info-actions" method="post">
                        <?= csrf_field() ?>
                        <input type="hidden" name="application_id" value="<?= (int)$a['id_application'] ?>">
                        <button type="submit" name="cancel" class="btn btn-ghost btn-sm"
                                data-confirm="Отменить заявку на «<?= e($a['title']) ?>»?">Отменить заявку</button>
                    </form>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </div>
    <?= render_pagination($page, $pages, page_url('requests.php')) ?>
<?php endif; ?>
<?php
$content = ob_get_clean();
require __DIR__ . '/layout.php';

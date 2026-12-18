<?php
require_once __DIR__ . '/../helpers/db.php';
require_admin();

$db    = getDB();
$today = date('Y-m-d');

$pageTitle   = 'Управление мероприятиями';
$breadcrumbs = [['Главная', page_url('index.php')], ['Управление мероприятиями', null]];

// ---------- Удаление мероприятия (заявки и отзывы удаляются каскадом) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_event'])) {
    csrf_verify();
    $id = (int)($_POST['event_id'] ?? 0);
    try {
        $stmt = $db->prepare("DELETE FROM events WHERE id_event = :id");
        $stmt->execute([':id' => $id]);
        set_flash('success', 'Мероприятие удалено.');
    } catch (PDOException $e) {
        error_log('admin_events delete: ' . $e->getMessage());
        set_flash('error', 'Не удалось удалить мероприятие.');
    }
    redirect('admin_events.php' . (!empty($_POST['page']) ? '?page=' . (int)$_POST['page'] : ''));
}

$total = (int)$db->query("SELECT COUNT(*) FROM events")->fetchColumn();
[$page, $pages, $offset] = paginate($total, 10);

$events = $db->query("
    SELECT e.*, c.name_category, c.icon,
           " . SQL_TAKEN . " AS taken,
           (SELECT COUNT(*) FROM applications a2 WHERE a2.event_id = e.id_event) AS apps_cnt
    FROM events e
    JOIN categories c ON c.id_category = e.category_id
    ORDER BY e.event_date DESC, e.event_time DESC
    LIMIT 10 OFFSET " . (int)$offset
)->fetchAll();

ob_start();
?>
<div class="page-head">
    <h1 class="page-title">Управление мероприятиями</h1>
    <a class="btn btn-primary" href="<?= e(page_url('admin_event_form.php')) ?>">+ Добавить мероприятие</a>
</div>

<?php if (!$events): ?>
    <div class="alert alert-info">Мероприятий пока нет.</div>
<?php else: ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th>Мероприятие</th>
                    <th>Дата</th>
                    <th>Город</th>
                    <th>Места</th>
                    <th>Заявок</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($events as $ev): ?>
                <tr>
                    <td>
                        <a href="<?= e(page_url('event.php?id=' . (int)$ev['id_event'])) ?>"><strong><?= e($ev['title']) ?></strong></a><br>
                        <small class="muted"><?= e($ev['icon']) ?> <?= e($ev['name_category']) ?></small>
                    </td>
                    <td>
                        <?= e(format_date($ev['event_date'])) ?><br>
                        <small class="muted"><?= e(format_time($ev['event_time'])) ?><?= $ev['event_date'] < $today ? ' · прошло' : '' ?></small>
                    </td>
                    <td><?= e($ev['city']) ?></td>
                    <td><?= (int)$ev['taken'] ?> / <?= (int)$ev['places'] ?></td>
                    <td><?= (int)$ev['apps_cnt'] ?></td>
                    <td class="table-actions">
                        <a class="btn btn-ghost btn-sm" href="<?= e(page_url('admin_event_form.php?id=' . (int)$ev['id_event'])) ?>">Изменить</a>
                        <form method="post">
                            <?= csrf_field() ?>
                            <input type="hidden" name="event_id" value="<?= (int)$ev['id_event'] ?>">
                            <input type="hidden" name="page" value="<?= (int)$page ?>">
                            <button type="submit" name="delete_event" class="btn btn-danger btn-sm"
                                    data-confirm="Удалить «<?= e($ev['title']) ?>»? Заявки волонтёров и отзывы тоже будут удалены.">Удалить</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?= render_pagination($page, $pages, page_url('admin_events.php')) ?>
<?php endif; ?>
<?php
$content = ob_get_clean();
require __DIR__ . '/layout.php';

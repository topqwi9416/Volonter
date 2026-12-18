<?php
require_once __DIR__ . '/../helpers/db.php';

$db    = getDB();
$today = date('Y-m-d');
$id    = (int)($_GET['id'] ?? $_POST['event_id'] ?? 0);

function load_event(PDO $db, int $id): ?array
{
    $stmt = $db->prepare("
        SELECT e.*, c.name_category, c.icon, " . SQL_TAKEN . " AS taken
        FROM events e
        JOIN categories c ON c.id_category = e.category_id
        WHERE e.id_event = :id
    ");
    $stmt->execute([':id' => $id]);
    return $stmt->fetch() ?: null;
}

$event = load_event($db, $id);
if (!$event) {
    set_flash('error', 'Мероприятие не найдено.');
    redirect('events.php');
}

$isPast = $event['event_date'] < $today;
$errors = [];
$message = '';

// ---------- Отклик на мероприятие ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    require_login();

    $self = 'event.php?id=' . $id;

    if (is_admin()) {
        set_flash('error', 'Администратор не может откликаться на мероприятия.');
        redirect($self);
    }
    if ($isPast) {
        set_flash('error', 'Это мероприятие уже прошло.');
        redirect($self);
    }

    $message = trim((string)($_POST['message'] ?? ''));
    if (mb_strlen($message) > 255) {
        $errors['message'] = 'Сообщение не должно быть длиннее 255 символов.';
    }

    if (!$errors) {
        try {
            $db->beginTransaction();

            // Блокируем строку мероприятия, чтобы два отклика не заняли последнее место одновременно
            $stmt = $db->prepare("SELECT places FROM events WHERE id_event = :id FOR UPDATE");
            $stmt->execute([':id' => $id]);
            $places = (int)$stmt->fetchColumn();

            $stmt = $db->prepare("SELECT COUNT(*) FROM applications WHERE event_id = :id AND status_id <> 3");
            $stmt->execute([':id' => $id]);
            $taken = (int)$stmt->fetchColumn();

            if ($taken >= $places) {
                $db->rollBack();
                set_flash('error', 'К сожалению, свободных мест не осталось.');
                redirect($self);
            }

            $stmt = $db->prepare("
                INSERT INTO applications (user_id, event_id, status_id, message)
                VALUES (:u, :e, 1, :m)
            ");
            $stmt->execute([
                ':u' => $_SESSION['user_id'],
                ':e' => $id,
                ':m' => $message !== '' ? $message : null,
            ]);
            $db->commit();

            set_flash('success', 'Заявка отправлена! Следите за её статусом в разделе «Мои заявки».');
            redirect($self);
        } catch (PDOException $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if (($e->errorInfo[1] ?? 0) === 1062) {
                set_flash('info', 'Вы уже откликались на это мероприятие.');
                redirect($self);
            }
            error_log('event apply: ' . $e->getMessage());
            $errors['general'] = 'Не удалось отправить заявку. Попробуйте позже.';
        }
    }
    $event = load_event($db, $id);   // данные могли измениться
}

// ---------- Заявка текущего пользователя ----------
$myApp = null;
if (is_logged_in() && !is_admin()) {
    $stmt = $db->prepare("
        SELECT ap.id_application, ap.status_id, s.name_status
        FROM applications ap JOIN statuses s ON s.id_status = ap.status_id
        WHERE ap.user_id = :u AND ap.event_id = :e
    ");
    $stmt->execute([':u' => $_SESSION['user_id'], ':e' => $id]);
    $myApp = $stmt->fetch() ?: null;
}

// ---------- Отзывы ----------
$stmt = $db->prepare("
    SELECT rv.comment, rv.stars, u.fio
    FROM reviews rv
    JOIN applications ap ON ap.id_application = rv.application_id
    JOIN users u ON u.id_user = ap.user_id
    WHERE ap.event_id = :e
    ORDER BY rv.id_review DESC
");
$stmt->execute([':e' => $id]);
$reviews = $stmt->fetchAll();
$avg = $reviews ? array_sum(array_column($reviews, 'stars')) / count($reviews) : 0;

$left = max(0, (int)$event['places'] - (int)$event['taken']);
$pct  = $event['places'] > 0 ? min(100, round($event['taken'] / $event['places'] * 100)) : 100;

$pageTitle   = $event['title'];
$breadcrumbs = [['Главная', page_url('index.php')], ['Мероприятия', page_url('events.php')], [$event['title'], null]];

ob_start();
?>
<div class="event-layout">
    <article class="event-main">
        <span class="badge"><?= e($event['icon']) ?> <?= e($event['name_category']) ?></span>
        <h1 class="page-title"><?= e($event['title']) ?></h1>

        <ul class="event-facts">
            <li><span>📅</span><div><strong>Когда</strong><?= e(format_date($event['event_date'])) ?>, <?= e(format_time($event['event_time'])) ?></div></li>
            <li><span>📍</span><div><strong>Где</strong><?= e($event['city']) ?>, <?= e($event['address']) ?></div></li>
            <li><span>👥</span><div><strong>Нужно волонтёров</strong><?= (int)$event['places'] ?></div></li>
        </ul>

        <h2 class="section-title">О мероприятии</h2>
        <div class="event-description"><?= nl2br(e($event['description'])) ?></div>

        <h2 class="section-title">Отзывы участников</h2>
        <?php if ($reviews): ?>
            <p class="result-count">Средняя оценка: <strong><?= number_format($avg, 1, ',', '') ?></strong>
                <span class="stars"><?= e(render_stars((int)round($avg))) ?></span> (<?= count($reviews) ?>)</p>
            <div class="review-list">
                <?php foreach ($reviews as $r): ?>
                    <blockquote class="review-card">
                        <div class="stars"><?= e(render_stars((int)$r['stars'])) ?></div>
                        <p>«<?= e($r['comment']) ?>»</p>
                        <footer><strong><?= e(short_name($r['fio'])) ?></strong></footer>
                    </blockquote>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <p class="muted">Отзывов пока нет.</p>
        <?php endif; ?>
    </article>

    <aside class="event-aside">
        <div class="apply-card">
            <?php if (!$isPast): ?>
                <div class="seats-line">
                    <strong><?= $left > 0 ? $left : 0 ?></strong>
                    <span><?= $left > 0 ? plural($left, 'свободное место', 'свободных места', 'свободных мест') : 'мест нет' ?> из <?= (int)$event['places'] ?></span>
                </div>
                <div class="progress"><div class="progress-bar" style="width: <?= (int)$pct ?>%"></div></div>
            <?php endif; ?>

            <?php if (!empty($errors['general'])): ?>
                <div class="alert alert-error"><?= e($errors['general']) ?></div>
            <?php endif; ?>

            <?php if ($isPast): ?>
                <p class="apply-note">Это мероприятие уже прошло.</p>
                <a class="btn btn-primary btn-block" href="<?= e(page_url('events.php')) ?>">Найти другие</a>

            <?php elseif (!is_logged_in()): ?>
                <p class="apply-note">Чтобы откликнуться, войдите в аккаунт или зарегистрируйтесь.</p>
                <a class="btn btn-primary btn-block" href="<?= e(page_url('auth.php')) ?>">Войти</a>
                <a class="btn btn-ghost btn-block" href="<?= e(page_url('register.php')) ?>">Стать волонтёром</a>

            <?php elseif (is_admin()): ?>
                <p class="apply-note">Вы вошли как администратор.</p>
                <a class="btn btn-primary btn-block" href="<?= e(page_url('admin_event_form.php?id=' . $id)) ?>">Редактировать</a>

            <?php elseif ($myApp): ?>
                <p class="apply-note">Вы уже откликнулись на это мероприятие.</p>
                <p class="apply-status"><span class="status status-<?= (int)$myApp['status_id'] ?>"><?= e($myApp['name_status']) ?></span></p>
                <a class="btn btn-ghost btn-block" href="<?= e(page_url('requests.php')) ?>">Мои заявки</a>

            <?php elseif ($left <= 0): ?>
                <p class="apply-note">К сожалению, все места уже заняты.</p>

            <?php else: ?>
                <form method="post" novalidate>
                    <?= csrf_field() ?>
                    <input type="hidden" name="event_id" value="<?= (int)$id ?>">
                    <div class="form-group">
                        <label for="message">Почему хотите участвовать? <small>(необязательно)</small></label>
                        <textarea id="message" name="message" rows="3" maxlength="255" data-counter="msg-counter"><?= e($message) ?></textarea>
                        <div class="char-counter"><span id="msg-counter"><?= mb_strlen($message) ?></span> / 255</div>
                        <?php if (isset($errors['message'])): ?><div class="field-error"><?= e($errors['message']) ?></div><?php endif; ?>
                    </div>
                    <button type="submit" class="btn btn-accent btn-block">Откликнуться</button>
                </form>
            <?php endif; ?>
        </div>
    </aside>
</div>
<?php
$content = ob_get_clean();
require __DIR__ . '/layout.php';

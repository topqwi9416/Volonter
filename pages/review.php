<?php
require_once __DIR__ . '/../helpers/db.php';
require_login();

$db  = getDB();
$uid = (int)$_SESSION['user_id'];

$app_id = (int)($_GET['id'] ?? $_POST['application_id'] ?? 0);

// Заявка должна принадлежать текущему пользователю
$stmt = $db->prepare("
    SELECT ap.id_application, ap.status_id, e.title, rv.id_review
    FROM applications ap
    JOIN events e ON e.id_event = ap.event_id
    LEFT JOIN reviews rv ON rv.application_id = ap.id_application
    WHERE ap.id_application = :id AND ap.user_id = :u
");
$stmt->execute([':id' => $app_id, ':u' => $uid]);
$app = $stmt->fetch();

if (!$app) {
    set_flash('error', 'Заявка не найдена.');
    redirect('requests.php');
}
if ((int)$app['status_id'] !== 4) {
    set_flash('error', 'Отзыв можно оставить только после завершения участия.');
    redirect('requests.php');
}
if ($app['id_review'] !== null) {
    set_flash('info', 'Вы уже оставили отзыв на это мероприятие.');
    redirect('requests.php');
}

$pageTitle   = 'Отзыв';
$breadcrumbs = [['Главная', page_url('index.php')], ['Мои заявки', page_url('requests.php')], ['Отзыв', null]];

$comment = '';
$stars   = 0;
$errors  = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $comment = trim($_POST['comment'] ?? '');
    $stars   = (int)($_POST['stars'] ?? 0);

    $len = mb_strlen($comment);
    if ($len < 3 || $len > 255) {
        $errors['comment'] = 'Отзыв должен содержать от 3 до 255 символов.';
    }
    if ($stars < 1 || $stars > 5) {
        $errors['stars'] = 'Поставьте оценку от 1 до 5 звёзд.';
    }

    if (!$errors) {
        try {
            $stmt = $db->prepare("INSERT INTO reviews (application_id, comment, stars) VALUES (:a, :c, :s)");
            $stmt->execute([':a' => $app_id, ':c' => $comment, ':s' => $stars]);
            set_flash('success', 'Спасибо за отзыв!');
            redirect('requests.php');
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? 0) === 1062) {
                set_flash('info', 'Вы уже оставили отзыв на это мероприятие.');
                redirect('requests.php');
            }
            error_log('review: ' . $e->getMessage());
            $errors['general'] = 'Не удалось сохранить отзыв. Попробуйте позже.';
        }
    }
}

ob_start();
?>
<div class="form-page">
    <h1 class="page-title">Отзыв об участии</h1>
    <p class="page-lead">Мероприятие: <strong><?= e($app['title']) ?></strong></p>

    <?php if (!empty($errors['general'])): ?>
        <div class="alert alert-error"><?= e($errors['general']) ?></div>
    <?php endif; ?>

    <form class="form-card" method="post" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="application_id" value="<?= (int)$app_id ?>">

        <div class="form-group">
            <label>Оценка</label>
            <div class="stars-rating" data-stars-input>
                <?php for ($i = 1; $i <= 5; $i++): ?>
                    <span class="star<?= $i <= $stars ? ' active' : '' ?>" data-value="<?= $i ?>">★</span>
                <?php endfor; ?>
            </div>
            <input type="hidden" name="stars" value="<?= (int)$stars ?>">
            <?php if (isset($errors['stars'])): ?><div class="field-error"><?= e($errors['stars']) ?></div><?php endif; ?>
        </div>

        <div class="form-group">
            <label for="comment">Ваш отзыв</label>
            <textarea id="comment" name="comment" rows="4" maxlength="255" data-counter="comment-counter"><?= e($comment) ?></textarea>
            <div class="char-counter"><span id="comment-counter"><?= mb_strlen($comment) ?></span> / 255</div>
            <?php if (isset($errors['comment'])): ?><div class="field-error"><?= e($errors['comment']) ?></div><?php endif; ?>
        </div>

        <button type="submit" class="btn btn-primary btn-block">Отправить отзыв</button>
        <a class="btn btn-ghost btn-block" href="<?= e(page_url('requests.php')) ?>">Отмена</a>
    </form>
</div>
<?php
$content = ob_get_clean();
require __DIR__ . '/layout.php';

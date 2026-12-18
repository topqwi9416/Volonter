<?php
require_once __DIR__ . '/../helpers/db.php';
require_admin();

$db = getDB();
$categories = get_categories($db);

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$event = null;
$taken = 0;

if ($id > 0) {
    $stmt = $db->prepare("SELECT e.*, " . SQL_TAKEN . " AS taken FROM events e WHERE e.id_event = :id");
    $stmt->execute([':id' => $id]);
    $event = $stmt->fetch();
    if (!$event) {
        set_flash('error', 'Мероприятие не найдено.');
        redirect('admin_events.php');
    }
    $taken = (int)$event['taken'];
}

$isEdit = $event !== null;
$pageTitle   = $isEdit ? 'Редактирование мероприятия' : 'Новое мероприятие';
$breadcrumbs = [['Главная', page_url('index.php')], ['Управление мероприятиями', page_url('admin_events.php')], [$pageTitle, null]];

$values = [
    'title'       => $event['title']       ?? '',
    'description' => $event['description'] ?? '',
    'category_id' => (int)($event['category_id'] ?? 0),
    'city'        => $event['city']        ?? '',
    'address'     => $event['address']     ?? '',
    'event_date'  => $event['event_date']  ?? '',
    'event_time'  => isset($event['event_time']) ? format_time($event['event_time']) : '',
    'places'      => $event['places']      ?? '',
];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $values = [
        'title'       => trim((string)($_POST['title'] ?? '')),
        'description' => trim((string)($_POST['description'] ?? '')),
        'category_id' => (int)($_POST['category_id'] ?? 0),
        'city'        => trim((string)($_POST['city'] ?? '')),
        'address'     => trim((string)($_POST['address'] ?? '')),
        'event_date'  => trim((string)($_POST['event_date'] ?? '')),
        'event_time'  => trim((string)($_POST['event_time'] ?? '')),
        'places'      => trim((string)($_POST['places'] ?? '')),
    ];

    if (mb_strlen($values['title']) < 3 || mb_strlen($values['title']) > 120) {
        $errors['title'] = 'Название: от 3 до 120 символов.';
    }
    if (mb_strlen($values['description']) < 10 || mb_strlen($values['description']) > 3000) {
        $errors['description'] = 'Описание: от 10 до 3000 символов.';
    }
    if (!isset($categories[$values['category_id']])) {
        $errors['category_id'] = 'Выберите направление.';
    }
    if (mb_strlen($values['city']) < 2 || mb_strlen($values['city']) > 60) {
        $errors['city'] = 'Город: от 2 до 60 символов.';
    }
    if (mb_strlen($values['address']) < 3 || mb_strlen($values['address']) > 150) {
        $errors['address'] = 'Адрес: от 3 до 150 символов.';
    }
    $dateSql = parse_date($values['event_date']);
    if ($dateSql === null) {
        $errors['event_date'] = 'Укажите существующую дату.';
    }
    $timeSql = parse_time($values['event_time']);
    if ($timeSql === null) {
        $errors['event_time'] = 'Укажите время в формате ЧЧ:ММ.';
    }
    $places = filter_var($values['places'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
    if ($places === false) {
        $errors['places'] = 'Количество мест: число от 1 до 1000.';
    } elseif ($isEdit && $places < $taken) {
        $errors['places'] = "Нельзя поставить меньше, чем уже занято ($taken).";
    }

    if (!$errors) {
        try {
            $data = [
                ':title' => $values['title'],
                ':descr' => $values['description'],
                ':cat'   => $values['category_id'],
                ':city'  => $values['city'],
                ':addr'  => $values['address'],
                ':date'  => $dateSql,
                ':time'  => $timeSql,
                ':places'=> $places,
            ];
            if ($isEdit) {
                $stmt = $db->prepare("
                    UPDATE events SET title=:title, description=:descr, category_id=:cat, city=:city,
                           address=:addr, event_date=:date, event_time=:time, places=:places
                    WHERE id_event=:id
                ");
                $stmt->execute($data + [':id' => $id]);
                set_flash('success', 'Мероприятие обновлено.');
            } else {
                $stmt = $db->prepare("
                    INSERT INTO events (title, description, category_id, city, address, event_date, event_time, places)
                    VALUES (:title, :descr, :cat, :city, :addr, :date, :time, :places)
                ");
                $stmt->execute($data);
                set_flash('success', 'Мероприятие добавлено.');
            }
            redirect('admin_events.php');
        } catch (PDOException $e) {
            error_log('admin_event_form: ' . $e->getMessage());
            $errors['general'] = 'Не удалось сохранить мероприятие. Попробуйте позже.';
        }
    }
}

$dateValue = $values['event_date'] !== '' ? (parse_date($values['event_date']) ?? '') : '';

ob_start();
?>
<div class="form-page form-page-wide">
    <h1 class="page-title"><?= e($pageTitle) ?></h1>

    <?php if (!empty($errors['general'])): ?>
        <div class="alert alert-error"><?= e($errors['general']) ?></div>
    <?php endif; ?>

    <form class="form-card" method="post" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= (int)$id ?>">

        <div class="form-group">
            <label for="title">Название</label>
            <input type="text" id="title" name="title" value="<?= e($values['title']) ?>" maxlength="120" required>
            <?php if (isset($errors['title'])): ?><div class="field-error"><?= e($errors['title']) ?></div><?php endif; ?>
        </div>

        <div class="form-group">
            <label for="category_id">Направление</label>
            <select id="category_id" name="category_id" required>
                <option value="">— выберите —</option>
                <?php foreach ($categories as $cid => $c): ?>
                    <option value="<?= (int)$cid ?>"<?= $values['category_id'] === (int)$cid ? ' selected' : '' ?>><?= e($c['icon'] . ' ' . $c['name_category']) ?></option>
                <?php endforeach; ?>
            </select>
            <?php if (isset($errors['category_id'])): ?><div class="field-error"><?= e($errors['category_id']) ?></div><?php endif; ?>
        </div>

        <div class="form-row">
            <div class="form-group">
                <label for="event_date">Дата</label>
                <input type="date" id="event_date" name="event_date" value="<?= e($dateValue) ?>" required>
                <?php if (isset($errors['event_date'])): ?><div class="field-error"><?= e($errors['event_date']) ?></div><?php endif; ?>
            </div>
            <div class="form-group">
                <label for="event_time">Время</label>
                <input type="time" id="event_time" name="event_time" value="<?= e($values['event_time']) ?>" required>
                <?php if (isset($errors['event_time'])): ?><div class="field-error"><?= e($errors['event_time']) ?></div><?php endif; ?>
            </div>
            <div class="form-group">
                <label for="places">Мест</label>
                <input type="number" id="places" name="places" value="<?= e($values['places']) ?>" min="1" max="1000" required>
                <?php if (isset($errors['places'])): ?><div class="field-error"><?= e($errors['places']) ?></div><?php endif; ?>
            </div>
        </div>

        <div class="form-row">
            <div class="form-group">
                <label for="city">Город</label>
                <input type="text" id="city" name="city" value="<?= e($values['city']) ?>" maxlength="60" required>
                <small class="field-hint">Для онлайн-мероприятий напишите «Онлайн»</small>
                <?php if (isset($errors['city'])): ?><div class="field-error"><?= e($errors['city']) ?></div><?php endif; ?>
            </div>
            <div class="form-group">
                <label for="address">Адрес / место</label>
                <input type="text" id="address" name="address" value="<?= e($values['address']) ?>" maxlength="150" required>
                <?php if (isset($errors['address'])): ?><div class="field-error"><?= e($errors['address']) ?></div><?php endif; ?>
            </div>
        </div>

        <div class="form-group">
            <label for="description">Описание</label>
            <textarea id="description" name="description" rows="6" maxlength="3000" required><?= e($values['description']) ?></textarea>
            <?php if (isset($errors['description'])): ?><div class="field-error"><?= e($errors['description']) ?></div><?php endif; ?>
        </div>

        <button type="submit" class="btn btn-primary btn-block"><?= $isEdit ? 'Сохранить изменения' : 'Добавить мероприятие' ?></button>
        <a class="btn btn-ghost btn-block" href="<?= e(page_url('admin_events.php')) ?>">Отмена</a>
    </form>
</div>
<?php
$content = ob_get_clean();
require __DIR__ . '/layout.php';

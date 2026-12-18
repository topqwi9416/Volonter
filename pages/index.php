<?php
require_once __DIR__ . '/../helpers/db.php';

$db    = getDB();
$today = date('Y-m-d');

$pageTitle = 'Волонтёрские мероприятия рядом с вами';
$fullWidth = true;

$categories = get_categories($db);
$cities = $db->prepare("SELECT DISTINCT city FROM events WHERE event_date >= :t ORDER BY city");
$cities->execute([':t' => $today]);
$cities = $cities->fetchAll(PDO::FETCH_COLUMN);

// Статистика
$stmt = $db->prepare("
    SELECT (SELECT COUNT(*) FROM events WHERE event_date >= :t) AS events_cnt,
           (SELECT COUNT(*) FROM users WHERE role_id = 2)        AS volunteers_cnt,
           (SELECT COUNT(*) FROM applications WHERE status_id = 4) AS done_cnt
");
$stmt->execute([':t' => $today]);
$stats = $stmt->fetch();

// Категории с количеством ближайших мероприятий
$stmt = $db->prepare("
    SELECT c.id_category, c.name_category, c.icon, COUNT(e.id_event) AS cnt
    FROM categories c
    LEFT JOIN events e ON e.category_id = c.id_category AND e.event_date >= :t
    GROUP BY c.id_category, c.name_category, c.icon
    ORDER BY c.id_category
");
$stmt->execute([':t' => $today]);
$catTiles = $stmt->fetchAll();

// Три ближайших мероприятия
$stmt = $db->prepare("
    SELECT e.*, c.name_category, c.icon, " . SQL_TAKEN . " AS taken
    FROM events e
    JOIN categories c ON c.id_category = e.category_id
    WHERE e.event_date >= :t
    ORDER BY e.event_date, e.event_time
    LIMIT 3
");
$stmt->execute([':t' => $today]);
$upcoming = $stmt->fetchAll();

// Последние отзывы
$reviews = $db->query("
    SELECT rv.comment, rv.stars, u.fio, e.title
    FROM reviews rv
    JOIN applications ap ON ap.id_application = rv.application_id
    JOIN users  u ON u.id_user  = ap.user_id
    JOIN events e ON e.id_event = ap.event_id
    ORDER BY rv.id_review DESC
    LIMIT 3
")->fetchAll();

// ---------- Фотогалерея ----------
// Показываются ВСЕ картинки из media/gallery/ (jpg, png, webp, gif, svg) по порядку имён.
// Чтобы заменить слайды своими фото — просто положите файлы в эту папку.
$galleryCaptions = [
    'gallery1.svg' => ['Помощь животным', 'Выгул, кормление и забота о подопечных приютов'],
    'gallery2.svg' => ['Экологические акции', 'Субботники, уборка парков и высадка деревьев'],
    'gallery3.svg' => ['Забота о пожилых', 'Чаепития, помощь по дому и тёплое общение'],
    'gallery4.svg' => ['Дети и образование', 'Праздники, квесты и занятия для ребят'],
    'gallery5.svg' => ['Спортивные события', 'Помощь на марафонах и городских забегах'],
    'gallery6.svg' => ['Социальная помощь', 'Сбор и передача вещей тем, кто в них нуждается'],
];
$gallery = [];
$galleryDir = __DIR__ . '/../media/gallery';
if (is_dir($galleryDir)) {
    $names = scandir($galleryDir) ?: [];
    natsort($names);
    foreach ($names as $name) {
        if (preg_match('/\.(jpe?g|png|webp|gif|svg)$/i', $name)) {
            $gallery[] = $name;
        }
    }
}

ob_start();
?>
<section class="hero">
    <div class="hero-inner">
        <h1>Найдите дело, которое делает мир добрее</h1>
        <p>Сотни волонтёрских мероприятий: от приютов для животных до экологических акций.
           Выберите то, что вам по душе, и откликнитесь за минуту.</p>

        <form class="search-bar" method="get" action="<?= e(page_url('events.php')) ?>">
            <div class="search-field">
                <label for="q">Чем хотите заняться?</label>
                <input type="search" id="q" name="q" placeholder="Например: приют, субботник">
            </div>
            <div class="search-field">
                <label for="category">Направление</label>
                <select id="category" name="category">
                    <option value="">Любое</option>
                    <?php foreach ($categories as $id => $c): ?>
                        <option value="<?= (int)$id ?>"><?= e($c['icon'] . ' ' . $c['name_category']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="search-field">
                <label for="city">Город</label>
                <select id="city" name="city">
                    <option value="">Любой</option>
                    <?php foreach ($cities as $city): ?>
                        <option value="<?= e($city) ?>"><?= e($city) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="btn btn-accent">Найти</button>
        </form>
    </div>
</section>

<div class="container">
    <section class="stats-strip">
        <div><strong><?= (int)$stats['events_cnt'] ?></strong><span>ближайших мероприятий</span></div>
        <div><strong><?= (int)$stats['volunteers_cnt'] ?></strong><span><?= plural((int)$stats['volunteers_cnt'], 'волонтёр', 'волонтёра', 'волонтёров') ?></span></div>
        <div><strong><?= (int)$stats['done_cnt'] ?></strong><span>завершённых участий</span></div>
    </section>

    <section class="section">
        <h2 class="section-title">Выберите направление</h2>
        <div class="category-grid">
            <?php foreach ($catTiles as $c): ?>
                <a class="category-tile" href="<?= e(page_url('events.php?category=' . (int)$c['id_category'])) ?>">
                    <span class="category-icon"><?= e($c['icon']) ?></span>
                    <span class="category-name"><?= e($c['name_category']) ?></span>
                    <span class="category-count"><?= (int)$c['cnt'] ?> <?= plural((int)$c['cnt'], 'мероприятие', 'мероприятия', 'мероприятий') ?></span>
                </a>
            <?php endforeach; ?>
        </div>
    </section>

    <section class="section">
        <div class="section-head">
            <h2 class="section-title">Ближайшие мероприятия</h2>
            <a href="<?= e(page_url('events.php')) ?>">Смотреть все &rarr;</a>
        </div>
        <?php if ($upcoming): ?>
            <div class="event-grid">
                <?php foreach ($upcoming as $ev): ?>
                    <?= render_event_card($ev) ?>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="alert alert-info">Скоро здесь появятся новые мероприятия.</div>
        <?php endif; ?>
    </section>

    <?php if ($gallery): ?>
    <section class="section">
        <h2 class="section-title">Фотогалерея добрых дел</h2>
        <div class="slider-container" data-slider>
            <div class="slider-wrapper">
                <?php foreach ($gallery as $i => $file): ?>
                    <div class="slide<?= $i === 0 ? ' active' : '' ?>">
                        <img src="<?= e(url('media/gallery/' . $file)) ?>" alt="Фото <?= $i + 1 ?>"<?= $i > 0 ? ' loading="lazy"' : '' ?>>
                        <?php if (isset($galleryCaptions[$file])): ?>
                            <div class="slide-caption">
                                <strong><?= e($galleryCaptions[$file][0]) ?></strong>
                                <span><?= e($galleryCaptions[$file][1]) ?></span>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php if (count($gallery) > 1): ?>
                <button type="button" class="slider-btn slider-btn-prev" aria-label="Назад">&#10094;</button>
                <button type="button" class="slider-btn slider-btn-next" aria-label="Вперёд">&#10095;</button>
                <div class="slider-dots">
                    <?php foreach ($gallery as $i => $file): ?>
                        <span class="dot<?= $i === 0 ? ' active' : '' ?>" data-index="<?= $i ?>"></span>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </section>
    <?php endif; ?>

    <section class="section">
        <h2 class="section-title">Как это работает</h2>
        <div class="steps">
            <div class="step"><span class="step-num">1</span><h3>Зарегистрируйтесь</h3><p>Создайте аккаунт — это займёт пару минут.</p></div>
            <div class="step"><span class="step-num">2</span><h3>Выберите мероприятие</h3><p>Используйте поиск по направлению и городу.</p></div>
            <div class="step"><span class="step-num">3</span><h3>Откликнитесь</h3><p>Отправьте заявку и дождитесь подтверждения организатора.</p></div>
            <div class="step"><span class="step-num">4</span><h3>Помогайте</h3><p>Приходите, участвуйте и оставьте отзыв после мероприятия.</p></div>
        </div>
    </section>

    <?php if ($reviews): ?>
    <section class="section">
        <h2 class="section-title">Что говорят волонтёры</h2>
        <div class="review-grid">
            <?php foreach ($reviews as $r): ?>
                <blockquote class="review-card">
                    <div class="stars"><?= e(render_stars((int)$r['stars'])) ?></div>
                    <p>«<?= e($r['comment']) ?>»</p>
                    <footer><strong><?= e(short_name($r['fio'])) ?></strong>, <?= e($r['title']) ?></footer>
                </blockquote>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <?php if (!is_logged_in()): ?>
    <section class="cta">
        <h2>Готовы помогать?</h2>
        <p>Присоединяйтесь к волонтёрам — для начала нужен только аккаунт.</p>
        <a class="btn btn-accent" href="<?= e(page_url('register.php')) ?>">Стать волонтёром</a>
    </section>
    <?php endif; ?>
</div>
<?php
$content = ob_get_clean();
require __DIR__ . '/layout.php';

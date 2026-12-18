<?php
/**
 * Общий шаблон. Страница задаёт:
 *   $pageTitle   — заголовок вкладки
 *   $breadcrumbs — [[название, ссылка|null], ...] (необязательно)
 *   $content     — HTML содержимого (ob_start / ob_get_clean)
 *   $fullWidth   — true, если контент сам управляет шириной (главная)
 */
$pageTitle   = $pageTitle   ?? SITE_NAME;
$breadcrumbs = $breadcrumbs ?? [];
$fullWidth   = $fullWidth   ?? false;
$flashes     = get_flash();
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($pageTitle) ?> — <?= e(SITE_NAME) ?></title>
    <link rel="icon" type="image/svg+xml" href="<?= e(url('media/logo.svg')) ?>">
    <link rel="stylesheet" href="<?= e(url('styles/style.css') . '?v=' . filemtime(__DIR__ . '/../styles/style.css')) ?>">
</head>
<body>

<header class="site-header">
    <div class="header-inner">
        <a class="logo" href="<?= e(page_url('index.php')) ?>">
            <img src="<?= e(url('media/logo.svg')) ?>" alt="">
            <span><?= e(SITE_NAME) ?></span>
        </a>

        <nav class="main-nav">
            <a href="<?= e(page_url('events.php')) ?>">Мероприятия</a>
            <?php if (is_logged_in()): ?>
                <?php if (is_admin()): ?>
                    <a href="<?= e(page_url('admin.php')) ?>">Заявки</a>
                    <a href="<?= e(page_url('admin_events.php')) ?>">Управление мероприятиями</a>
                <?php else: ?>
                    <a href="<?= e(page_url('requests.php')) ?>">Мои заявки</a>
                <?php endif; ?>
                <span class="nav-user"><?= e(short_name($_SESSION['user_fio'] ?? '')) ?></span>
                <form class="nav-logout" method="post" action="<?= e(page_url('logout.php')) ?>">
                    <?= csrf_field() ?>
                    <button type="submit" class="nav-btn">Выйти</button>
                </form>
            <?php else: ?>
                <a class="nav-btn" href="<?= e(page_url('auth.php')) ?>">Войти</a>
                <a class="nav-btn nav-btn-primary" href="<?= e(page_url('register.php')) ?>">Стать волонтёром</a>
            <?php endif; ?>
        </nav>
    </div>
</header>

<?php if ($breadcrumbs): ?>
    <div class="breadcrumbs">
        <?php foreach ($breadcrumbs as $i => [$title, $link]): ?>
            <?php if ($i > 0): ?><span>/</span><?php endif; ?>
            <?php if ($link): ?>
                <a href="<?= e($link) ?>"><?= e($title) ?></a>
            <?php else: ?>
                <?= e($title) ?>
            <?php endif; ?>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php if ($flashes): ?>
    <div class="flash-wrap">
        <?php foreach ($flashes as $f): ?>
            <div class="alert alert-<?= e($f['type']) ?>"><?= e($f['message']) ?></div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php if ($fullWidth): ?>
    <?= $content ?>
<?php else: ?>
    <main>
        <?= $content ?>
    </main>
<?php endif; ?>

<footer class="site-footer">
    <div class="footer-inner">
        <div>
            <strong><?= e(SITE_NAME) ?></strong>
            <p>Платформа, которая помогает людям находить добрые дела рядом с домом.</p>
        </div>
        <div>
            <strong>Разделы</strong>
            <p><a href="<?= e(page_url('events.php')) ?>">Все мероприятия</a></p>
            <p><a href="<?= e(page_url(is_logged_in() ? 'requests.php' : 'register.php')) ?>"><?= is_logged_in() ? 'Мои заявки' : 'Регистрация' ?></a></p>
        </div>
    </div>
    <div class="footer-copy">&copy; <?= date('Y') ?> <?= e(SITE_NAME) ?></div>
</footer>

<script src="<?= e(url('scripts/script.js') . '?v=' . filemtime(__DIR__ . '/../scripts/script.js')) ?>"></script>
</body>
</html>

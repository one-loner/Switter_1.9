<?php
declare(strict_types=1);
require_once __DIR__ . '/app.php';

session_start();
setLanguage(input($_POST, 'language', input($_GET, 'language', input($_SESSION, 'install_language', 'ru'))));
$_SESSION['install_language'] = language();
$_SESSION['install_csrf'] ??= bin2hex(random_bytes(32));
$error = '';
$success = false;
$alreadyConfigured = is_file(SETTINGS_FILE) || is_file(BLOG_ROOT . '/.switter-installed');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$alreadyConfigured && PHP_VERSION_ID >= 80200) {
    $lock = null;
    $image = null;
    try {
        if (!hash_equals($_SESSION['install_csrf'], input($_POST, 'csrf_token'))) {
            throw new RuntimeException(t('csrf_error'));
        }
        $lock = blogLock(true);
        if (is_file(SETTINGS_FILE) || is_file(BLOG_ROOT . '/.switter-installed')) {
            throw new RuntimeException(t('installed'));
        }

        $login = trim(input($_POST, 'login'));
        $password = input($_POST, 'password');
        $title = trim(input($_POST, 'blog_title'));
        $description = trim(input($_POST, 'blog_description'));
        $headerTitle = trim(input($_POST, 'header_title'));
        $headerDescription = trim(input($_POST, 'header_description'));

        if (!preg_match('/\A[a-zA-Z0-9_.-]{3,32}\z/', $login)) {
            throw new RuntimeException(t('login_rules'));
        }
        if (!validPassword($password)) {
            throw new RuntimeException(t('password_rules'));
        }
        if (!hash_equals($password, input($_POST, 'password_confirm'))) {
            throw new RuntimeException(t('password_mismatch'));
        }
        if ($title === '' || textLength($title) > 200 || textLength($description) > 1000
            || textLength($headerTitle) > 200 || textLength($headerDescription) > 5000) {
            throw new RuntimeException(t('title_rules'));
        }

        $image = uploadedImage('header_image');
        $settings = [
            'language' => language(), 'login' => $login, 'password_hash' => password_hash($password, PASSWORD_BCRYPT),
            'blog_title' => $title, 'blog_description' => $description, 'header_title' => $headerTitle,
            'header_description' => $headerDescription, 'header_image' => $image ?? '',
        ];
        writeFile(SETTINGS_FILE, settingsContents($settings), 0600);
        $success = true;
        unset($_SESSION['install_csrf'], $_SESSION['install_language']);
    } catch (RuntimeException $exception) {
        $error = $exception->getMessage();
        if ($image !== null) {
            @unlink(UPLOAD_DIR . '/' . $image);
        }
    } finally {
        unlockBlog($lock);
    }
}
?>
<!DOCTYPE html>
<html lang="<?= language() ?>" dir="<?= direction() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= label('install') ?></title>
    <link rel="stylesheet" href="styles.css">
</head>
<body>
<div class="page">
    <article class="at"><h1><?= label('install') ?></h1></article>
    <?php if ($success): ?>
        <p><?= label('installed') ?> <a href="admin.php"><?= label('admin_login') ?></a></p>
    <?php elseif ($alreadyConfigured): ?>
        <p><?= label('installed') ?> <a href="admin.php"><?= label('admin_login') ?></a></p>
    <?php elseif (PHP_VERSION_ID < 80200): ?>
        <p><?= label('php_version') ?></p>
    <?php else: ?>
        <form method="get" class="switter-form">
            <label for="install-language"><?= label('language') ?></label>
            <select name="language" id="install-language" onchange="this.form.submit()"><?php languageOptions(); ?></select>
            <button type="submit" class="bt"><?= label('apply') ?></button>
        </form>

        <?php if ($error !== ''): ?>
            <p role="alert"><?= escape($error) ?></p>
        <?php endif; ?>

        <form method="post" enctype="multipart/form-data" class="switter-form">
            <input type="hidden" name="csrf_token" value="<?= escape($_SESSION['install_csrf']) ?>">
            <input type="hidden" name="language" value="<?= language() ?>">
            <h2 class="pt"><?= label('admin') ?></h2>
            <label for="login"><?= label('login') ?></label>
            <input id="login" name="login" value="<?= escape(input($_POST, 'login', 'admin')) ?>" autocomplete="username" required>
            <label for="password"><?= label('password') ?></label>
            <input id="password" name="password" type="password" minlength="8" autocomplete="new-password" required>
            <small><?= label('password_rules') ?></small>
            <label for="password_confirm"><?= label('password_confirm') ?></label>
            <input id="password_confirm" name="password_confirm" type="password" minlength="8" autocomplete="new-password" required>
            <h2 class="pt"><?= label('blog') ?></h2>
            <label for="blog_title"><?= label('blog_title') ?></label>
            <input id="blog_title" name="blog_title" maxlength="200" value="<?= escape(input($_POST, 'blog_title', t('blog'))) ?>" required>
            <label for="blog_description"><?= label('description') ?></label>
            <input id="blog_description" name="blog_description" maxlength="1000" value="<?= escape(input($_POST, 'blog_description')) ?>">
            <h2 class="pt"><?= label('header') ?></h2>
            <label for="header_title"><?= label('header_title') ?></label>
            <input id="header_title" name="header_title" maxlength="200" value="<?= escape(input($_POST, 'header_title')) ?>">
            <label for="header_description"><?= label('header_description') ?></label>
            <textarea id="header_description" name="header_description" maxlength="5000"><?= escape(input($_POST, 'header_description')) ?></textarea>
            <label for="header_image"><?= label('header_image') ?></label>
            <input id="header_image" name="header_image" type="file" accept="image/jpeg,image/png,image/gif,image/webp">
            <button type="submit" class="bt"><?= label('install_button') ?></button>
        </form>
    <?php endif; ?>
</div>
</body>
</html>

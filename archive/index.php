<?php
require_once dirname(__DIR__) . '/app.php';

$lock = blogLock(false);
$settings = readSettings();
setLanguage($settings['language'] ?? 'ru');
// Получаем список файлов в текущей директории
$files = scandir(__DIR__);
$htmlFiles = [];

// Фильтруем файлы, оставляя только .html и исключая index.php
foreach ($files as $file) {
    if (pathinfo($file, PATHINFO_EXTENSION) === 'html' && $file !== 'index.php') {
        $htmlFiles[] = $file;
    }
}
?>

<!DOCTYPE html>
<html lang="<?= language() ?>" dir="<?= direction() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= label('archive') ?></title>
    <link rel="stylesheet" href="styles.css">
    <style>
        body {
            font-family: Arial, sans-serif;
            margin: 20px;
        }
        a {
            display: block;
            margin: 5px 0;
            text-decoration: none;
            color: blue;
        }
        a:hover {
            text-decoration: underline;
        }
    </style>
</head>
<body>
    <h1><?= label('archive') ?></h1>
    <?php if (empty($htmlFiles)): ?>
        <p><?= label('empty_archive') ?></p>
    <?php else: ?>
        <ul>
            <?php foreach ($htmlFiles as $htmlFile): ?>
                <li>
                    <a href="<?php echo rawurlencode($htmlFile); ?>">
                        <?php echo htmlspecialchars(pathinfo($htmlFile, PATHINFO_FILENAME)); ?>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</body>
</html>
<?php unlockBlog($lock);

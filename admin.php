<?php
declare(strict_types=1);
require_once __DIR__ . '/backup.php';
session_start();
header('Cache-Control: no-store');

const ADMIN_LOGIN = 'admin';
const ADMIN_PASSWORD_HASH = 'ВСТАВЬТЕ_ХЕШ_СЮДА';

$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$action = input($_POST, 'action');
$lock = blogLock($isPost && $action !== 'backup');
$settings = readSettings() ?: [
    'language' => 'ru', 'login' => ADMIN_LOGIN,
    'password_hash' => password_get_info(ADMIN_PASSWORD_HASH)['algo'] === null ? '' : ADMIN_PASSWORD_HASH,
    'blog_title' => '', 'blog_description' => '', 'header_title' => '',
    'header_description' => '', 'header_image' => '',
];
setLanguage($settings['language']);
$credential = hash('sha256', $settings['login'] . "\0" . $settings['password_hash']);
if (($_SESSION['credential'] ?? null) !== $credential) {
    unset($_SESSION['credential'], $_SESSION['authorized'], $_SESSION['csrf_token']);
}

function redirectToSelf(): never
{
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
    exit;
}

function csrfToken(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function checkCsrfToken(): void
{
    $sentToken = $_POST['csrf_token'] ?? '';
    $savedToken = $_SESSION['csrf_token'] ?? '';

    if (
        !is_string($sentToken) ||
        !is_string($savedToken) ||
        $savedToken === '' ||
        !hash_equals($savedToken, $sentToken)
    ) {
        http_response_code(403);
        exit(label('csrf_error'));
    }
}

/**
 * Ищет записи в HTML-файлах архива.
 * Ожидаемая структура архива: записи внутри элементов <article>.
 */
function searchArchivePosts(string $query): array
{
    $results = [];
    $archiveFiles = glob(ARCHIVE_DIR . '/*.html') ?: [];

    foreach ($archiveFiles as $archiveFile) {
        if (!is_file($archiveFile)) {
            continue;
        }

        $html = file_get_contents($archiveFile);
        if ($html === false) {
            continue;
        }

        preg_match_all(
            '~<article\b[^>]*>(.*?)</article>~si',
            $html,
            $articles
        );

        foreach ($articles[1] ?? [] as $articleHtml) {
            $title = '';

            if (preg_match('~<h2\b[^>]*>(.*?)</h2>~si', $articleHtml, $titleMatch)) {
                $title = html_entity_decode(
                    strip_tags($titleMatch[1]),
                    ENT_QUOTES | ENT_HTML5,
                    'UTF-8'
                );
                $title = trim(preg_replace('/\s+/u', ' ', $title) ?? $title);
            }

            $content = html_entity_decode(
                strip_tags($articleHtml),
                ENT_QUOTES | ENT_HTML5,
                'UTF-8'
            );
            $content = trim(preg_replace('/\s+/u', ' ', $content) ?? $content);

            if (
                containsSearchTerm($title, $query) ||
                containsSearchTerm($content, $query)
            ) {
                $results[] = [
                    'title' => $title !== '' ? $title : t('untitled'),
                    'content' => $content,
                    'archive' => basename($archiveFile),
                ];
            }
        }
    }

    return $results;
}

/**
 * Экранирует содержимое, распознаёт маркеры форматирования,
 * Markdown-ссылки и обычные URL.
 *
 * Поддерживаемые маркеры:
 * **текст** — жирный
 * *текст* — курсив
 * __текст__ — подчёркнутый
 * ~~текст~~ — зачёркнутый
 * [название](https://ссылка) — ссылка
 */
function formatContent(string $content): string
{
    $escaped = escape($content);

    $formatted = preg_replace_callback(
        '/\*\*(.+?)\*\*|~~(.+?)~~|\*(.+?)\*|__(.+?)__/us',
        static function (array $matches): string {
            if (($matches[1] ?? '') !== '') {
                return '<strong>' . $matches[1] . '</strong>';
            }

            if (($matches[2] ?? '') !== '') {
                return '<s>' . $matches[2] . '</s>';
            }

            if (($matches[3] ?? '') !== '') {
                return '<em>' . $matches[3] . '</em>';
            }

            return '<u>' . $matches[4] . '</u>';
        },
        $escaped
    ) ?? $escaped;

    // В Markdown-ссылках разрешены только схемы http и https.
    $formatted = preg_replace_callback(
        '~\[([^\]\r\n]+)\]\((https?://[^\s)]+)\)~iu',
        static function (array $matches): string {
            return '<a href="' . $matches[2]
                . '" target="_blank" rel="noopener noreferrer">'
                . $matches[1]
                . '</a>';
        },
        $formatted
    ) ?? $formatted;

    // Не превращаем URL внутри уже созданных ссылок в ещё одну ссылку.
    $parts = preg_split(
        '/(<\/?(?:strong|em|u|s)>|<a\b[^>]*>|<\/a>)/i',
        $formatted,
        -1,
        PREG_SPLIT_DELIM_CAPTURE
    );

    if ($parts === false) {
        return nl2br($escaped, false);
    }

    $insideLink = false;

    foreach ($parts as &$part) {
        if (preg_match('/^<a\b/i', $part)) {
            $insideLink = true;
            continue;
        }

        if (strcasecmp($part, '</a>') === 0) {
            $insideLink = false;
            continue;
        }

        if (preg_match('/^<\/?(?:strong|em|u|s)>$/i', $part)) {
            continue;
        }

        if ($insideLink) {
            continue;
        }

        $part = preg_replace_callback(
            '~https?://[^\s<]+~u',
            static function (array $matches): string {
                $url = $matches[0];
                $trailing = '';

                while ($url !== '' && preg_match('/[.,!?;:]$/u', $url)) {
                    $trailing = substr($url, -1) . $trailing;
                    $url = substr($url, 0, -1);
                }

                if ($url === '') {
                    return $matches[0];
                }

                return '<a href="' . $url
                    . '" target="_blank" rel="noopener noreferrer">'
                    . $url
                    . '</a>'
                    . $trailing;
            },
            $part
        ) ?? $part;
    }

    unset($part);

    return nl2br(implode('', $parts), false);
}

/**
 * Создаёт HTML-архив постов и копирует изображения.
 * После создания архива очищает posts.json и удаляет перенесённые изображения записей.
 */
function archivePosts(array $posts, string $headerImage): void
{
    if (
        !is_dir(ARCHIVE_DIR) &&
        !mkdir(ARCHIVE_DIR, 0755, true) &&
        !is_dir(ARCHIVE_DIR)
    ) {
        throw new RuntimeException(t('write_error'));
    }

    $archiveName = date('Y-m-d_H-i-s');
    $archivePath = ARCHIVE_DIR . '/' . $archiveName . '.html';

    if (is_file($archivePath)) {
        $archiveName .= '_' . bin2hex(random_bytes(3));
        $archivePath = ARCHIVE_DIR . '/' . $archiveName . '.html';
    }

    $archiveUploads = ARCHIVE_DIR . '/uploads';

    if (
        !is_dir($archiveUploads) &&
        !mkdir($archiveUploads, 0755, true) &&
        !is_dir($archiveUploads)
    ) {
        throw new RuntimeException(
            t('write_error')
        );
    }

    $htmlPosts = '';

    foreach ($posts as $post) {
        $title = escape((string)($post['title'] ?? ''));
        $content = formatContent((string)($post['content'] ?? ''));
        $imageHtml = '';
        $image = $post['image'] ?? null;

        if (
            is_string($image) &&
            preg_match('/\A[a-f0-9]{32}\.(jpg|png|gif|webp)\z/', $image)
        ) {
            $source = UPLOAD_DIR . '/' . $image;
            $destination = $archiveUploads . '/' . $image;

            if (
                is_file($source) &&
                !is_file($destination) &&
                !copy($source, $destination)
            ) {
                throw new RuntimeException(
                    t('write_error')
                );
            }

            if (is_file($destination)) {
                $imageHtml = '<img src="uploads/' . escape($image)
                    . '" alt="' . $title
                    . '" style="max-width:100%;height:auto;">';
            }
        }

        $htmlPosts .= '<article class="post">'
            . '<h2>' . $title . '</h2>'
            . $imageHtml
            . '<p>' . $content . '</p>'
            . '</article>' . PHP_EOL;
    }

    $html = '<!DOCTYPE html>
<html lang="' . language() . '" dir="' . direction() . '">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>' . label('archive_title') . ' ' . escape($archiveName) . '</title>
<link rel="stylesheet" href="styles.css">
<style>
body {
    font-family: Arial, sans-serif;
    max-width: 900px;
    margin: 40px auto;
    padding: 0 16px;
    line-height: 1.6;
}

.post {
    padding: 20px 0;
    border-bottom: 1px solid #ccc;
}
</style>
</head>
<body>
<h1>' . label('archive_title') . '</h1>
<p>' . label('created') . ' ' . escape(date('Y-m-d H:i:s')) . '</p>
' . $htmlPosts . '
</body>
</html>';

    writeFile($archivePath, $html);
    try {
        savePosts([]);
    } catch (Throwable $failure) {
        @unlink($archivePath);
        throw $failure;
    }

    foreach ($posts as $post) {
        $image = $post['image'] ?? null;
        if (is_string($image) && $image !== $headerImage
            && preg_match('/\A[a-f0-9]{32}\.(jpg|png|gif|webp)\z/', $image)
            && is_file($archiveUploads . '/' . $image)
            && is_file(UPLOAD_DIR . '/' . $image)
            && !@unlink(UPLOAD_DIR . '/' . $image)) {
            throw new RuntimeException(t('archive_cleanup'));
        }
    }
}

$error = '';
$loginError = '';

if (isset($_GET['logout'])) {
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();

        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }

    session_destroy();
    redirectToSelf();
}

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['action'] ?? '') === 'login'
) {
    $login = input($_POST, 'login');
    $password = input($_POST, 'password');

    if (
        hash_equals($settings['login'], $login) &&
        password_verify($password, $settings['password_hash'])
    ) {
        session_regenerate_id(true);
        $_SESSION['credential'] = $credential;
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        redirectToSelf();
    }

    $loginError = t('login_error');
}

if (empty($_SESSION['credential'])):
    unlockBlog($lock);
?>
<!DOCTYPE html>
<html lang="<?= language() ?>" dir="<?= direction() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= label('sign_in') ?></title>
    <link rel="stylesheet" href="styles.css">
</head>
<body>
<div class="page">
    <article class="p">
        <?php if (isset($_SESSION['notice'])): ?>
            <p role="status"><?= label($_SESSION['notice']) ?></p>
            <?php unset($_SESSION['notice']); ?>
        <?php endif; ?>
        <h2 class="pt"><?= label('admin_login') ?></h2>

        <?php if ($loginError !== ''): ?>
            <p><?= escape($loginError) ?></p>
        <?php endif; ?>

        <form method="post">
            <input type="hidden" name="action" value="login">
            <input
                type="login"
                name="login"
                placeholder="<?= label('login') ?>"
                autocomplete="username"
                required
            >
            <br>
            <input
                type="password"
                name="password"
                placeholder="<?= label('password') ?>"
                autocomplete="current-password"
                required
            >
            <br>
            <button type="submit" class="bt"><?= label('sign_in') ?></button>
        </form>
    </article>
</div>
</body>
</html>
<?php
    exit;
endif;

if ($isPost && $_POST === [] && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    $error = t('backup_upload_error');
} elseif ($isPost) {
    checkCsrfToken();

    try {
        if (in_array($action, ['password', 'restore'], true)
            && !password_verify(input($_POST, 'current_password'), $settings['password_hash'])) {
            throw new RuntimeException(t('current_error'));
        }

        if ($action === 'password') {
            $password = input($_POST, 'new_password');
            if (!validPassword($password)) {
                throw new RuntimeException(t('password_rules'));
            }
            if (!hash_equals($password, input($_POST, 'password_confirm'))) {
                throw new RuntimeException(t('password_mismatch'));
            }
            $settings['password_hash'] = password_hash($password, PASSWORD_BCRYPT);
            writeFile(SETTINGS_FILE, settingsContents($settings), 0600);
            unset($_SESSION['credential'], $_SESSION['csrf_token']);
            $_SESSION['notice'] = 'password_changed';
            redirectToSelf();
        }

        if ($action === 'language') {
            $language = input($_POST, 'language');
            if (isset(LANGUAGES[$language])) {
                $settings['language'] = $language;
                writeFile(SETTINGS_FILE, settingsContents($settings), 0600);
            }
            redirectToSelf();
        }

        if ($action === 'backup') {
            downloadBackup($settings);
        }

        if ($action === 'restore') {
            if (input($_POST, 'confirm_restore') !== '1') {
                throw new RuntimeException(t('confirm_restore'));
            }
            $upload = $_FILES['backup'] ?? [];
            restoreBackup(is_array($upload) ? $upload : []);
            unset($_SESSION['credential'], $_SESSION['csrf_token']);
            $_SESSION['notice'] = 'restored';
            redirectToSelf();
        }

        if ($action === 'add') {
            $posts = loadPosts();
            $title = trim(input($_POST, 'title'));
            $content = trim(input($_POST, 'content'));

            if ($title === '' || $content === '') {
                throw new RuntimeException(
                    t('post_required')
                );
            }

            $image = uploadedImage('image');

            array_unshift($posts, [
                'id' => bin2hex(random_bytes(16)),
                'title' => $title,
                'content' => $content,
                'image' => $image,
                'created_at' => date('Y-m-d H:i:s'),
            ]);

            try {
                savePosts($posts);
            } catch (Throwable $failure) {
                if ($image !== null) {
                    @unlink(UPLOAD_DIR . '/' . $image);
                }
                throw $failure;
            }
            redirectToSelf();
        }

        if ($action === 'delete') {
            $posts = loadPosts();
            $id = input($_POST, 'id');

            foreach ($posts as $index => $post) {
                if (($post['id'] ?? '') === $id) {
                    unset($posts[$index]);
                    savePosts($posts);
                    $image = $post['image'] ?? null;

                    if (
                        is_string($image) &&
                        preg_match(
                            '/\A[a-f0-9]{32}\.(jpg|png|gif|webp)\z/',
                            $image
                        )
                    ) {
                        $imagePath = UPLOAD_DIR . '/' . $image;

                        if (is_file($imagePath)) {
                            unlink($imagePath);
                        }
                    }

                    break;
                }
            }

            redirectToSelf();
        }

        if ($action === 'archive') {
            archivePosts(loadPosts(), $settings['header_image']);
            redirectToSelf();
        }
    } catch (RuntimeException $exception) {
        $error = $exception->getMessage();
    } catch (Throwable $exception) {
        error_log($exception->getMessage());
        $error = t('write_error');
    }
}

$posts = loadPosts();
$query = searchQuery();

$searching = $query !== '';
$visiblePosts = $posts;
$archiveResults = [];

if ($searching) {
    $visiblePosts = [];

    foreach ($posts as $post) {
        if (!is_array($post)) {
            continue;
        }

        $title = (string)($post['title'] ?? '');
        $content = (string)($post['content'] ?? '');

        if (
            containsSearchTerm($title, $query) ||
            containsSearchTerm($content, $query)
        ) {
            $visiblePosts[] = $post;
        }
    }

    $archiveResults = searchArchivePosts($query);
}
unlockBlog($lock);
?>
<!DOCTYPE html>
<html lang="<?= language() ?>" dir="<?= direction() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= label('admin') ?></title>
    <link rel="stylesheet" href="styles.css">
</head>
<body>
<div class="page">
    <p><a type="submit" class="bts" href="?logout=1"><?= label('logout') ?></a></p>

    <?php if ($error !== ''): ?>
        <p role="alert"><?= escape($error) ?></p>
    <?php endif; ?>

    <details class="p"<?= $error !== '' && in_array($action, ['password', 'language', 'backup', 'restore', ''], true) ? ' open' : '' ?>>
        <summary><?= label('settings') ?></summary>
        <form method="post" class="switter-form">
            <input type="hidden" name="csrf_token" value="<?= escape(csrfToken()) ?>">
            <input type="hidden" name="action" value="language">
            <label for="blog-language"><?= label('language') ?></label>
            <select id="blog-language" name="language"><?php languageOptions(); ?></select>
            <button type="submit" class="bt"><?= label('apply') ?></button>
        </form>

        <h3><?= label('change_password') ?></h3>
        <form method="post" class="switter-form">
            <input type="hidden" name="csrf_token" value="<?= escape(csrfToken()) ?>">
            <input type="hidden" name="action" value="password">
            <label for="current-password"><?= label('current_password') ?></label>
            <input type="password" id="current-password" name="current_password" autocomplete="current-password" required>
            <label for="new-password"><?= label('new_password') ?></label>
            <input type="password" id="new-password" name="new_password" autocomplete="new-password" minlength="8" required>
            <small><?= label('password_rules') ?></small>
            <label for="confirm-password"><?= label('password_confirm') ?></label>
            <input type="password" id="confirm-password" name="password_confirm" autocomplete="new-password" minlength="8" required>
            <button type="submit" class="bt"><?= label('change_password') ?></button>
        </form>

        <h3><?= label('backup') ?></h3>
        <form method="post" class="switter-form">
            <input type="hidden" name="csrf_token" value="<?= escape(csrfToken()) ?>">
            <input type="hidden" name="action" value="backup">
            <button type="submit" class="bt"><?= label('download_backup') ?></button>
        </form>
        <form method="post" enctype="multipart/form-data" class="switter-form">
            <input type="hidden" name="csrf_token" value="<?= escape(csrfToken()) ?>">
            <input type="hidden" name="action" value="restore">
            <label for="backup-file"><?= label('backup_file') ?></label>
            <input type="file" id="backup-file" name="backup" accept=".switter" required>
            <label for="restore-password"><?= label('current_password') ?></label>
            <input type="password" id="restore-password" name="current_password" autocomplete="current-password" required>
            <label><input type="checkbox" name="confirm_restore" value="1" required> <?= label('confirm_restore') ?></label>
            <button type="submit" class="bt"><?= label('restore') ?></button>
        </form>
    </details>

    <h2 class="pt"><?= label('add_post') ?></h2>

    <form method="post" enctype="multipart/form-data">
        <input
            type="hidden"
            name="csrf_token"
            value="<?= escape(csrfToken()) ?>"
        >
        <input type="hidden" name="action" value="add">
        <input
            type="text"
            name="title"
            placeholder="<?= label('post_title') ?>"
            required
        >
        <br>

        <div class="format-buttons">
            <button type="button" onclick="wrapText('**')"><strong><?= label('bold') ?></strong></button>
            <button type="button" onclick="wrapText('*')"><em><?= label('italic') ?></em></button>
            <button type="button" onclick="wrapText('__')"><u><?= label('underline') ?></u></button>
            <button type="button" onclick="wrapText('~~')"><s><?= label('strike') ?></s></button>
            <button type="button" onclick="insertLink()"><?= label('link') ?></button>

        </div>
	<br>

        <textarea
            id="post-content"
            name="content"
            placeholder="<?= label('post_text') ?>"
            required
        ></textarea>
        <br><br>

        <input
            type="file"
            name="image"
            accept="image/jpeg,image/png,image/gif,image/webp"
        >
        <button type="submit" class="bt"><?= label('publish') ?></button>
    </form>

    <script>
    function wrapText(marker) {
        const textarea = document.getElementById('post-content');
        const start = textarea.selectionStart;
        const end = textarea.selectionEnd;
        const selected = textarea.value.slice(start, end) || <?= jsText('sample_text') ?>;

        textarea.setRangeText(
            marker + selected + marker,
            start,
            end,
            'select'
        );
        textarea.focus();
    }

    function insertLink() {
        const textarea = document.getElementById('post-content');
        const start = textarea.selectionStart;
        const end = textarea.selectionEnd;
        const selected = textarea.value.slice(start, end) || <?= jsText('sample_link') ?>;
        const input = prompt(
            <?= jsText('link_prompt') ?>,
            'https://'
        );

        if (input === null) {
            return;
        }

        const url = input.trim();

        if (!/^https?:\/\/\S+$/i.test(url)) {
            alert(<?= jsText('link_prompt') ?>);
            return;
        }

        textarea.setRangeText(
            '[' + selected + '](' + url + ')',
            start,
            end,
            'select'
        );
        textarea.focus();
    }
    </script>

    <br><br>
    <hr>
    <br><br>

    <h2 class="pt"><?= label('posts') ?></h2>

    <?php if ($searching): ?>
        <p>
            <?= label('search_counts', count($visiblePosts), count($archiveResults)) ?>
        </p>
    <?php endif; ?>

    <?php if ($searching && !$visiblePosts && !$archiveResults): ?>
        <p><?= label('no_results', $query) ?></p>
    <?php endif; ?>

    <?php foreach ($visiblePosts as $post): ?>
        <div class="p">
            <h2 class="pt">
                <?= escape((string)($post['title'] ?? '')) ?>
            </h2>

            <?php if (!empty($post['created_at'])): ?>
                <?php $createdAt = strtotime((string)$post['created_at']); ?>
                <p style="margin: -12px 0 12px; text-align: left; font-size: 0.85rem; color: #666;">
                    <?= label('published') ?>
                    <?= $createdAt !== false
                        ? date('H:i d.m.Y', $createdAt)
                        : escape((string)$post['created_at']) ?>
                </p>
            <?php endif; ?>

            <?php
            $image = $post['image'] ?? null;

            if (
                is_string($image) &&
                preg_match('/\A[a-f0-9]{32}\.(jpg|png|gif|webp)\z/', $image)
            ):
            ?>
                <img
                    src="<?= 'uploads/' . escape($image) ?>"
                    alt="<?= escape((string)($post['title'] ?? '')) ?>"
                    style="max-width: 100%;"
                    class="centered-image"
                >
            <?php endif; ?>

            <p class="pg">
                <?= formatContent((string)($post['content'] ?? '')) ?>
            </p>

            <form
                method="post"
                onsubmit="return confirm(<?= escape(jsText('delete_confirm')) ?>);"
            >
                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= escape(csrfToken()) ?>"
                >
                <input type="hidden" name="action" value="delete">
                <input
                    type="hidden"
                    name="id"
                    value="<?= escape((string)($post['id'] ?? '')) ?>"
                >
                <button type="submit" class="bt"><?= label('delete') ?></button>
            </form>
        </div>
        <hr>
    <?php endforeach; ?>

    <?php if ($searching && $archiveResults): ?>
        <h2 class="pt"><?= label('archive_results') ?></h2>

        <?php foreach ($archiveResults as $result): ?>
            <article class="p">
                <h3 class="pt"><?= escape($result['title']) ?></h3>
                <p class="pg">
                    <?= nl2br(escape($result['content']), false) ?>
                </p>
                <p>
                    <?= label('archive') ?>
                    <a href="<?= 'archive/' . rawurlencode($result['archive']) ?>">
                        <?= escape($result['archive']) ?>
                    </a>
                </p>
            </article>
            <hr>
        <?php endforeach; ?>
    <?php endif; ?>

    <form
        method="post"
        onsubmit="return confirm(<?= escape(jsText('archive_confirm')) ?>);"
    >
        <input
            type="hidden"
            name="csrf_token"
            value="<?= escape(csrfToken()) ?>"
        >
        <input type="hidden" name="action" value="archive">
        <button type="submit" class="bt"><?= label('archive_button') ?></button>
    </form>

    <form method="get" action="" style="margin-top: 24px;">
        <label for="admin-post-search"><?= label('search_label') ?></label>
        <br>
        <input
            type="search"
            id="admin-post-search"
            name="q"
            value="<?= escape($query) ?>"
            maxlength="200"
            placeholder="<?= label('search_prompt') ?>"
        >
        <button type="submit" class="bt"><?= label('search') ?></button>

        <?php if ($searching): ?>
            <a href="<?= escape(strtok($_SERVER['REQUEST_URI'], '?')) ?>">
                <?= label('reset') ?>
            </a>
        <?php endif; ?>
    </form>
</div>
</body>
</html>

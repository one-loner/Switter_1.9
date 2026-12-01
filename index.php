<?php
declare(strict_types=1);

require_once __DIR__ . '/app.php';

$lock = blogLock(false);
$settings = readSettings();
setLanguage($settings['language'] ?? 'ru');
$posts = loadPosts();

function formatPostContent(string $text): string
{
    $text = escape($text);

    // Форматирование: **жирный**, ~~зачёркнутый~~,
    // *курсив* и __подчёркнутый__ текст.
    $text = preg_replace_callback(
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
        $text
    ) ?? $text;

    // Markdown-ссылки: [название](https://example.com).
    // Разрешены только URL с протоколом http или https.
    $text = preg_replace_callback(
        '~\[([^\]\r\n]+)\]\((https?://[^\s)]+)\)~iu',
        static function (array $matches): string {
            return '<a href="' . $matches[2]
                . '" target="_blank" rel="noopener noreferrer">'
                . $matches[1]
                . '</a>';
        },
        $text
    ) ?? $text;

    // Автоматически превращаем обычные URL в ссылки,
    // не создавая вложенных ссылок внутри Markdown-ссылок.
    $parts = preg_split(
        '/(<\/?(?:strong|em|u|s)>|<a\b[^>]*>|<\/a>)/i',
        $text,
        -1,
        PREG_SPLIT_DELIM_CAPTURE
    );

    if ($parts === false) {
        return nl2br(escape($text), false);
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

function makeExcerpt(string $text, string $query, int $length = 240): string
{
    $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    $start = 0;
    if (preg_match('~' . preg_quote($query, '~') . '~iu', $text, $match, PREG_OFFSET_CAPTURE) === 1) {
        $prefix = substr($text, 0, $match[0][1]);
        preg_match('/.{0,80}\z/us', $prefix, $context);
        $start = strlen($prefix) - strlen($context[0] ?? '');
    }
    $remainder = substr($text, $start);
    $excerpt = limitText($remainder, $length);
    return ($start > 0 ? '…' : '') . $excerpt . (strlen($remainder) > strlen($excerpt) ? '…' : '');
}

function searchArchives(string $query): array
{
    $results = [];
    $archiveFiles = glob(__DIR__ . '/archive/*.html') ?: [];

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

$query = searchQuery();

$searching = $query !== '';
$visiblePosts = [];
$archiveResults = [];

if ($searching) {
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

    $archiveResults = searchArchives($query);
} else {
    $visiblePosts = $posts;
}
?>
<!DOCTYPE html>
<html lang="<?= language() ?>" dir="<?= direction() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= escape(($settings['blog_title'] ?? '') ?: t('posts')) ?></title>
    <link rel="stylesheet" href="styles.css">
</head>
<body>
<div class="page">
    <div class="container">
        <article class="at">
            <h1><?= escape(($settings['blog_title'] ?? '') ?: t('blog')) ?></h1>
        </article>

        <article class="pi">
            <h4><?= escape($settings['blog_description'] ?? '') ?></h4>
            <hr>
        </article>

        <?php if (!empty($settings['header_title']) || !empty($settings['header_description']) || !empty($settings['header_image'])): ?>
            <article class="p">
                <?php if ($settings['header_title'] !== ''): ?>
                    <h2 class="pt"><?= escape($settings['header_title']) ?></h2>
                <?php endif; ?>
                <?php if ($settings['header_image'] !== '' && is_file(UPLOAD_DIR . '/' . $settings['header_image'])): ?>
                    <img src="uploads/<?= escape($settings['header_image']) ?>" alt="<?= escape($settings['header_title']) ?>" class="centered-image">
                <?php endif; ?>
                <?php if ($settings['header_description'] !== ''): ?>
                    <p class="pg"><?= formatPostContent($settings['header_description']) ?></p>
                <?php endif; ?>
            </article>
        <?php endif; ?>

        <?php if ($searching): ?>
            <p>
                <?= label('search_counts', count($visiblePosts), count($archiveResults)) ?>
            </p>

            <?php if (!$visiblePosts && !$archiveResults): ?>
                <p><?= label('no_results', $query) ?></p>
            <?php endif; ?>
        <?php elseif (!$posts): ?>
            <p><?= label('no_posts') ?></p>
        <?php endif; ?>

        <?php foreach ($visiblePosts as $post): ?>
            <?php
            if (!is_array($post)) {
                continue;
            }
            ?>

            <article class="p">
                <h2 class="pt">
                    <?= escape((string)($post['title'] ?? t('untitled'))) ?>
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
                    preg_match('/\A[a-f0-9]{32}\.(jpg|png|gif|webp)\z/', $image) &&
                    is_file(__DIR__ . '/uploads/' . $image)
                ):
                ?>
                    <img
                        src="<?= 'uploads/' . escape($image) ?>"
                        alt="<?= escape((string)($post['title'] ?? '')) ?>"
                        class="centered-image"
                        style="max-width: 100%;"
                    >
                <?php endif; ?>

                <p class="pg">
                    <?= formatPostContent((string)($post['content'] ?? '')) ?>
                </p>
            </article>
            <hr>
        <?php endforeach; ?>

        <?php if ($searching && $archiveResults): ?>
            <h2 class="pt"><?= label('archive_results') ?></h2>

            <?php foreach ($archiveResults as $result): ?>
                <article class="p">
                    <h3 class="pt">
                        <?= escape($result['title']) ?>
                    </h3>

                    <p class="pg">
                        <?= escape(makeExcerpt($result['content'], $query)) ?>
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

        <form method="get" action="">
            <label for="search-query"><?= label('search_label') ?></label><br>
            <input
                type="search"
                id="search-query"
                name="q"
                value="<?= escape($query) ?>"
                maxlength="200"
                placeholder="<?= label('search_prompt') ?>"
            >
            <button type="submit"><?= label('search') ?></button>

            <?php if ($searching): ?>
                <a href="index.php"><?= label('reset') ?></a>
            <?php endif; ?>
        </form>
    </div>
</div>
</body>
</html>
<?php unlockBlog($lock);

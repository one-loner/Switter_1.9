<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/app.php';

if ($argc !== 3) {
    fwrite(STDERR, "Usage: php migrate.php /path/to/old/admin.php /path/to/old/index.php\n");
    exit(1);
}

/**
 * Reads the single-quoted literals written by the old installer, without
 * executing either of the old PHP files.
 */
function legacyLiteral(string $source, string $before): ?string
{
    $literal = <<<'REGEX'
'((?:[^'\\]|\\.)*)'
REGEX;
    if (preg_match('~' . $before . '\s*' . $literal . '~s', $source, $matches) !== 1) {
        return null;
    }
    return strtr($matches[1], ["\\\\" => "\\", "\\'" => "'"]);
}

function legacyHtml(string $source, string $element): string
{
    if (preg_match('~<' . $element . '>(.*?)</' . $element . '>~s', $source, $matches) !== 1) {
        return '';
    }
    return html_entity_decode(strip_tags($matches[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

$lock = null;
try {
    $lock = blogLock(true);
    if (is_file(SETTINGS_FILE)) {
        throw new RuntimeException(t('installed'));
    }

    $oldAdmin = @file_get_contents($argv[1]);
    $oldIndex = @file_get_contents($argv[2]);
    if ($oldAdmin === false || $oldIndex === false) {
        throw new RuntimeException(t('read_error'));
    }

    $login = legacyLiteral($oldAdmin, '\nconst ADMIN_LOGIN =\h*');
    $hash = legacyLiteral($oldAdmin, '\nconst ADMIN_PASSWORD_HASH =\h*');
    if ($login === null || $hash === null || password_get_info($hash)['algo'] === null) {
        throw new RuntimeException('The old administrator login or password hash could not be read.');
    }

    $settings = validateSettings([
        'language' => 'ru',
        'login' => $login,
        'password_hash' => $hash,
        'blog_title' => legacyHtml($oldIndex, 'h1'),
        'blog_description' => legacyHtml($oldIndex, 'h4'),
        'header_title' => legacyLiteral($oldIndex, '<h2 class="pt"><\?= escapeHtml\(') ?? '',
        'header_description' => legacyLiteral($oldIndex, '<p class="pg"><\?= formatPostContent\(') ?? '',
        'header_image' => legacyLiteral($oldIndex, '<img src="<\?= \'uploads/\' \. escapeHtml\(') ?? '',
    ]);
    writeFile(SETTINGS_FILE, settingsContents($settings), 0600);
    fwrite(STDOUT, t('installed') . PHP_EOL);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
} finally {
    unlockBlog($lock);
}

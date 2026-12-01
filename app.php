<?php
declare(strict_types=1);

const BLOG_ROOT = __DIR__;
const SETTINGS_FILE = BLOG_ROOT . '/switter-settings.php';
const SETTINGS_PREFIX = "<?php __halt_compiler();\n";
const POSTS_FILE = BLOG_ROOT . '/posts.json';
const UPLOAD_DIR = BLOG_ROOT . '/uploads';
const ARCHIVE_DIR = BLOG_ROOT . '/archive';
const IMAGE_TYPES = [
    IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png',
    IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp',
];
const MAX_IMAGE_SIZE = 5 * 1024 * 1024;
const LANGUAGES = [
    'ru' => 'Русский', 'en' => 'English', 'zh-Hans' => '简体中文',
    'hi' => 'हिन्दी', 'es' => 'Español', 'ar' => 'العربية',
    'fr' => 'Français', 'bn' => 'বাংলা', 'pt' => 'Português',
    'id' => 'Bahasa Indonesia', 'ur' => 'اردو', 'de' => 'Deutsch',
    'ja' => '日本語', 'pcm' => 'Naijá', 'mr' => 'मराठी',
    'vi' => 'Tiếng Việt', 'te' => 'తెలుగు', 'ha' => 'Hausa',
    'tr' => 'Türkçe', 'pnb-Arab' => 'پنجابی', 'sw' => 'Kiswahili',
    'tl' => 'Tagalog', 'ta' => 'தமிழ்', 'arz' => 'العربية المصرية', 'yue-Hant' => '廣東話',
];

function escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function input(array $source, string $key, string $default = ''): string
{
    return is_string($source[$key] ?? null) ? $source[$key] : $default;
}

function setLanguage(string $language): void
{
    $GLOBALS['switter_language'] = isset(LANGUAGES[$language]) ? $language : 'ru';
}

function language(): string
{
    return $GLOBALS['switter_language'] ?? 'ru';
}

function direction(): string
{
    return in_array(language(), ['ar', 'arz', 'ur', 'pnb-Arab'], true) ? 'rtl' : 'ltr';
}

function t(string $key, string|int ...$args): string
{
    static $catalogs = [];
    $locale = language();
    $catalogs[$locale] ??= json_decode(
        file_get_contents(BLOG_ROOT . '/locales/' . $locale . '.json'), true, 512, JSON_THROW_ON_ERROR
    );
    $message = $catalogs[$locale][$key];
    return $args ? vsprintf($message, $args) : $message;
}

function label(string $key, string|int ...$args): string
{
    return escape(t($key, ...$args));
}

function jsText(string $key): string
{
    return json_encode(t($key), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
}

function languageOptions(): void
{
    foreach (LANGUAGES as $code => $name) {
        echo '<option value="' . escape($code) . '" lang="' . escape($code) . '"'
            . ($code === language() ? ' selected' : '') . '>' . escape($name) . '</option>';
    }
}

function textLength(string $text): int
{
    $length = preg_match_all('/./us', $text);
    return $length === false ? PHP_INT_MAX : $length;
}

function validPassword(string $password): bool
{
    return strlen($password) <= 72 && !str_contains($password, "\0")
        && preg_match('/\A.{8,}\z/us', $password) === 1;
}

function readSettings(): array
{
    if (!is_file(SETTINGS_FILE)) {
        return [];
    }
    $text = file_get_contents(SETTINGS_FILE);
    if ($text === false || !str_starts_with($text, SETTINGS_PREFIX)) {
        throw new RuntimeException(t('read_error'));
    }
    return validateSettings(json_decode(substr($text, strlen(SETTINGS_PREFIX)), true));
}

function validateSettings(mixed $settings): array
{
    if (!is_array($settings)) {
        throw new RuntimeException(t('invalid_backup'));
    }
    foreach (['language', 'login', 'password_hash', 'blog_title', 'blog_description',
        'header_title', 'header_description', 'header_image'] as $key) {
        if (!is_string($settings[$key] ?? null) || preg_match('//u', $settings[$key]) !== 1) {
            throw new RuntimeException(t('invalid_backup'));
        }
    }
    if (
        !isset(LANGUAGES[$settings['language']]) ||
        $settings['login'] === '' || strlen($settings['login']) > 256 ||
        ($settings['password_hash'] !== '' && password_get_info($settings['password_hash'])['algo'] === null) ||
        ($settings['header_image'] !== '' && !preg_match('/\A[a-f0-9]{32}\.(jpg|png|gif|webp)\z/', $settings['header_image']))
    ) {
        throw new RuntimeException(t('invalid_backup'));
    }
    return $settings;
}

function settingsContents(array $settings): string
{
    return SETTINGS_PREFIX . json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

function writeFile(string $path, string $contents, int $mode = 0644): void
{
    $temp = dirname($path) . '/.switter-' . bin2hex(random_bytes(16))
        . (str_starts_with($contents, SETTINGS_PREFIX) ? '.php' : '');
    if (!@touch($temp)) {
        throw new RuntimeException(t('write_error'));
    }

    try {
        if (!@chmod($temp, 0600) || @file_put_contents($temp, $contents) !== strlen($contents)
            || !@chmod($temp, $mode) || !@rename($temp, $path)) {
            throw new RuntimeException(t('write_error'));
        }
    } finally {
        if (is_file($temp)) {
            @unlink($temp);
        }
    }
}

function blogLock(bool $exclusive)
{
    $path = BLOG_ROOT . '/.switter.lock';
    // An untouched installation has no writers until the installer creates the lock.
    if (!$exclusive && !is_file($path) && !is_writable(BLOG_ROOT)) {
        return null;
    }
    $lock = @fopen($path, $exclusive ? 'c' : (is_file($path) ? 'r' : 'c'));
    if ($lock === false || !flock($lock, $exclusive ? LOCK_EX : LOCK_SH)) {
        throw new RuntimeException(t('write_error'));
    }
    return $lock;
}

function unlockBlog($lock): void
{
    if (is_resource($lock)) {
        fclose($lock);
    }
}

function loadPosts(): array
{
    if (!is_file(POSTS_FILE)) {
        return [];
    }
    $json = file_get_contents(POSTS_FILE);
    $posts = json_decode($json ?: '[]', true);
    return is_array($posts) ? $posts : [];
}

function savePosts(array $posts): void
{
    writeFile(POSTS_FILE, json_encode(
        array_values($posts),
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
    ));
}

function uploadedImage(string $field): ?string
{
    $file = $_FILES[$field] ?? [];
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    $temp = input($file, 'tmp_name');
    if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($temp)) {
        throw new RuntimeException(t('image_error'));
    }
    if (filesize($temp) > MAX_IMAGE_SIZE) {
        throw new RuntimeException(t('image_size'));
    }
    $type = @getimagesize($temp)[2] ?? null;
    if (!isset(IMAGE_TYPES[$type])) {
        throw new RuntimeException(t('image_type'));
    }
    if (!is_dir(UPLOAD_DIR) && !@mkdir(UPLOAD_DIR, 0755)) {
        throw new RuntimeException(t('write_error'));
    }
    $name = bin2hex(random_bytes(16)) . '.' . IMAGE_TYPES[$type];
    if (!@move_uploaded_file($temp, UPLOAD_DIR . '/' . $name)) {
        throw new RuntimeException(t('write_error'));
    }
    return $name;
}

function containsSearchTerm(string $text, string $query): bool
{
    return preg_match('~' . preg_quote($query, '~') . '~iu', $text) === 1;
}

function limitText(string $text, int $length): string
{
    return preg_match('/\A.{0,' . $length . '}/us', $text, $match) === 1 ? $match[0] : '';
}

function searchQuery(): string
{
    return limitText(trim(input($_GET, 'q')), 200);
}

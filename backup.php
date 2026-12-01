<?php
declare(strict_types=1);

require_once __DIR__ . '/app.php';

const BACKUP_FORMAT = 'switter-backup/1';
const BACKUP_CHUNK = 49152;
const BLOG_ASSETS = ['styles.css', 'archive/styles.css', 'favicon.png'];

function backupPathAllowed(string $path): bool
{
    return $path === 'posts.json' || in_array($path, BLOG_ASSETS, true)
        || preg_match('~\Aarchive/[\p{L}\p{N}_ -]+\.html\z~u', $path) === 1
        || preg_match('~\A(?:archive/)?uploads/[\p{L}\p{N}_ -]+\.(?:jpe?g|png|gif|webp)\z~iu', $path) === 1;
}

function backupFiles(): Generator
{
    yield 'posts.json';
    foreach (BLOG_ASSETS as $path) {
        if (is_file(BLOG_ROOT . '/' . $path) && !is_link(BLOG_ROOT . '/' . $path)) {
            yield $path;
        }
    }
    $paths = [];
    foreach (['uploads', 'archive', 'archive/uploads'] as $directory) {
        if (!is_dir(BLOG_ROOT . '/' . $directory)) {
            continue;
        }
        foreach (new FilesystemIterator(BLOG_ROOT . '/' . $directory) as $file) {
            $path = $directory . '/' . $file->getFilename();
            if (!in_array($path, BLOG_ASSETS, true) && backupPathAllowed($path)
                && !$file->isLink() && $file->isFile()) {
                $paths[] = $path;
            }
        }
    }
    sort($paths, SORT_STRING);
    yield from $paths;
}

function backupLine(array $record): string
{
    return json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
}

function downloadBackup(array $settings): never
{
    $output = tmpfile();
    if ($output === false) {
        throw new RuntimeException(t('write_error'));
    }
    try {
        backupWrite($output, backupLine(['format' => BACKUP_FORMAT, 'settings' => $settings]));
        foreach (backupFiles() as $path) {
            backupWrite($output, backupLine(['file' => $path]));
            $hash = hash_init('sha256');
            if ($path !== 'posts.json' || is_file(POSTS_FILE)) {
                $file = @fopen(BLOG_ROOT . '/' . $path, 'rb');
                if ($file === false) {
                    throw new RuntimeException(t('read_error'));
                }
                try {
                    while (!feof($file)) {
                        $chunk = fread($file, BACKUP_CHUNK);
                        if ($chunk === false) {
                            throw new RuntimeException(t('read_error'));
                        }
                        if ($chunk !== '') {
                            hash_update($hash, $chunk);
                            backupWrite($output, backupLine(['data' => base64_encode($chunk)]));
                        }
                    }
                } finally {
                    fclose($file);
                }
            }
            backupWrite($output, backupLine(['sha256' => hash_final($hash)]));
        }
        backupWrite($output, backupLine(['end' => true]));
        $size = ftell($output);
        rewind($output);
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="switter-' . gmdate('Y-m-d_H-i-s') . '.switter"');
        header('Content-Length: ' . $size);
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        fpassthru($output);
    } finally {
        fclose($output);
    }
    exit;
}

function backupWrite($file, string $text): void
{
    if (@fwrite($file, $text) !== strlen($text)) {
        throw new RuntimeException(t('write_error'));
    }
}

function backupRecord($file): array
{
    $line = fgets($file, BACKUP_CHUNK * 2);
    if ($line === false || !str_ends_with($line, "\n")) {
        throw new RuntimeException(t('invalid_backup'));
    }
    $record = json_decode($line, true);
    if (!is_array($record)) {
        throw new RuntimeException(t('invalid_backup'));
    }
    return $record;
}

function extractBackup($file, string $stage): void
{
    $header = backupRecord($file);
    if (($header['format'] ?? null) !== BACKUP_FORMAT) {
        throw new RuntimeException(t('invalid_backup'));
    }
    $settings = validateSettings($header['settings'] ?? null);
    if ($settings['password_hash'] === '') {
        throw new RuntimeException(t('invalid_backup'));
    }

    $seen = [];
    while (($record = backupRecord($file)) !== ['end' => true]) {
        $path = input($record, 'file');
        $key = strtolower($path);
        if (!backupPathAllowed($path) || isset($seen[$key])) {
            throw new RuntimeException(t('invalid_backup'));
        }
        $seen[$key] = true;
        $destination = $stage . '/new/' . $path;
        $target = @fopen($destination, 'xb');
        if ($target === false) {
            throw new RuntimeException(t('write_error'));
        }
        try {
            $hash = hash_init('sha256');
            while (isset(($record = backupRecord($file))['data'])) {
                $chunk = base64_decode(input($record, 'data'), true);
                if ($chunk === false || $chunk === '' || strlen($chunk) > BACKUP_CHUNK) {
                    throw new RuntimeException(t('invalid_backup'));
                }
                backupWrite($target, $chunk);
                hash_update($hash, $chunk);
            }
            if (!hash_equals(hash_final($hash), input($record, 'sha256'))) {
                throw new RuntimeException(t('invalid_backup'));
            }
        } finally {
            fclose($target);
        }
        if (str_contains($path, 'uploads/') || $path === 'favicon.png') {
            $type = @getimagesize($destination)[2] ?? null;
            $extension = strtolower(pathinfo($destination, PATHINFO_EXTENSION));
            if ((IMAGE_TYPES[$type] ?? '') !== ($extension === 'jpeg' ? 'jpg' : $extension)) {
                throw new RuntimeException(t('invalid_backup'));
            }
        }
    }
    if (fgetc($file) !== false || !isset($seen['posts.json'])) {
        throw new RuntimeException(t('invalid_backup'));
    }
    $posts = file_get_contents($stage . '/new/posts.json');
    $decoded = $posts === '' ? [] : json_decode($posts, true);
    if (!is_array($decoded) || !array_is_list($decoded)) {
        throw new RuntimeException(t('invalid_backup'));
    }
    foreach ($decoded as $post) {
        if (!is_array($post)) {
            throw new RuntimeException(t('invalid_backup'));
        }
        foreach (['id', 'title', 'content', 'image', 'created_at'] as $field) {
            if (isset($post[$field]) && !is_string($post[$field])) {
                throw new RuntimeException(t('invalid_backup'));
            }
        }
    }
    if ($settings['header_image'] !== '' && !isset($seen['uploads/' . $settings['header_image']])) {
        // A legacy installation may already have lost its header image during archiving.
        $settings['header_image'] = '';
    }
    writeFile($stage . '/new/switter-settings.php', settingsContents($settings), 0600);
}

function removeBackupStage(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }
    foreach (new FilesystemIterator($directory) as $entry) {
        if ($entry->isDir() && !$entry->isLink()) {
            removeBackupStage($entry->getPathname());
        } else {
            @unlink($entry->getPathname());
        }
    }
    @rmdir($directory);
}

function restoreBackup(array $upload): void
{
    $temp = input($upload, 'tmp_name');
    if (($upload['error'] ?? null) !== UPLOAD_ERR_OK || !is_uploaded_file($temp)) {
        throw new RuntimeException(t('backup_upload_error'));
    }
    $file = @fopen($temp, 'rb');
    if ($file === false) {
        throw new RuntimeException(t('backup_upload_error'));
    }
    $stage = BLOG_ROOT . '/.switter-restore-' . bin2hex(random_bytes(16));
    $cleanup = true;
    try {
        if (!@mkdir($stage, 0700)
            || !@mkdir($stage . '/new/archive/uploads', 0755, true)
            || !@mkdir($stage . '/new/uploads', 0755)
            || !@mkdir($stage . '/old', 0700)) {
            throw new RuntimeException(t('write_error'));
        }
        extractBackup($file, $stage);

        if (!@copy(ARCHIVE_DIR . '/index.php', $stage . '/new/archive/index.php')) {
            throw new RuntimeException(t('write_error'));
        }
        if (!is_file($stage . '/new/archive/styles.css')
            && !@copy(ARCHIVE_DIR . '/styles.css', $stage . '/new/archive/styles.css')) {
            throw new RuntimeException(t('write_error'));
        }

        $names = ['posts.json', 'uploads', 'archive', 'switter-settings.php'];
        foreach (['styles.css', 'favicon.png'] as $asset) {
            if (is_file($stage . '/new/' . $asset)) {
                $names[] = $asset;
            }
        }
        $saved = [];
        $installed = [];
        try {
            foreach ($names as $name) {
                $live = BLOG_ROOT . '/' . $name;
                if (file_exists($live) || is_link($live)) {
                    if (!@rename($live, $stage . '/old/' . $name)) {
                        throw new RuntimeException(t('write_error'));
                    }
                    $saved[] = $name;
                }
                if (!@rename($stage . '/new/' . $name, $live)) {
                    throw new RuntimeException(t('write_error'));
                }
                $installed[] = $name;
            }
        } catch (Throwable $failure) {
            foreach (array_reverse($installed) as $name) {
                $cleanup = @rename(BLOG_ROOT . '/' . $name, $stage . '/new/' . $name) && $cleanup;
            }
            foreach (array_reverse($saved) as $name) {
                $cleanup = @rename($stage . '/old/' . $name, BLOG_ROOT . '/' . $name) && $cleanup;
            }
            if (!$cleanup) {
                error_log('Switter restore rollback failed. Retained files at ' . $stage);
                throw new RuntimeException(t('rollback_error'), 0, $failure);
            }
            throw $failure;
        }
    } finally {
        fclose($file);
        if ($cleanup) {
            removeBackupStage($stage);
        }
    }
}

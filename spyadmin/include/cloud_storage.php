<?php
/**
 * Panel-Native Cloud Storage Layer for APKs
 * Stores uploaded APKs in a dedicated cloud directory, preserving exact bytes.
 */

require_once __DIR__ . '/env_helper.php';

function cloudGetStorageDir(): string {
    $configured = trim((string)getEnvVar('CLOUD_STORAGE_DIR', ''));
    $dir = $configured !== '' ? rtrim($configured, '/\\') : (dirname(__DIR__, 2) . '/storage/cloud/apk');
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    return $dir;
}

function cloudGetIndexFile(): string {
    return cloudGetStorageDir() . '/cloud_apks.json';
}

function cloudGetPublishedFile(): string {
    return cloudGetStorageDir() . '/cloud_published.json';
}

function cloudGetUrl(string $key): string {
    $docRootReal = realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: '';
    $spyadminReal = realpath(dirname(__DIR__)) ?: '';
    $prefix = ($docRootReal !== '' && $spyadminReal !== '' && $docRootReal === $spyadminReal) ? '' : '/spyadmin';
    return $prefix . '/include/cloud_download.php?key=' . rawurlencode($key);
}

function cloudGetPath(string $key): ?string {
    $safeKey = basename(trim($key));
    if ($safeKey === '' || $safeKey === '.' || $safeKey === '..' || !str_ends_with(strtolower($safeKey), '.apk')) {
        return null;
    }
    $baseDir = realpath(cloudGetStorageDir());
    if (!$baseDir) return null;
    $target = $baseDir . DIRECTORY_SEPARATOR . $safeKey;
    if (!file_exists($target) || !is_file($target)) {
        return null;
    }
    $realTarget = realpath($target);
    if (!$realTarget || !str_starts_with($realTarget, $baseDir . DIRECTORY_SEPARATOR)) {
        return null;
    }
    return $realTarget;
}

function cloudExists(string $key): bool {
    return cloudGetPath($key) !== null;
}

function cloudList(): array {
    $indexFile = cloudGetIndexFile();
    if (!file_exists($indexFile)) return [];
    $raw = @file_get_contents($indexFile);
    $list = $raw ? json_decode($raw, true) : [];
    if (!is_array($list)) return [];
    return array_values(array_filter($list, function ($item) {
        return is_array($item) && !empty($item['key']) && cloudExists((string)$item['key']);
    }));
}

function cloudUpload(string $tmpFilePath, string $originalName): array {
    $dir = cloudGetStorageDir();
    if (!is_dir($dir) || !is_writable($dir)) {
        return ['status' => 'error', 'message' => 'Cloud storage directory is not writable'];
    }

    $cleanName = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($originalName));
    if ($cleanName === '' || !str_ends_with(strtolower($cleanName), '.apk')) {
        $cleanName = 'app.apk';
    }

    $key = date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '_' . $cleanName;
    $destPath = $dir . DIRECTORY_SEPARATOR . $key;

    if (!@copy($tmpFilePath, $destPath)) {
        return ['status' => 'error', 'message' => 'Failed to write APK to cloud storage'];
    }
    @chmod($destPath, 0644);

    $size = filesize($destPath);
    $sha256 = hash_file('sha256', $destPath);

    $entry = [
        'key' => $key,
        'filename' => $cleanName,
        'size' => $size,
        'sha256' => $sha256,
        'uploaded_at' => date('Y-m-d H:i:s'),
        'url' => cloudGetUrl($key)
    ];

    $fp = @fopen(cloudGetIndexFile(), 'c+');
    if ($fp && flock($fp, LOCK_EX)) {
        $raw = stream_get_contents($fp);
        $list = $raw ? json_decode($raw, true) : [];
        if (!is_array($list)) $list = [];
        $list = array_values(array_filter($list, function ($item) {
            return is_array($item) && !empty($item['key']) && cloudExists((string)$item['key']);
        }));
        array_unshift($list, $entry);
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($list, JSON_PRETTY_PRINT));
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
    } else {
        if ($fp) fclose($fp);
        $list = cloudList();
        array_unshift($list, $entry);
        @file_put_contents(cloudGetIndexFile(), json_encode($list, JSON_PRETTY_PRINT), LOCK_EX);
    }

    return [
        'status' => 'success',
        'key' => $key,
        'filename' => $cleanName,
        'size' => $size,
        'sha256' => $sha256,
        'url' => cloudGetUrl($key)
    ];
}

function cloudDelete(string $key): bool {
    $path = cloudGetPath($key);
    $deleted = $path ? @unlink($path) : false;
    $list = array_values(array_filter(cloudList(), function ($item) use ($key) {
        return ($item['key'] ?? '') !== $key;
    }));
    @file_put_contents(cloudGetIndexFile(), json_encode($list, JSON_PRETTY_PRINT), LOCK_EX);
    return $deleted;
}

function cloudSetPublishedKey(string $key): bool {
    if (!cloudExists($key)) return false;
    $data = [
        'key' => $key,
        'url' => cloudGetUrl($key),
        'published_at' => date('Y-m-d H:i:s')
    ];
    return @file_put_contents(cloudGetPublishedFile(), json_encode($data, JSON_PRETTY_PRINT), LOCK_EX) !== false;
}

function cloudGetPublishedKey(): ?string {
    $pubFile = cloudGetPublishedFile();
    if (!file_exists($pubFile)) return null;
    $data = json_decode((string)@file_get_contents($pubFile), true);
    $key = $data['key'] ?? null;
    return ($key && cloudExists((string)$key)) ? (string)$key : null;
}

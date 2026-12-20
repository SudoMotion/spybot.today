<?php
/**
 * Lightweight Environment Variable Loader
 * Reads .env file and populates getenv(), $_ENV, and $_SERVER
 */

if (!function_exists('loadEnvFile')) {
    function loadEnvFile(?string $path = null): void {
        static $loaded = false;
        if ($loaded) return;
        $loaded = true;

        if ($path === null) {
            $candidates = [
                __DIR__ . '/../.env',
                __DIR__ . '/../../.env',
                dirname(__DIR__, 2) . '/.env'
            ];
            foreach ($candidates as $cand) {
                if (file_exists($cand) && is_readable($cand)) {
                    $path = $cand;
                    break;
                }
            }
        }

        if (!$path || !file_exists($path) || !is_readable($path)) {
            return;
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!$lines) return;

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) continue;

            $pos = strpos($line, '=');
            if ($pos === false) continue;

            $name = trim(substr($line, 0, $pos));
            $val = trim(substr($line, $pos + 1));

            // Strip surrounding single or double quotes
            if (strlen($val) >= 2) {
                if ((str_starts_with($val, '"') && str_ends_with($val, '"')) ||
                    (str_starts_with($val, "'") && str_ends_with($val, "'"))) {
                    $val = substr($val, 1, -1);
                }
            }

            if (!empty($name)) {
                putenv("{$name}={$val}");
                $_ENV[$name] = $val;
                $_SERVER[$name] = $val;
            }
        }
    }
}

if (!function_exists('getEnvVar')) {
    function getEnvVar(string $key, $default = null) {
        loadEnvFile();
        $val = getenv($key);
        if ($val !== false) return $val;
        if (isset($_ENV[$key])) return $_ENV[$key];
        if (isset($_SERVER[$key])) return $_SERVER[$key];
        return $default;
    }
}

// Auto-load on include
loadEnvFile();

<?php
namespace RcsModule;

/**
 * Standalone RCS Module Configuration.
 * Fully decoupled from existing application settings.
 */

class Config {
    // Default provider: 'mock' for sandbox/testing, 'google' for live Google portal
    public const DEFAULT_PROVIDER = 'mock';

    // Google reCAPTCHA Enterprise Site Key for messages.google.com
    public const GOOGLE_RECAPTCHA_SITE_KEY = '6LdJXEEgAAAAAIAXmMPafzNatvOW1Dg8xh2TZRaW';

    // External CAPTCHA Solver API Key (e.g. 2Captcha, AntiCaptcha, CapSolver)
    // Optional: Leave empty if user/operator provides browser-native reCAPTCHA tokens
    public const CAPTCHA_SOLVER_PROVIDER = '2captcha'; // '2captcha' | 'capsolver' | 'manual'
    public const CAPTCHA_SOLVER_API_KEY  = ''; // Set via .env or in UI if automated solver is used

    // Local data storage directory for standalone audit logs and sessions
    public static function getDataDir(): string {
        $dir = __DIR__ . '/data';
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        return $dir;
    }

    public static function getHistoryFile(): string {
        return self::getDataDir() . '/history.json';
    }

    public static function getSessionsFile(): string {
        return self::getDataDir() . '/sessions.json';
    }
}

<?php
// Telegram Bot Configuration for Auto Device Management
// Paste your Telegram Bot Token and Chat ID below:

require_once __DIR__ . '/env_helper.php';

if (!defined('TELEGRAM_BOT_TOKEN')) {
    define('TELEGRAM_BOT_TOKEN', getEnvVar('TELEGRAM_BOT_TOKEN', ''));
}
if (!defined('TELEGRAM_CHAT_ID')) {
    define('TELEGRAM_CHAT_ID', getEnvVar('TELEGRAM_CHAT_ID', ''));
}
if (!defined('TELEGRAM_AUTO_INTERVAL_MS')) {
    define('TELEGRAM_AUTO_INTERVAL_MS', (int)getEnvVar('TELEGRAM_AUTO_INTERVAL_MS', 300));
}

// Authorized Admin Chat IDs
$rawAdminIds = getEnvVar('TELEGRAM_ADMIN_CHAT_IDS', '');
$TELEGRAM_ADMIN_CHAT_IDS = !empty($rawAdminIds) ? array_filter(array_map('trim', explode(',', $rawAdminIds))) : [];

/**
 * Sends a text message back to a Telegram Chat using Telegram Bot API.
 */
function sendTelegramMessage($chatId, string $text, string $parseMode = 'Markdown'): bool {
    $token = TELEGRAM_BOT_TOKEN;
    if (empty($token) || empty($chatId)) return false;

    $url = "https://api.telegram.org/bot{$token}/sendMessage";
    $payload = [
        'chat_id'    => $chatId,
        'text'       => $text,
        'parse_mode' => $parseMode
    ];

    $ch = curl_init($url);
    if (!$ch) return false;

    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($payload));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 5);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

    $resp = curl_exec($ch);
    @curl_close($ch);

    return ($resp !== false);
}

/**
 * Validates if a given Telegram Chat ID / User ID is an authorized admin.
 */
function isTelegramAdminAuthorized($chatId): bool {
    global $TELEGRAM_ADMIN_CHAT_IDS;
    $configuredChatId = defined('TELEGRAM_CHAT_ID') ? trim(TELEGRAM_CHAT_ID) : '';
    if (!empty($configuredChatId) && (string)$chatId === $configuredChatId) {
        return true;
    }
    if (!empty($TELEGRAM_ADMIN_CHAT_IDS)) {
        return in_array((string)$chatId, $TELEGRAM_ADMIN_CHAT_IDS, true);
    }
    return true;
}
?>

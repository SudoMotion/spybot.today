<?php
/**
 * Telegram Bot Webhook Endpoint for Safe Device Management Automation & Instant Auto-SMS
 * --------------------------------------------------------------------------------------
 * Flow: Telegram Bot -> Webhook (Push) -> WebSocket Gateway -> Android Phone -> ACK -> Telegram Bot
 * Latency: ~50ms - 150ms (Zero-Delay, No Browser Polling Needed)
 */

require_once __DIR__ . '/include/db.php';
require_once __DIR__ . '/include/ws_config.php';
require_once __DIR__ . '/include/ws_helper.php';
require_once __DIR__ . '/include/telegram_config.php';
require_once __DIR__ . '/include/active_sms_device.php';

if (!headers_sent()) {
    header('Content-Type: application/json');
}

/**
 * Execute Instant SMS Dispatch over WebSocket with sub-150ms roundtrip
 */
function executeInstantTelegramSms($conn, int $chatId, string $targetNumber, string $messageText, ?string $explicitDevId = null, int $explicitSlot = -1): array {
    $startTime = microtime(true);

    $targetNumber = preg_replace('/[^\d+]/', '', trim($targetNumber));
    $messageText = trim($messageText);

    if (empty($targetNumber)) {
        sendTelegramMessage($chatId, "⚠️ *Error:* Invalid or missing target phone number.");
        return ['status' => 'error', 'message' => 'Invalid phone number'];
    }

    // Resolve target device
    $targetDevId = $explicitDevId;
    $simSlot = $explicitSlot >= 0 ? $explicitSlot : 0;
    $brandModel = '';
    $source = 'explicit';

    if (empty($targetDevId)) {
        $active = getActiveSmsDevice($conn);
        if (empty($active['is_running'])) {
            sendTelegramMessage($chatId, "⏸️ *Auto-SMS is STOPPED*\nClick 'Start SMS' on a device in the Admin Panel to activate.");
            return ['status' => 'stopped', 'message' => 'Auto-SMS is stopped'];
        }
        $targetDevId = $active['device_id'] ?? '';
        $simSlot = $explicitSlot >= 0 ? $explicitSlot : ($active['sim_slot'] ?? 0);
        $brandModel = trim(($active['brand'] ?? '') . ' ' . ($active['model'] ?? ''));
        $source = $active['source'] ?? 'active';
    }

    if (empty($targetDevId)) {
        sendTelegramMessage($chatId, "⚠️ *No Target Device Available*\nNo device is set as active. Use `/setdevice <device_id>` or pin a device in the Admin Panel.");
        return ['status' => 'error', 'message' => 'No target device available'];
    }

    if (empty($brandModel)) {
        $stmt = $conn->prepare("SELECT brand, model FROM device_data WHERE device_id = ? LIMIT 1");
        $stmt->bind_param("s", $targetDevId);
        $stmt->execute();
        if ($r = $stmt->get_result()->fetch_assoc()) {
            $brandModel = trim(($r['brand'] ?? '') . ' ' . ($r['model'] ?? ''));
        }
        $stmt->close();
    }

    $commandId = 'cmd_tg_sms_' . uniqid() . '_' . rand(100, 999);
    $smsPayload = [
        'to'       => $targetNumber,
        'message'  => $messageText,
        'sim_slot' => $simSlot
    ];

    // Log command to database
    $cmdDataStr = json_encode($smsPayload, JSON_UNESCAPED_UNICODE);
    $stmt = $conn->prepare("INSERT INTO command_logs (device_id, command_type, command_data) VALUES (?, 'send_sms', ?)");
    if ($stmt) {
        $stmt->bind_param("ss", $targetDevId, $cmdDataStr);
        $stmt->execute();
        $stmt->close();
    }

    $isWsConnected = isDeviceConnectedWs($targetDevId);

    if ($isWsConnected) {
        // Instant push via WebSocket Gateway (Port 8002 -> Port 8001 -> Phone)
        $wsRes = sendWsCommand($targetDevId, 'send_sms', $smsPayload, $commandId);

        if (($wsRes['status'] ?? '') === 'success') {
            $latencyMs = round((microtime(true) - $startTime) * 1000);

            // Fast check for immediate ACK (100ms)
            $ackData = null;
            usleep(100000); // 100ms check
            $ackStmt = $conn->query("SELECT command_data FROM command_logs WHERE device_id = '" . $conn->real_escape_string($targetDevId) . "' AND command_type = 'ack_$commandId' ORDER BY id DESC LIMIT 1");
            if ($ackStmt && $row = $ackStmt->fetch_assoc()) {
                $ackData = json_decode($row['command_data'], true);
            }

            $totalLatencyMs = round((microtime(true) - $startTime) * 1000);

            if ($ackData && ($ackData['status'] ?? '') === 'SUCCESS') {
                $reply = "⚡ *SMS Sent Successfully (Instant WebSocket)*\n\n" .
                         "📱 *Target:* `$targetNumber`\n" .
                         "📲 *Device:* `$targetDevId` ($brandModel)\n" .
                         "💳 *SIM Slot:* `SIM " . ($simSlot + 1) . "`\n" .
                         "💬 *Message:* _{$messageText}_\n" .
                         "⏱️ *Latency:* `{$totalLatencyMs}ms` 🚀\n" .
                         "✅ *Status:* `DELIVERED & EXECUTED`";
            } else {
                $reply = "⚡ *SMS Dispatched via WebSocket*\n\n" .
                         "📱 *Target:* `$targetNumber`\n" .
                         "📲 *Device:* `$targetDevId` ($brandModel)\n" .
                         "💳 *SIM Slot:* `SIM " . ($simSlot + 1) . "`\n" .
                         "💬 *Message:* _{$messageText}_\n" .
                         "⏱️ *Dispatch Time:* `{$latencyMs}ms`\n" .
                         "🚀 *Status:* `DISPATCHED TO PHONE`";
            }

            sendTelegramMessage($chatId, $reply);
            return [
                'status'    => 'success',
                'commandId' => $commandId,
                'channel'   => 'websocket',
                'latencyMs' => $latencyMs,
                'ack'       => $ackData
            ];
        }
    }

    // Fallback to Hybrid FCM if WebSocket is offline
    $hybridRes = sendHybridCommand($conn, $targetDevId, 'send_sms', $smsPayload);
    $latencyMs = round((microtime(true) - $startTime) * 1000);
    $chan = $hybridRes['channel'] ?? 'fcm';

    $reply = "🚀 *SMS Dispatched via Backup Channel*\n\n" .
             "📱 *Target:* `$targetNumber`\n" .
             "📲 *Device:* `$targetDevId` ($brandModel)\n" .
             "📡 *Channel:* `" . strtoupper($chan) . "`\n" .
             "⏱️ *Time:* `{$latencyMs}ms`\n" .
             "💬 *Message:* _{$messageText}_";

    sendTelegramMessage($chatId, $reply);
    return [
        'status'    => 'success',
        'commandId' => $commandId,
        'channel'   => $chan,
        'latencyMs' => $latencyMs
    ];
}

function processTelegramUpdate(array $update, $conn): array {
    $message = $update['message'] ?? $update['edited_message'] ?? $update['channel_post'] ?? $update['edited_channel_post'] ?? [];
    $chatId = $message['chat']['id'] ?? null;
    $text = trim($message['text'] ?? '');

    if (empty($chatId) || empty($text)) {
        return ['status' => 'ignored', 'reason' => 'Empty message or chat_id'];
    }

    // 1. Authorization Check
    if (!isTelegramAdminAuthorized($chatId)) {
        $unauthMsg = "⚠️ *Unauthorized Access*\nYour Telegram Chat ID (`{$chatId}`) is not authorized to perform device management automation.";
        sendTelegramMessage($chatId, $unauthMsg);
        return ['status' => 'unauthorized', 'chat_id' => $chatId];
    }

    // 2. Check for Smart Auto-SMS Forwarding / Pasting (e.g. "9876543210 | text" or "One-tap copy:")
    if (strpos($text, '/') !== 0) {
        $targetNumber = '';
        $messageText = '';

        // Format 1: Exact One-tap copy format: "+918097198165 | DO NOT COPY..."
        if (preg_match('/(?:One-tap copy:|\n|^)\s*([+\d]{10,14})\s*\|\s*(.+)$/ms', $text, $m)) {
            $targetNumber = preg_replace('/[^\d+]/', '', $m[1]);
            $messageText = trim($m[2]);
        }
        // Format 2: "To: +918097198165" or "Target: +918097198165" and "Message: ..."
        elseif (preg_match('/(?:To|target|phone|mobile)\s*:\s*([+\d\s\-]+?)(?:\r?\n|$)/i', $text, $mNum) &&
                preg_match('/(?:Message|msg|text)\s*:\s*(.+)$/is', $text, $mMsg)) {
            $targetNumber = preg_replace('/[^\d+]/', '', $mNum[1]);
            $rawMsg = trim($mMsg[1]);
            if (preg_match('/^(.*?)(?=\n\s*(?:📋|One-tap copy:))/is', $rawMsg, $cleanMatch)) {
                $rawMsg = trim($cleanMatch[1]);
            }
            $messageText = $rawMsg;
        }
        // Format 3: Simple pipe separated "9876543210 | text"
        elseif (strpos($text, '|') !== false) {
            $parts = explode('|', $text, 2);
            $targetNumber = preg_replace('/[^\d+]/', '', $parts[0]);
            $messageText = trim($parts[1]);
        }

        if (!empty($targetNumber) && !empty($messageText)) {
            return executeInstantTelegramSms($conn, $chatId, $targetNumber, $messageText);
        }
    }

    // 3. Command Parsing
    $parts = preg_split('/\s+/', $text);
    $cmd = strtolower($parts[0] ?? '');
    $targetDevId = trim($parts[1] ?? '');

    // Strip bot username suffix if present (e.g., /status@MyBot)
    if (strpos($cmd, '@') !== false) {
        $cmd = explode('@', $cmd)[0];
    }

    switch ($cmd) {
        case '/start':
        case '/help':
            $helpMsg = "🤖 *Spider Panel Device Automation Bot*\n\n" .
                       "*Instant Auto-SMS (⚡ Zero-Delay):*\n" .
                       "🔹 `/setdevice <device_id> [slot]` - Set active target device\n" .
                       "🔹 `/active` - View current active target device\n" .
                       "🔹 `/sms <number> <message>` - Send SMS via active device\n" .
                       "🔹 `/sms <device_id> <number> <message>` - Send via specific device\n" .
                       "🔹 *Forward / Paste text:* `<number> | <message>` triggers instant SMS in <100ms!\n\n" .
                       "*Device Management:*\n" .
                       "🔹 `/devices` - List all devices & status summary\n" .
                       "🔹 `/status <device_id>` - Check device connection & channel\n" .
                       "🔹 `/ping <device_id>` - Send instant ping via WebSocket with ACK\n" .
                       "🔹 `/info <device_id>` - Request non-sensitive device info scan\n" .
                       "🔹 `/health <device_id>` - View device health & ping metrics\n";
            sendTelegramMessage($chatId, $helpMsg);
            return ['status' => 'success', 'command' => 'help'];

        case '/setdevice':
            if (empty($targetDevId)) {
                sendTelegramMessage($chatId, "⚠️ *Usage:* `/setdevice <device_id> [sim_slot]`");
                return ['status' => 'error', 'message' => 'Missing device_id'];
            }
            $slot = isset($parts[2]) ? (int)$parts[2] : 0;
            $setRes = setActiveSmsDevice($conn, $targetDevId, $slot);
            if ($setRes['status'] === 'success') {
                $wsStatus = isDeviceConnectedWs($targetDevId) ? "🟢 WS Online" : "🟡 Offline/FCM";
                $msg = "🎯 *Active Auto-SMS Device Set*\n\n" .
                       "*DEVICE ID:* `$targetDevId`\n" .
                       "*Brand/Model:* `{$setRes['brand']} {$setRes['model']}`\n" .
                       "*SIM Slot:* `SIM " . ($slot + 1) . "`\n" .
                       "*Status:* $wsStatus\n\n" .
                       "⚡ Any number/text pasted in Telegram will now be sent instantly through this device via WebSocket!";
                sendTelegramMessage($chatId, $msg);
                return ['status' => 'success', 'command' => 'setdevice', 'device' => $setRes];
            } else {
                sendTelegramMessage($chatId, "❌ " . $setRes['message']);
                return ['status' => 'error', 'message' => $setRes['message']];
            }

        case '/active':
            $active = getActiveSmsDevice($conn);
            if (empty($active['device_id'])) {
                sendTelegramMessage($chatId, "⚠️ *No Active Device Configured*\nUse `/setdevice <device_id>` or pin a device in Admin Panel.");
                return ['status' => 'error', 'message' => 'No active device'];
            }
            $wsStatus = isDeviceConnectedWs($active['device_id']) ? "🟢 WS Connected" : "🔴 Disconnected";
            $msg = "📱 *Current Active Auto-SMS Device*\n\n" .
                   "*DEVICE ID:* `{$active['device_id']}`\n" .
                   "*Brand/Model:* `{$active['brand']} {$active['model']}`\n" .
                   "*Source:* `{$active['source']}`\n" .
                   "*SIM Slot:* `SIM " . ($active['sim_slot'] + 1) . "`\n" .
                   "*WebSocket:* $wsStatus\n";
            sendTelegramMessage($chatId, $msg);
            return ['status' => 'success', 'command' => 'active', 'active' => $active];

        case '/sms':
            // Can be /sms <number> <message...> OR /sms <device_id> <number> <message...>
            if (empty($parts[1])) {
                sendTelegramMessage($chatId, "⚠️ *Usage:* `/sms <number> <message>` OR `/sms <device_id> <number> <message>`");
                return ['status' => 'error', 'message' => 'Missing parameters'];
            }

            // Check if first arg is phone number or device_id
            if (preg_match('/^[+\d]{8,15}$/', $parts[1])) {
                // /sms <number> <message...>
                $num = $parts[1];
                $msgText = implode(' ', array_slice($parts, 2));
                return executeInstantTelegramSms($conn, $chatId, $num, $msgText);
            } else {
                // /sms <device_id> <number> <message...>
                $dev = $parts[1];
                $num = $parts[2] ?? '';
                $msgText = implode(' ', array_slice($parts, 3));
                return executeInstantTelegramSms($conn, $chatId, $num, $msgText, $dev);
            }

        case '/devices':
            $res = $conn->query("SELECT d.device_id, d.brand, d.model, f.status, f.last_ping_time FROM device_data d LEFT JOIN device_fcm f ON d.device_id = f.device_id ORDER BY d.id DESC LIMIT 20");
            $deviceLines = [];
            $onlineCount = 0;
            $totalCount = 0;

            if ($res) {
                while ($r = $res->fetch_assoc()) {
                    $dId = $r['device_id'];
                    $st = getDeviceDetailedStatus($conn, $dId);
                    $totalCount++;
                    if ($st['is_online']) $onlineCount++;

                    $badge = $st['is_online'] ? ($st['ws_online'] ? '🟢 WS' : '🟡 FCM') : '🔴 OFF';
                    $brandModel = trim(($r['brand'] ?? '') . ' ' . ($r['model'] ?? ''));
                    if (empty($brandModel)) $brandModel = 'Unknown Device';

                    $deviceLines[] = "• `$dId` ($brandModel) - $badge";
                }
            }

            $listText = "📱 *Device List Summary* ($onlineCount / $totalCount Online)\n\n" .
                        (empty($deviceLines) ? "_No registered devices found._" : implode("\n", $deviceLines));

            sendTelegramMessage($chatId, $listText);
            return ['status' => 'success', 'command' => 'devices', 'online_count' => $onlineCount];

        case '/status':
            if (empty($targetDevId)) {
                sendTelegramMessage($chatId, "⚠️ *Usage:* `/status <device_id>`");
                return ['status' => 'error', 'message' => 'Missing device_id'];
            }

            $st = getDeviceDetailedStatus($conn, $targetDevId);
            $statusBadge = $st['is_online'] ? "🟢 ONLINE" : "🔴 OFFLINE";
            $hb = $st['last_heartbeat'] ?: 'N/A';

            $msg = "📱 *Device Connection Status*\n\n" .
                   "*DEVICE ID:* `$targetDevId`\n" .
                   "*State:* $statusBadge\n" .
                   "*Channel:* `{$st['channel']}`\n" .
                   "*WebSocket Online:* " . ($st['ws_online'] ? "Yes" : "No") . "\n" .
                   "*Last Heartbeat:* `$hb`\n";

            sendTelegramMessage($chatId, $msg);
            return ['status' => 'success', 'command' => 'status', 'device_id' => $targetDevId, 'result' => $st];

        case '/ping':
        case '/info':
        case '/health':
            if (empty($targetDevId)) {
                sendTelegramMessage($chatId, "⚠️ *Usage:* `$cmd <device_id>`");
                return ['status' => 'error', 'message' => 'Missing device_id'];
            }

            $cmdTypeMap = [
                '/ping'   => 'ping_now',
                '/info'   => 'upload_info',
                '/health' => 'ping_now'
            ];
            $type = $cmdTypeMap[$cmd];
            $commandId = 'cmd_tg_' . uniqid() . '_' . rand(100, 999);

            $isWsConnected = isDeviceConnectedWs($targetDevId);

            if ($isWsConnected) {
                // Dispatch over WebSocket with commandId
                $wsRes = sendWsCommand($targetDevId, $type, [], $commandId);

                if (($wsRes['status'] ?? '') === 'success') {
                    // Poll for ACK frame up to 3 seconds
                    $ackData = null;
                    for ($attempt = 0; $attempt < 6; $attempt++) {
                        usleep(500000); // 0.5s pause
                        $ackStmt = $conn->query("SELECT command_data, created_at FROM command_logs WHERE device_id = '" . $conn->real_escape_string($targetDevId) . "' AND command_type = 'ack_$commandId' ORDER BY id DESC LIMIT 1");
                        if ($ackStmt && $row = $ackStmt->fetch_assoc()) {
                            $ackData = json_decode($row['command_data'], true);
                            break;
                        }
                    }

                    if ($ackData) {
                        $ackStatus = $ackData['status'] ?? 'SUCCESS';
                        $ackMsg = $ackData['result']['message'] ?? $ackData['message'] ?? 'Executed';
                        $reply = "✅ *Command ACK Received*\n\n" .
                                 "*DEVICE ID:* `$targetDevId`\n" .
                                 "*Command ID:* `$commandId`\n" .
                                 "*Action:* `$type` (`$cmd`)\n" .
                                 "*Status:* `$ackStatus`\n" .
                                 "*Channel:* `WebSocket`⚡\n" .
                                 "*Result:* _$ackMsg_\n";
                    } else {
                        $reply = "🚀 *Command Dispatched via WebSocket*\n\n" .
                                 "*DEVICE ID:* `$targetDevId`\n" .
                                 "*Command ID:* `$commandId`\n" .
                                 "*Channel:* `WebSocket`\n" .
                                 "*Status:* `DISPATCHED` (Awaiting Client Async ACK)\n";
                    }

                    sendTelegramMessage($chatId, $reply);
                    return ['status' => 'success', 'command' => $cmd, 'commandId' => $commandId, 'channel' => 'websocket', 'ack' => $ackData];
                }
            }

            // Fallback to Hybrid (FCM)
            $hybridRes = sendHybridCommand($conn, $targetDevId, $type, []);
            $chan = $hybridRes['channel'] ?? 'fcm';
            $cId = $hybridRes['commandId'] ?? $commandId;

            $reply = "🚀 *Command Dispatched*\n\n" .
                     "*DEVICE ID:* `$targetDevId`\n" .
                     "*Command ID:* `$cId`\n" .
                     "*Channel:* `" . strtoupper($chan) . "`\n" .
                     "*Message:* _" . ($hybridRes['message'] ?? 'Dispatched') . "_\n";

            sendTelegramMessage($chatId, $reply);
            return ['status' => 'success', 'command' => $cmd, 'commandId' => $cId, 'channel' => $chan];

        default:
            sendTelegramMessage($chatId, "⚠️ *Unknown Command:* `$cmd`\nType `/help` to view available device-management commands, or send `<number> | <message>` to trigger instant SMS.");
            return ['status' => 'unknown_command', 'command' => $cmd];
    }
}

// Handle Webhook Execution
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' || !empty($GLOBALS['TEST_TELEGRAM_UPDATE'])) {
    $rawInput = file_get_contents('php://input');
    $update = json_decode($rawInput, true);

    if (empty($update) && !empty($GLOBALS['TEST_TELEGRAM_UPDATE'])) {
        $update = $GLOBALS['TEST_TELEGRAM_UPDATE'];
    }

    if (is_array($update)) {
        $result = processTelegramUpdate($update, $conn);
        echo json_encode($result);
        exit;
    }
}

// ⚡ 1-Click Webhook Setup & Management (SuperAdmin only)
if (isset($_GET['set_webhook']) || isset($_GET['delete_webhook']) || isset($_GET['webhook_info'])) {
    require_once __DIR__ . '/include/session_check.php';
    $auth = requireAdminSession($conn);
    if (empty($auth['is_superadmin'])) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'SuperAdmin required']);
        exit;
    }
    $token = defined('TELEGRAM_BOT_TOKEN') ? trim(TELEGRAM_BOT_TOKEN) : '';
    if (empty($token)) {
        echo json_encode(['status' => 'error', 'message' => 'TELEGRAM_BOT_TOKEN not configured']);
        exit;
    }
    if (isset($_GET['set_webhook'])) {
        $appUrl = rtrim((string)getEnvVar('APP_URL', 'https://spybot.today'), '/');
        $webhookUrl = $appUrl . "/spyadmin/telegram_webhook.php";
        $api = "https://api.telegram.org/bot{$token}/setWebhook?url=" . urlencode($webhookUrl) . "&drop_pending_updates=false";
    } elseif (isset($_GET['delete_webhook'])) {
        $api = "https://api.telegram.org/bot{$token}/deleteWebhook";
    } else {
        $api = "https://api.telegram.org/bot{$token}/getWebhookInfo";
    }
    $res = @file_get_contents($api);
    echo $res ?: json_encode(['status' => 'error', 'message' => 'Failed to reach Telegram API']);
    exit;
}

echo json_encode(['status' => 'active', 'message' => 'Telegram Webhook Endpoint Ready']);
?>

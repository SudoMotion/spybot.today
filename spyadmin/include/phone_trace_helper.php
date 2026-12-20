<?php
// phone_trace_helper.php - Shared helper for tracing phone numbers directly without shell exec/curl

if (!function_exists('formatSimPhoneNumber')) {
    function formatSimPhoneNumber($raw): string
    {
        if (empty($raw) || strtoupper(trim((string)$raw)) === 'N/A' || trim((string)$raw) === 'null') {
            return 'N/A';
        }
        $raw = trim((string)$raw);
        $digits = preg_replace('/\D+/', '', $raw);
        if (empty($digits) || strlen($digits) < 7) {
            return 'N/A';
        }
        if (preg_match('/(?:91)?([6-9]\d{9})$/', $digits, $m)) {
            return '+91' . $m[1];
        }
        if (str_starts_with($raw, '+')) {
            return '+' . $digits;
        }
        if (strlen($digits) === 10) {
            return '+91' . $digits;
        }
        return '+' . $digits;
    }
}

if (!function_exists('normalizeMobile')) {
    function normalizeMobile($num)
    {
        if (!is_string($num) && !is_numeric($num)) {
            return '';
        }
        $num = preg_replace('/\D+/', '', (string)$num);

        if (strlen($num) > 10 && str_starts_with($num, '91')) {
            return substr($num, -10);
        }

        if (strlen($num) > 10) {
            return substr($num, -10);
        }

        return $num;
    }
}

if (!function_exists('normalizeKeys')) {
    function normalizeKeys($arr)
    {
        if (!is_array($arr)) {
            return $arr;
        }
        $out = [];
        foreach ($arr as $k => $v) {
            $k = trim($k);
            $out[$k] = is_array($v) ? normalizeKeys($v) : $v;
        }
        return $out;
    }
}

if (!function_exists('normalizeTimestamp')) {
    function normalizeTimestamp($ts)
    {
        if (!$ts || !is_string($ts))
            return null;
        $ts = preg_replace('/\s+/', ' ', trim($ts));
        $time = strtotime($ts);
        return $time ? date('Y-m-d H:i:s', $time) : null;
    }
}

if (!function_exists('fetchAndSave')) {
    function fetchAndSave($conn, $mobile, $device_id)
    {
        if (!$conn) {
            return ['mobile' => $mobile, 'success' => false, 'msg' => 'Database unavailable'];
        }

        $apiKey = 'SPIDER';
        $apiUrl = 'https://api.subhxcosmo.in/api?key=' . urlencode($apiKey) . '&type=mobile&term=' . urlencode($mobile);

        $ch = curl_init($apiUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36'
        ]);

        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($code !== 200 || !$resp) {
            $msg = "HTTP $code / " . ($err ?: 'Empty response');
            if ($code === 402) {
                $msg = "NumAPI: Payment Required (Subscription Expired)";
            } elseif ($code === 403) {
                $msg = "NumAPI: Access Denied / Invalid Key";
            }
            return ['mobile' => $mobile, 'success' => false, 'msg' => $msg];
        }

        $cleanResp = preg_replace('/^\xEF\xBB\xBF/', '', trim($resp));
        $data = json_decode($cleanResp, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            @file_put_contents(__DIR__ . '/trace_debug.log', date('Y-m-d H:i:s') . " | mobile: $mobile | code: $code\nFULL RESP:\n" . $resp . "\n====================\n\n", FILE_APPEND);

            if (stripos($cleanResp, 'SUBSCRIPTION UPDATE REQUIRED') !== false || stripos($cleanResp, 'subscription has ended') !== false) {
                return ['mobile' => $mobile, 'success' => false, 'msg' => 'NumAPI Subscription Expired (Renew: @crystaapi)'];
            }

            $textOnly = preg_replace('/<style\b[^>]*>.*?<\/style>/is', '', $cleanResp);
            $textOnly = preg_replace('/<script\b[^>]*>.*?<\/script>/is', '', $textOnly);
            $cleanMsg = trim(preg_replace('/\s+/', ' ', strip_tags($textOnly)));
            if (empty($cleanMsg)) {
                $cleanMsg = "API returned invalid non-JSON response";
            } elseif (strlen($cleanMsg) > 80) {
                $cleanMsg = substr($cleanMsg, 0, 77) . '...';
            }
            return ['mobile' => $mobile, 'success' => false, 'msg' => $cleanMsg];
        }

        $data = normalizeKeys($data);

        $records = [];
        if (isset($data['result']['results']) && is_array($data['result']['results'])) {
            $records = $data['result']['results'];
        } elseif (isset($data['result']) && is_array($data['result'])) {
            if (isset($data['result'][0])) {
                $records = $data['result'];
            } elseif (!empty($data['result'])) {
                $records = [$data['result']];
            }
        } elseif (isset($data['results']) && is_array($data['results'])) {
            $records = $data['results'];
        } elseif (isset($data['data']) && is_array($data['data'])) {
            $records = isset($data['data'][0]) ? $data['data'] : [$data['data']];
        }

        if (empty($records)) {
            $msg = $data['message'] ?? $data['msg'] ?? ($data['result']['message'] ?? $data['result']['msg'] ?? 'No result found');
            return ['mobile' => $mobile, 'success' => false, 'msg' => $msg];
        }

        $getVal = function (array $arr, array $keys, $default = '') {
            foreach ($keys as $k) {
                if (isset($arr[$k]) && $arr[$k] !== null && $arr[$k] !== '') {
                    return trim((string)$arr[$k]);
                }
            }
            $lowerKeys = array_map('strtolower', $keys);
            foreach ($arr as $ak => $av) {
                if ($av !== null && $av !== '' && in_array(strtolower(trim($ak)), $lowerKeys, true)) {
                    return trim((string)$av);
                }
            }
            return $default;
        };

        $r = null;
        foreach ($records as $item) {
            if (!is_array($item)) continue;
            $numVal = normalizeMobile($getVal($item, ['num', 'mobile', 'phone', 'contact']));
            if ($numVal === $mobile) {
                $r = $item;
                break;
            }
        }
        if (!$r) {
            $r = is_array($records[0]) ? $records[0] : [];
        }

        $stmt = $conn->prepare("
            INSERT INTO api_phone_data
            (
                device_id,
                mobile,
                name,
                fname,
                address,
                alt,
                circle,
                unique_id,
                id_number,
                api_source,
                api_timestamp,
                raw_json
            )
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                device_id = VALUES(device_id),
                name = VALUES(name),
                fname = VALUES(fname),
                address = VALUES(address),
                alt = VALUES(alt),
                circle = VALUES(circle),
                unique_id = VALUES(unique_id),
                id_number = VALUES(id_number),
                api_source = VALUES(api_source),
                api_timestamp = VALUES(api_timestamp),
                raw_json = VALUES(raw_json),
                updated_at = CURRENT_TIMESTAMP
        ");

        if (!$stmt) {
            return ['mobile' => $mobile, 'success' => false, 'msg' => 'SQL prepare failed: ' . $conn->error];
        }

        $ts = normalizeTimestamp($data['timestamp'] ?? null);
        $raw = json_encode($data, JSON_UNESCAPED_UNICODE);
        $p_device_id = (string)$device_id;
        $p_mobile = (string)$mobile;
        $p_name = $getVal($r, ['NAME', 'name', 'full_name', 'username']);
        $p_fname = $getVal($r, ['fname', 'father_name', 'father', 'parent']);
        $p_address = $getVal($r, ['ADDRESS', 'address', 'loc', 'location']);
        $p_alt = normalizeMobile($getVal($r, ['alt', 'alt_mobile', 'alternate', 'alt_num']));
        $p_circle = $getVal($r, ['circle', 'operator', 'telecom_circle']);
        $p_uid = $getVal($r, ['aadhar', 'aadhaar', 'id_number', 'id', 'unique_id']);
        if (empty($p_uid)) {
            $p_uid = $mobile;
        }
        $p_idno = $getVal($r, ['id_number', 'aadhar', 'aadhaar', 'id']);
        if (empty($p_idno)) {
            $p_idno = $p_uid;
        }
        $p_source = (string)($data['source']['provider'] ?? $data['owner'] ?? 'subhxcosmo');
        $p_ts = (string)($ts ?? date('Y-m-d H:i:s'));
        $p_raw = (string)$raw;

        $stmt->bind_param(
            'ssssssssssss',
            $p_device_id,
            $p_mobile,
            $p_name,
            $p_fname,
            $p_address,
            $p_alt,
            $p_circle,
            $p_uid,
            $p_idno,
            $p_source,
            $p_ts,
            $p_raw
        );

        if (!$stmt->execute()) {
            $err = $stmt->error;
            $stmt->close();
            return ['mobile' => $mobile, 'success' => false, 'msg' => $err];
        }

        $affected = $stmt->affected_rows;
        $stmt->close();

        $status = 'unchanged';
        if ($affected === 1)
            $status = 'inserted';
        elseif ($affected === 2)
            $status = 'updated';

        return [
            'mobile' => $mobile,
            'success' => true,
            'status' => $status,
            'alt_mobile' => $p_alt
        ];
    }
}

if (!function_exists('executeTraceNumbers')) {
    function executeTraceNumbers($conn, array $numbers, string $deviceId, int $maxTraces = 6)
    {
        if (empty($numbers) || empty($deviceId)) {
            return [];
        }

        // Normalize initial numbers
        $cleanNumbers = [];
        foreach ($numbers as $n) {
            $norm = normalizeMobile(trim((string)$n));
            if (strlen($norm) === 10) {
                $cleanNumbers[] = $norm;
            }
        }
        $cleanNumbers = array_unique(array_filter($cleanNumbers));
        if (empty($cleanNumbers)) {
            return [];
        }

        $results = [];
        $queue = array_values($cleanNumbers);
        $processed = [];

        while (!empty($queue) && count($processed) < $maxTraces) {
            $num = array_shift($queue);

            if (in_array($num, $processed)) {
                continue;
            }

            $processed[] = $num;

            // Check if already in DB for this exact number:
            // If already exists, update device_id to link with current device, else fetch from API
            $chk = $conn->prepare("SELECT id FROM api_phone_data WHERE mobile = ? LIMIT 1");
            $existsInDb = false;
            if ($chk) {
                $chk->bind_param("s", $num);
                $chk->execute();
                $chk->store_result();
                if ($chk->num_rows > 0) {
                    $existsInDb = true;
                }
                $chk->free_result();
                $chk->close();
            }

            if ($existsInDb) {
                // Simply link existing record with the current device_id
                $upd = $conn->prepare("UPDATE api_phone_data SET device_id = ?, updated_at = CURRENT_TIMESTAMP WHERE mobile = ?");
                if ($upd) {
                    $upd->bind_param("ss", $deviceId, $num);
                    $upd->execute();
                    $upd->close();
                }
                $results[] = ['mobile' => $num, 'success' => true, 'status' => 'relinked'];
            } else {
                // Fetch fresh from Subhxcosmo API
                $res = fetchAndSave($conn, $num, $deviceId);
                $results[] = $res;

                if (!empty($res['success']) && !empty($res['alt_mobile'])) {
                    $alt = normalizeMobile($res['alt_mobile']);
                    if (strlen($alt) === 10 && !in_array($alt, $processed) && !in_array($alt, $queue)) {
                        $queue[] = $alt;
                    }
                }
            }
        }

        return $results;
    }
}

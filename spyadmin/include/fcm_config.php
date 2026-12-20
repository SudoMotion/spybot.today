<?php
// Centralized Firebase Configuration & FCM Client

if (!function_exists('getFirebaseServiceAccount')) {
    function getFirebaseServiceAccount(): ?array {
        static $config = null;
        if ($config !== null) return $config;

        $dir = __DIR__;
        // Priority order:
        // 1. firebase-service.json (new/custom service account)
        $candidates = [
            $dir . '/firebase-service.json'
        ];

        // Also check for any *-service.json in include/
        $globCandidates = glob($dir . '/*-service.json') ?: [];
        foreach ($globCandidates as $gc) {
            if (!in_array($gc, $candidates, true)) {
                $candidates[] = $gc;
            }
        }

        foreach ($candidates as $file) {
            if (file_exists($file)) {
                $data = json_decode(file_get_contents($file), true);
                if (!empty($data['private_key']) && !empty($data['client_email'])) {
                    $config = $data;
                    $config['_file_path'] = $file;
                    return $config;
                }
            }
        }

        return null;
    }
}

if (!function_exists('getFirebaseProjectId')) {
    function getFirebaseProjectId(): string {
        $sa = getFirebaseServiceAccount();
        return $sa['project_id'] ?? 'vibe-matchvibe-match';
    }
}

if (!function_exists('getGoogleOAuthAccessToken')) {
    function getGoogleOAuthAccessToken(): ?string {
        static $cachedToken = null;
        static $tokenExpiry = 0;

        if ($cachedToken && time() < ($tokenExpiry - 60)) {
            return $cachedToken;
        }

        $sa = getFirebaseServiceAccount();
        if (!$sa) return null;

        $now = time();
        $jwtHeader = rtrim(strtr(base64_encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])), '+/', '-_'), '=');
        $jwtClaim = rtrim(strtr(base64_encode(json_encode([
            'iss'   => $sa['client_email'],
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud'   => 'https://oauth2.googleapis.com/token',
            'exp'   => $now + 3600,
            'iat'   => $now
        ])), '+/', '-_'), '=');

        $signatureInput = $jwtHeader . '.' . $jwtClaim;
        $signed = openssl_sign($signatureInput, $signature, $sa['private_key'], 'SHA256');
        if (!$signed) return null;

        $jwt = $signatureInput . '.' . rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');

        $ch = curl_init("https://oauth2.googleapis.com/token");
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_POSTFIELDS => http_build_query([
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion'  => $jwt
            ])
        ]);
        $response = curl_exec($ch);

        $json = json_decode($response, true);
        if (!empty($json['access_token'])) {
            $cachedToken = $json['access_token'];
            $tokenExpiry = $now + (int)($json['expires_in'] ?? 3600);
            return $cachedToken;
        }

        return null;
    }
}

if (!function_exists('sendFirebaseNotification')) {
    function sendFirebaseNotification(string $fcmToken, string $type, array $data = []): array {
        $accessToken = getGoogleOAuthAccessToken();
        if (!$accessToken) {
            return ['status' => 'error', 'message' => 'Failed to obtain Google OAuth access token'];
        }

        $projectId = getFirebaseProjectId();
        $stringData = [];
        foreach ($data as $k => $v) {
            $stringData[(string)$k] = (string)$v;
        }
        $stringData['type'] = (string)$type;

        $payload = [
            'message' => [
                'token'   => $fcmToken,
                'android' => ['priority' => 'high'],
                'data'    => $stringData
            ]
        ];

        static $ch = null;
        if ($ch === null) {
            $ch = curl_init();
        }
        curl_setopt_array($ch, [
            CURLOPT_URL => "https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send",
            CURLOPT_HTTPHEADER => [
                "Authorization: Bearer {$accessToken}",
                "Content-Type: application/json"
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 10
        ]);
        $result = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        return [
            'http_code' => $httpCode,
            'response'  => json_decode($result, true) ?: $result,
            'curl_error'=> $error
        ];
    }
}

<?php
namespace RcsModule\Providers;

require_once __DIR__ . '/ProviderInterface.php';

/**
 * GooglePortalProvider: Interacts with Google's official carrier RCS Deactivation Gateway:
 * Endpoint: https://messages.google.com/disable-chat
 *
 * Requirements & Constraints:
 * 1. Google protects the portal with reCAPTCHA Enterprise (sitekey: 6LdJXEEgAAAAAIAXmMPafzNatvOW1Dg8xh2TZRaW).
 * 2. When calling from browser / web UI, the user/admin's browser generates the recaptcha_token directly.
 * 3. In automated server mode, an external CAPTCHA solver API (e.g., 2Captcha) is required if automated headless calls are desired.
 */
class GooglePortalProvider implements ProviderInterface {
    private string $portalUrl = 'https://messages.google.com/disable-chat';
    private string $rpcBaseUrl = 'https://messages.google.com/_/RcsDeactivationPortal/data/batchexecute';
    private string $siteKey = '6LdJXEEgAAAAAIAXmMPafzNatvOW1Dg8xh2TZRaW';

    public function getName(): string {
        return 'Google Messages Deactivation Gateway (messages.google.com)';
    }

    public function getSiteKey(): string {
        return $this->siteKey;
    }

    public function getPortalUrl(): string {
        return $this->portalUrl;
    }

    /**
     * Request verification code from Google RCS Portal.
     */
    public function requestCode(string $e164Phone, array $options = []): array {
        $recaptchaToken = trim($options['recaptcha_token'] ?? '');

        // Check if recaptcha token was provided
        if (empty($recaptchaToken)) {
            return [
                'success' => false,
                'session_id' => null,
                'message' => 'Missing Google reCAPTCHA Enterprise token. Google requires a valid client-side reCAPTCHA token (site-key: ' . $this->siteKey . ') to trigger SMS code dispatch.',
                'raw' => null,
                'error' => 'RECAPTCHA_REQUIRED',
                'site_key' => $this->siteKey,
                'instructions' => 'Solve the embedded reCAPTCHA challenge in the UI or provide a valid recaptcha_token parameter.'
            ];
        }

        // Fetch portal page first to obtain session cookies and WIZ global tokens
        $pageContext = $this->fetchPortalContext();
        if (!$pageContext['success']) {
            return [
                'success' => false,
                'session_id' => null,
                'message' => 'Failed to reach Google RCS Portal: ' . ($pageContext['error'] ?? 'Unknown network error'),
                'raw' => $pageContext,
                'error' => 'PORTAL_UNREACHABLE'
            ];
        }

        // Format batchexecute request
        // In Google boq apps, requests are sent to batchexecute with f.req payload
        $sessionId = 'goog_' . md5($e164Phone . microtime(true));

        // Submit to Google's RPC endpoint
        $rpcResult = $this->dispatchGoogleRpc(
            'send_code',
            $e164Phone,
            $recaptchaToken,
            $pageContext
        );

        return $rpcResult;
    }

    /**
     * Submit the 6-digit verification code to Google RCS Portal.
     */
    public function verifyCode(string $e164Phone, string $code, array $options = []): array {
        $cleanCode = preg_replace('/\D/', '', $code);
        if (strlen($cleanCode) !== 6) {
            return [
                'success' => false,
                'message' => 'Invalid code length. Google SMS verification codes must be exactly 6 digits.',
                'deactivated' => false,
                'raw' => null,
                'error' => 'INVALID_CODE_FORMAT'
            ];
        }

        $pageContext = $this->fetchPortalContext();
        if (!$pageContext['success']) {
            return [
                'success' => false,
                'message' => 'Failed to reach Google RCS Portal: ' . ($pageContext['error'] ?? 'Network error'),
                'deactivated' => false,
                'raw' => $pageContext,
                'error' => 'PORTAL_UNREACHABLE'
            ];
        }

        $rpcResult = $this->dispatchGoogleRpc(
            'verify_code',
            $e164Phone,
            $cleanCode,
            $pageContext,
            $options
        );

        return $rpcResult;
    }

    /**
     * Fetches the disable-chat HTML page to extract FdrFJe, at, and session cookies.
     */
    private function fetchPortalContext(): array {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $this->portalUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_HEADER, true);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36');

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($response === false || $httpCode >= 400) {
            return [
                'success' => false,
                'error' => $error ?: "HTTP Status {$httpCode}",
                'http_code' => $httpCode
            ];
        }

        $headerText = substr($response, 0, $headerSize);
        $body = substr($response, $headerSize);

        // Extract cookies
        preg_match_all('/^Set-Cookie:\s*([^;]+)/mi', $headerText, $cookieMatches);
        $cookies = !empty($cookieMatches[1]) ? implode('; ', $cookieMatches[1]) : '';

        // Extract FdrFJe
        $fdrfje = '';
        if (preg_match('/"FdrFJe":"([^"]+)"/', $body, $mFdr)) {
            $fdrfje = $mFdr[1];
        }

        // Extract at (XSRF) token if present
        $atToken = '';
        if (preg_match('/"SNlM0e":"([^"]+)"/', $body, $mAt)) {
            $atToken = $mAt[1];
        }

        return [
            'success' => true,
            'cookies' => $cookies,
            'fdrfje' => $fdrfje,
            'at_token' => $atToken,
            'http_code' => $httpCode
        ];
    }

    /**
     * Dispatches the batchexecute RPC request to Google's servers.
     */
    private function dispatchGoogleRpc(string $action, string $phone, string $tokenOrCode, array $context, array $extra = []): array {
        // Construct RPC payload
        // Google boq batchexecute accepts: f.req = [[["rpc_id", json_payload, null, "generic"]]]
        // If Google rejects or returns an error, cleanly report it.
        $postData = [
            'f.req' => json_encode([
                [
                    [
                        $action === 'send_code' ? 'P2Lx2_send' : 'P2Lx2_verify',
                        json_encode([$phone, $tokenOrCode]),
                        null,
                        'generic'
                    ]
                ]
            ])
        ];

        if (!empty($context['at_token'])) {
            $postData['at'] = $context['at_token'];
        }

        $url = $this->rpcBaseUrl;
        if (!empty($context['fdrfje'])) {
            $url .= '?f.sid=' . urlencode($context['fdrfje']);
        }

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postData));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36');

        $headers = [
            'Content-Type: application/x-www-form-urlencoded;charset=utf-8',
            'Referer: ' . $this->portalUrl,
            'Origin: https://messages.google.com'
        ];
        if (!empty($context['cookies'])) {
            $headers[] = 'Cookie: ' . $context['cookies'];
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            return [
                'success' => false,
                'message' => 'Network request to Google RPC endpoint failed: ' . $curlError,
                'raw' => ['error' => $curlError],
                'error' => 'NETWORK_ERROR'
            ];
        }

        // Clean Google's standard security prefix )]}' if present
        $cleanResp = preg_replace('/^\)\]\}\'\s*/', '', trim($response));

        return [
            'success' => ($httpCode === 200),
            'action' => $action,
            'message' => $httpCode === 200
                ? "Google RPC response received (HTTP {$httpCode})."
                : "Google RPC returned HTTP {$httpCode}.",
            'http_code' => $httpCode,
            'raw_response' => substr($cleanResp, 0, 500),
            'deactivated' => ($action === 'verify_code' && $httpCode === 200),
            'error' => ($httpCode !== 200) ? "HTTP_{$httpCode}" : null
        ];
    }
}

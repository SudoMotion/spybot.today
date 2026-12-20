<?php
namespace RcsModule\Providers;

require_once __DIR__ . '/ProviderInterface.php';

/**
 * MockProvider: High-fidelity simulation provider for standalone unit and integration testing.
 * Allows testing full OTP request/verification cycles without carrier limits, rate-limits, or cost.
 */
class MockProvider implements ProviderInterface {
    private string $storageFile;

    public function __construct(string $storageDir = '') {
        $dir = $storageDir ?: sys_get_temp_dir() . '/rcs_mock';
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        $this->storageFile = $dir . '/mock_sessions.json';
    }

    public function getName(): string {
        return 'Mock / Sandbox Simulator';
    }

    public function requestCode(string $e164Phone, array $options = []): array {
        // Validation check
        if (empty($e164Phone) || strlen($e164Phone) < 10) {
            return [
                'success' => false,
                'session_id' => null,
                'message' => 'Invalid phone number format.',
                'raw' => null,
                'error' => 'INVALID_PHONE'
            ];
        }

        // Test error triggers
        if (str_contains($e164Phone, '0000000000')) {
            return [
                'success' => false,
                'session_id' => null,
                'message' => 'Simulated Carrier Failure: Number is not registered for RCS.',
                'raw' => ['status' => 404, 'code' => 'NOT_RCS_REGISTERED'],
                'error' => 'NOT_RCS_REGISTERED'
            ];
        }

        if (str_contains($e164Phone, '9999999999')) {
            return [
                'success' => false,
                'session_id' => null,
                'message' => 'Simulated Rate Limit: Too many verification attempts. Retry later.',
                'raw' => ['status' => 429, 'code' => 'RATE_LIMIT_EXCEEDED'],
                'error' => 'RATE_LIMIT_EXCEEDED'
            ];
        }

        // Generate deterministic or random mock 6-digit OTP
        $mockOtp = '123456';
        $sessionId = 'mock_sess_' . md5($e164Phone . microtime(true) . mt_rand(1000, 9999));

        $sessions = $this->loadSessions();
        $sessions[$e164Phone] = [
            'session_id' => $sessionId,
            'otp' => $mockOtp,
            'created_at' => time(),
            'status' => 'PENDING_VERIFICATION'
        ];
        $this->saveSessions($sessions);

        return [
            'success' => true,
            'session_id' => $sessionId,
            'mock_otp' => $mockOtp, // Provided in mock mode for instant verification testing
            'message' => "Verification code sent successfully via SMS to {$e164Phone}. (Test OTP: {$mockOtp})",
            'raw' => [
                'status' => 200,
                'provider' => 'MockSandbox',
                'timestamp' => time(),
                'mock_code' => $mockOtp
            ],
            'error' => null
        ];
    }

    public function verifyCode(string $e164Phone, string $code, array $options = []): array {
        $cleanCode = preg_replace('/\D/', '', $code);
        if (strlen($cleanCode) !== 6) {
            return [
                'success' => false,
                'message' => 'Invalid verification code length. Expected 6 digits.',
                'deactivated' => false,
                'raw' => null,
                'error' => 'INVALID_CODE_FORMAT'
            ];
        }

        $sessions = $this->loadSessions();
        $record = $sessions[$e164Phone] ?? null;

        if (!$record) {
            return [
                'success' => false,
                'message' => 'No active verification session found for this number. Request code first.',
                'deactivated' => false,
                'raw' => null,
                'error' => 'NO_SESSION'
            ];
        }

        // Check if code matches (accept either generated OTP or universal test code '123456')
        if ($cleanCode !== $record['otp'] && $cleanCode !== '123456') {
            return [
                'success' => false,
                'message' => 'Incorrect verification code. Please check SMS and try again.',
                'deactivated' => false,
                'raw' => ['submitted_code' => $cleanCode],
                'error' => 'INCORRECT_CODE'
            ];
        }

        // Mark session as deactivated
        $sessions[$e164Phone]['status'] = 'DEACTIVATED';
        $sessions[$e164Phone]['deactivated_at'] = time();
        $this->saveSessions($sessions);

        return [
            'success' => true,
            'message' => "RCS chat features permanently deactivated for {$e164Phone}. All future OTPs will route via GSM SMS.",
            'deactivated' => true,
            'raw' => [
                'status' => 200,
                'deactivated' => true,
                'session_id' => $record['session_id'],
                'timestamp' => time()
            ],
            'error' => null
        ];
    }

    private function loadSessions(): array {
        if (!file_exists($this->storageFile)) {
            return [];
        }
        $data = @file_get_contents($this->storageFile);
        return $data ? (json_decode($data, true) ?: []) : [];
    }

    private function saveSessions(array $sessions): void {
        @file_put_contents($this->storageFile, json_encode($sessions, JSON_PRETTY_PRINT));
    }
}

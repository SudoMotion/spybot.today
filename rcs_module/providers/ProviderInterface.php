<?php
namespace RcsModule\Providers;

interface ProviderInterface {
    /**
     * Request an RCS deactivation / verification code for a phone number.
     *
     * @param string $e164Phone Formatted E.164 phone number (e.g. +919876543210)
     * @param array $options Additional options (e.g. recaptcha_token, session_data)
     * @return array Standardized result [
     *     'success' => bool,
     *     'session_id' => string|null,
     *     'message' => string,
     *     'raw' => mixed,
     *     'error' => string|null
     * ]
     */
    public function requestCode(string $e164Phone, array $options = []): array;

    /**
     * Verify the 6-digit code received via SMS and finalize RCS deregistration.
     *
     * @param string $e164Phone Formatted E.164 phone number
     * @param string $code 6-digit verification code
     * @param array $options Additional options (session_id, token)
     * @return array Standardized result [
     *     'success' => bool,
     *     'message' => string,
     *     'deactivated' => bool,
     *     'raw' => mixed,
     *     'error' => string|null
     * ]
     */
    public function verifyCode(string $e164Phone, string $code, array $options = []): array;

    /**
     * Return provider identification name.
     */
    public function getName(): string;
}

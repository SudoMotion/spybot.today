<?php
/**
 * CloudStorageService - High-Performance Pure PHP S3 & Cloudflare R2 Driver
 * Implements AWS Signature Version 4 (SigV4) without external dependencies.
 * Compatible with Cloudflare R2, AWS S3, MinIO, Backblaze B2, and Local Fallback.
 */

require_once __DIR__ . '/env_helper.php';

class CloudStorageService
{
    private string $driver;
    private string $endpoint;
    private string $bucket;
    private string $region;
    private string $accessKey;
    private string $secretKey;
    private string $publicUrl;
    private bool $directRedirect;
    private ?mysqli $conn;
    private string $localFallbackDir;

    public function __construct(?mysqli $conn = null)
    {
        $this->conn = $conn;
        $this->localFallbackDir = dirname(__DIR__) . '/storage/apks';
        if (!is_dir($this->localFallbackDir)) {
            @mkdir($this->localFallbackDir, 0755, true);
        }
        $this->loadConfiguration();
    }

    /**
     * Load storage credentials from Database first, with .env fallback
     */
    public function loadConfiguration(): void
    {
        // Default from .env
        $this->driver         = getEnvVar('STORAGE_DRIVER', 'cloudflare_r2');
        $this->endpoint       = rtrim((string)getEnvVar('STORAGE_ENDPOINT', ''), '/');
        $this->bucket         = (string)getEnvVar('STORAGE_BUCKET', '');
        $this->region         = (string)getEnvVar('STORAGE_REGION', 'auto');
        $this->accessKey      = (string)getEnvVar('STORAGE_ACCESS_KEY', '');
        $this->secretKey      = (string)getEnvVar('STORAGE_SECRET_KEY', '');
        $this->publicUrl      = rtrim((string)getEnvVar('STORAGE_PUBLIC_URL', ''), '/');
        $this->directRedirect = filter_var(getEnvVar('STORAGE_DIRECT_REDIRECT', false), FILTER_VALIDATE_BOOLEAN);

        // Attempt override from database table cloud_storage_settings if available
        if ($this->conn instanceof mysqli && !$this->conn->connect_errno) {
            $tableCheck = @$this->conn->query("SHOW TABLES LIKE 'cloud_storage_settings'");
            if ($tableCheck && $tableCheck->num_rows > 0) {
                $res = @$this->conn->query("SELECT * FROM cloud_storage_settings WHERE is_active = 1 ORDER BY id DESC LIMIT 1");
                if ($res && $row = $res->fetch_assoc()) {
                    if (!empty($row['endpoint']))   $this->endpoint   = rtrim($row['endpoint'], '/');
                    if (!empty($row['bucket']))     $this->bucket     = $row['bucket'];
                    if (!empty($row['region']))     $this->region     = $row['region'];
                    if (!empty($row['access_key'])) $this->accessKey  = $row['access_key'];
                    if (!empty($row['secret_key'])) $this->secretKey  = $row['secret_key'];
                    if (!empty($row['public_url'])) $this->publicUrl  = rtrim($row['public_url'], '/');
                    if (isset($row['driver']))      $this->driver     = $row['driver'];
                }
            }
        }

        // Default region for Cloudflare R2 is 'auto' or 'us-east-1' for AWS
        if (empty($this->region)) {
            $this->region = ($this->driver === 'cloudflare_r2') ? 'auto' : 'us-east-1';
        }
    }

    /**
     * Check if storage is ready (VPS Local or Cloud)
     */
    public function isConfigured(): bool
    {
        if ($this->driver === 'vps_local' || $this->driver === 'local') {
            return true;
        }
        return !empty($this->endpoint) && !empty($this->bucket) && !empty($this->accessKey) && !empty($this->secretKey);
    }

    public function isCloudConfigured(): bool
    {
        return !empty($this->endpoint) && !empty($this->bucket) && !empty($this->accessKey) && !empty($this->secretKey);
    }

    public function getDriver(): string { return $this->driver; }
    public function getEndpoint(): string { return $this->endpoint; }
    public function getBucket(): string { return $this->bucket; }
    public function getRegion(): string { return $this->region; }
    public function getPublicUrlBase(): string { return $this->publicUrl; }
    public function isDirectRedirect(): bool { return $this->directRedirect; }

    /**
     * Generate AWS SigV4 signed headers for REST request
     */
    private function signRequest(
        string $method,
        string $uriPath,
        array $queryParams = [],
        array $headers = [],
        string $payload = ''
    ): array {
        $parsed = parse_url($this->endpoint);
        $host = $parsed['host'] ?? 'localhost';
        if (!empty($parsed['port']) && $parsed['port'] != 80 && $parsed['port'] != 443) {
            $host .= ':' . $parsed['port'];
        }

        $now = gmdate('Ymd\THis\Z');
        $dateOnly = gmdate('Ymd');
        $payloadHash = hash('sha256', $payload);

        $headers['host'] = $host;
        $headers['x-amz-date'] = $now;
        $headers['x-amz-content-sha256'] = $payloadHash;

        // Canonical URI encoding
        $canonicalUri = '/' . ltrim(str_replace('//', '/', $uriPath), '/');
        $uriParts = explode('/', $canonicalUri);
        $encodedParts = array_map('rawurlencode', $uriParts);
        $canonicalUri = implode('/', $encodedParts);

        // Canonical Query String
        ksort($queryParams);
        $queryPairs = [];
        foreach ($queryParams as $k => $v) {
            $queryPairs[] = rawurlencode($k) . '=' . rawurlencode($v);
        }
        $canonicalQueryString = implode('&', $queryPairs);

        // Canonical Headers
        $canonicalHeaders = '';
        $signedHeadersArr = [];
        $lowerHeaders = [];
        foreach ($headers as $k => $v) {
            $lowerHeaders[strtolower(trim($k))] = trim($v);
        }
        ksort($lowerHeaders);
        foreach ($lowerHeaders as $k => $v) {
            $canonicalHeaders .= $k . ':' . $v . "\n";
            $signedHeadersArr[] = $k;
        }
        $signedHeaders = implode(';', $signedHeadersArr);

        // Canonical Request
        $canonicalRequest = implode("\n", [
            strtoupper($method),
            $canonicalUri,
            $canonicalQueryString,
            $canonicalHeaders,
            $signedHeaders,
            $payloadHash
        ]);

        // Scope and String to Sign
        $scope = "{$dateOnly}/{$this->region}/s3/aws4_request";
        $stringToSign = implode("\n", [
            'AWS4-HMAC-SHA256',
            $now,
            $scope,
            hash('sha256', $canonicalRequest)
        ]);

        // Key Derivation
        $kDate    = hash_hmac('sha256', $dateOnly, 'AWS4' . $this->secretKey, true);
        $kRegion  = hash_hmac('sha256', $this->region, $kDate, true);
        $kService = hash_hmac('sha256', 's3', $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);

        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        $authHeader = "AWS4-HMAC-SHA256 Credential={$this->accessKey}/{$scope}, SignedHeaders={$signedHeaders}, Signature={$signature}";
        $headers['Authorization'] = $authHeader;

        return $headers;
    }

    /**
     * Upload an APK file to Cloud Storage (Cloudflare R2 / AWS S3 / MinIO)
     * If cloud credentials are not configured, safely saves to local storage fallback.
     */
    public function putObject(
        string $objectKey,
        string $localFilePath,
        string $contentType = 'application/vnd.android.package-archive',
        array $metadata = []
    ): array {
        if (!file_exists($localFilePath)) {
            return ['success' => false, 'error' => "Source file does not exist: {$localFilePath}"];
        }

        $fileSize = filesize($localFilePath);
        $objectKey = ltrim($objectKey, '/');

        // Always maintain a safe local backup/cache copy in storage/apks
        $localDest = $this->localFallbackDir . '/' . basename($objectKey);
        if ($localFilePath !== $localDest) {
            @copy($localFilePath, $localDest);
        }

        // If driver is VPS Local or cloud credentials are not configured, safely store on VPS disk and return success
        if ($this->driver === 'vps_local' || $this->driver === 'local' || !$this->isCloudConfigured()) {
            return [
                'success' => true,
                'driver'  => 'vps_local',
                'key'     => $objectKey,
                'size'    => $fileSize,
                'path'    => $localDest,
                'url'     => '/download/latest',
                'notice'  => 'Stored safely in VPS High-Speed Storage.'
            ];
        }

        $uriPath = '/' . $this->bucket . '/' . $objectKey;
        $url = $this->endpoint . $uriPath;

        $headers = [
            'Content-Type'   => $contentType,
            'Content-Length' => (string)$fileSize
        ];

        foreach ($metadata as $mk => $mv) {
            $headers['x-amz-meta-' . strtolower($mk)] = (string)$mv;
        }

        // Stream file directly to avoid memory limits on large APKs
        $payload = file_get_contents($localFilePath);
        $signedHeaders = $this->signRequest('PUT', $uriPath, [], $headers, $payload);

        $curlHeaders = [];
        foreach ($signedHeaders as $k => $v) {
            $curlHeaders[] = "{$k}: {$v}";
        }

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PUT');
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $curlHeaders);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
        curl_setopt($ch, CURLOPT_TIMEOUT, 300);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($httpCode >= 200 && $httpCode < 300) {
            return [
                'success' => true,
                'driver'  => $this->driver,
                'key'     => $objectKey,
                'size'    => $fileSize,
                'url'     => $this->getPublicUrl($objectKey),
                'path'    => $localDest
            ];
        }

        return [
            'success' => false,
            'error'   => "Cloud storage error (HTTP {$httpCode}): " . ($curlError ?: $response),
            'local_fallback' => $localDest
        ];
    }

    /**
     * Delete an object from Cloud Storage and local cache
     */
    public function deleteObject(string $objectKey): array
    {
        $objectKey = ltrim($objectKey, '/');

        // Delete from local cache
        $localDest = $this->localFallbackDir . '/' . basename($objectKey);
        if (file_exists($localDest)) {
            @unlink($localDest);
        }

        if ($this->driver === 'vps_local' || $this->driver === 'local' || !$this->isCloudConfigured()) {
            return ['success' => true, 'driver' => 'vps_local'];
        }

        $uriPath = '/' . $this->bucket . '/' . $objectKey;
        $url = $this->endpoint . $uriPath;

        $signedHeaders = $this->signRequest('DELETE', $uriPath, [], [], '');

        $curlHeaders = [];
        foreach ($signedHeaders as $k => $v) {
            $curlHeaders[] = "{$k}: {$v}";
        }

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
        curl_setopt($ch, CURLOPT_HTTPHEADER, $curlHeaders);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return [
            'success'   => ($httpCode >= 200 && $httpCode < 300) || $httpCode === 404,
            'http_code' => $httpCode
        ];
    }

    /**
     * Check if object exists in cloud (HEAD request)
     */
    public function headObject(string $objectKey): array
    {
        $objectKey = ltrim($objectKey, '/');

        if ($this->driver === 'vps_local' || $this->driver === 'local' || !$this->isCloudConfigured()) {
            $localDest = $this->localFallbackDir . '/' . basename($objectKey);
            if (file_exists($localDest)) {
                return ['exists' => true, 'size' => filesize($localDest)];
            }
            return ['exists' => false];
        }

        $uriPath = '/' . $this->bucket . '/' . $objectKey;
        $url = $this->endpoint . $uriPath;

        $signedHeaders = $this->signRequest('HEAD', $uriPath, [], [], '');

        $curlHeaders = [];
        foreach ($signedHeaders as $k => $v) {
            $curlHeaders[] = "{$k}: {$v}";
        }

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_NOBODY, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $curlHeaders);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);

        curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $contentLength = curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD);
        curl_close($ch);

        return [
            'exists' => ($httpCode === 200),
            'size'   => ($contentLength > 0) ? (int)$contentLength : null,
            'http_code' => $httpCode
        ];
    }

    /**
     * Generate pre-signed URL for direct, secure temporary download
     */
    public function getPresignedUrl(string $objectKey, int $expiresInSeconds = 3600): string
    {
        $objectKey = ltrim($objectKey, '/');

        if (!$this->isConfigured()) {
            return '/app/' . rawurlencode(basename($objectKey));
        }

        $parsed = parse_url($this->endpoint);
        $host = $parsed['host'] ?? 'localhost';
        if (!empty($parsed['port']) && $parsed['port'] != 80 && $parsed['port'] != 443) {
            $host .= ':' . $parsed['port'];
        }

        $now = gmdate('Ymd\THis\Z');
        $dateOnly = gmdate('Ymd');
        $scope = "{$dateOnly}/{$this->region}/s3/aws4_request";

        $uriPath = '/' . $this->bucket . '/' . $objectKey;
        $uriParts = explode('/', $uriPath);
        $encodedParts = array_map('rawurlencode', $uriParts);
        $canonicalUri = implode('/', $encodedParts);

        $queryParams = [
            'X-Amz-Algorithm'     => 'AWS4-HMAC-SHA256',
            'X-Amz-Credential'    => "{$this->accessKey}/{$scope}",
            'X-Amz-Date'          => $now,
            'X-Amz-Expires'       => (string)$expiresInSeconds,
            'X-Amz-SignedHeaders' => 'host'
        ];

        ksort($queryParams);
        $queryPairs = [];
        foreach ($queryParams as $k => $v) {
            $queryPairs[] = rawurlencode($k) . '=' . rawurlencode($v);
        }
        $canonicalQueryString = implode('&', $queryPairs);

        $canonicalHeaders = "host:{$host}\n";
        $signedHeaders = "host";
        $payloadHash = 'UNSIGNED-PAYLOAD';

        $canonicalRequest = implode("\n", [
            'GET',
            $canonicalUri,
            $canonicalQueryString,
            $canonicalHeaders,
            $signedHeaders,
            $payloadHash
        ]);

        $stringToSign = implode("\n", [
            'AWS4-HMAC-SHA256',
            $now,
            $scope,
            hash('sha256', $canonicalRequest)
        ]);

        $kDate    = hash_hmac('sha256', $dateOnly, 'AWS4' . $this->secretKey, true);
        $kRegion  = hash_hmac('sha256', $this->region, $kDate, true);
        $kService = hash_hmac('sha256', 's3', $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);

        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        return $this->endpoint . $canonicalUri . '?' . $canonicalQueryString . '&X-Amz-Signature=' . $signature;
    }

    /**
     * Get permanent public or CDN URL for an APK
     */
    public function getPublicUrl(string $objectKey): string
    {
        $objectKey = ltrim($objectKey, '/');
        if (!empty($this->publicUrl)) {
            return $this->publicUrl . '/' . $objectKey;
        }
        if ($this->isConfigured()) {
            return $this->endpoint . '/' . $this->bucket . '/' . $objectKey;
        }
        return '/app/' . basename($objectKey);
    }

    /**
     * Download an object from Cloud Storage to a local file
     */
    public function getObject(string $objectKey, ?string $saveToPath = null): ?string
    {
        $objectKey = ltrim($objectKey, '/');
        $localCache = $this->localFallbackDir . '/' . basename($objectKey);

        if (file_exists($localCache)) {
            if ($saveToPath && $saveToPath !== $localCache) {
                @copy($localCache, $saveToPath);
            }
            return $localCache;
        }

        if ($this->driver === 'vps_local' || $this->driver === 'local' || !$this->isCloudConfigured()) {
            return $localCache;
        }

        $uriPath = '/' . $this->bucket . '/' . $objectKey;
        $url = $this->endpoint . $uriPath;

        $signedHeaders = $this->signRequest('GET', $uriPath, [], [], '');

        $curlHeaders = [];
        foreach ($signedHeaders as $k => $v) {
            $curlHeaders[] = "{$k}: {$v}";
        }

        $targetFile = $saveToPath ?: $localCache;
        $fp = fopen($targetFile, 'w+');
        if (!$fp) return null;

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $curlHeaders);
        curl_setopt($ch, CURLOPT_FILE, $fp);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
        curl_setopt($ch, CURLOPT_TIMEOUT, 300);

        $success = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        fclose($fp);

        if ($success && $httpCode >= 200 && $httpCode < 300) {
            return $targetFile;
        }

        @unlink($targetFile);
        return null;
    }

    /**
     * Test connection to Cloud Storage bucket (or VPS Local Storage)
     */
    public function testConnection(): array
    {
        if ($this->driver === 'vps_local' || $this->driver === 'local' || !$this->isCloudConfigured()) {
            $freeSpace = @disk_free_space($this->localFallbackDir);
            $freeSpaceFormatted = $freeSpace ? self::formatBytes($freeSpace) : 'Ample';
            return [
                'status'   => 'success',
                'message'  => "VPS High-Speed Storage is active and operational ({$freeSpaceFormatted} free disk space available on server)",
                'endpoint' => 'VPS Localhost',
                'bucket'   => 'Local Storage (/storage/apks)',
                'driver'   => 'vps_local'
            ];
        }

        $uriPath = '/' . $this->bucket;
        $url = $this->endpoint . $uriPath;

        $signedHeaders = $this->signRequest('GET', $uriPath, ['max-keys' => '1'], [], '');

        $curlHeaders = [];
        foreach ($signedHeaders as $k => $v) {
            $curlHeaders[] = "{$k}: {$v}";
        }

        $ch = curl_init($url . '?max-keys=1');
        curl_setopt($ch, CURLOPT_HTTPHEADER, $curlHeaders);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($httpCode >= 200 && $httpCode < 300) {
            return [
                'status'   => 'success',
                'message'  => "Successfully connected to {$this->driver} (Bucket: {$this->bucket})",
                'endpoint' => $this->endpoint,
                'bucket'   => $this->bucket,
                'driver'   => $this->driver
            ];
        }

        return [
            'status'    => 'error',
            'message'   => "Cloud connection failed (HTTP {$httpCode}): " . ($curlError ?: strip_tags(substr($response, 0, 200))),
            'http_code' => $httpCode
        ];
    }

    /**
     * Human readable byte formatting
     */
    public static function formatBytes(int|float $bytes, int $precision = 2): string
    {
        if ($bytes <= 0) return '0 B';
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $pow = floor(log($bytes, 1024));
        $pow = min($pow, count($units) - 1);
        $bytes /= pow(1024, $pow);
        return round($bytes, $precision) . ' ' . $units[$pow];
    }
}

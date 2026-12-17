<?php
namespace Core;

class SelcomService {
    private $vendor;
    private $apiKey;
    private $apiSecret;
    private $baseUrl;
    private $verifySsl;

    public function __construct() {
        $this->vendor = $this->resolveSetting(
            ['selcom_vendor', 'selcomVendor'],
            ['SELCOM_VENDOR', 'SELCOM_MERCHANT_VENDOR'],
            ''
        );
        $this->apiKey = $this->resolveSetting(
            ['selcom_api_key', 'selcomApiKey'],
            ['SELCOM_API_KEY'],
            ''
        );
        $this->apiSecret = $this->resolveSetting(
            ['selcom_api_secret', 'selcomApiSecret'],
            ['SELCOM_API_SECRET'],
            ''
        );
        $this->baseUrl = rtrim(
            $this->resolveSetting(
                ['selcom_base_url', 'selcomBaseUrl'],
                ['SELCOM_BASE_URL'],
                'https://apigw.selcommobile.com/v1'
            ),
            '/'
        );
        $this->verifySsl = $this->resolveSslVerificationFlag();
    }

    public function isConfigured() {
        return $this->vendor !== '' && $this->apiKey !== '' && $this->apiSecret !== '';
    }

    public function getMissingConfigFields() {
        $missing = [];
        if ($this->vendor === '') $missing[] = 'vendor';
        if ($this->apiKey === '') $missing[] = 'api_key';
        if ($this->apiSecret === '') $missing[] = 'api_secret';
        if ($this->baseUrl === '') $missing[] = 'base_url';
        return $missing;
    }

    public function getVendor() {
        return $this->vendor;
    }

    public function createOrderMinimal($payload) {
        // Per Selcom docs, /create-order-minimal accepts ONLY these parameters
        $allowed = [
            'vendor', 'order_id', 'buyer_email', 'buyer_name', 'buyer_phone',
            'amount', 'currency', 'redirect_url', 'cancel_url', 'webhook',
            'buyer_remarks', 'merchant_remarks', 'no_of_items',
            'header_colour', 'link_colour', 'button_colour', 'expiry'
        ];
        $filtered = [];
        foreach ($allowed as $key) {
            if (isset($payload[$key]) && $payload[$key] !== '') {
                $filtered[$key] = $payload[$key];
            }
        }
        // URLs must be base64-encoded per Selcom docs
        foreach (['redirect_url', 'cancel_url', 'webhook'] as $urlKey) {
            if (isset($filtered[$urlKey]) && !$this->isBase64($filtered[$urlKey])) {
                $filtered[$urlKey] = base64_encode($filtered[$urlKey]);
            }
        }
        if (!isset($filtered['no_of_items'])) {
            $filtered['no_of_items'] = 1;
        }
        return $this->request('/create-order-minimal', $filtered, 'POST');
    }

    public function walletPayment($payload) {
        // Per Selcom docs, /wallet-payment accepts ONLY: transid, order_id, msisdn
        $allowed = ['transid', 'order_id', 'msisdn'];
        $filtered = [];
        foreach ($allowed as $key) {
            if (isset($payload[$key])) {
                $filtered[$key] = $payload[$key];
            }
        }
        return $this->request('/wallet-payment', $filtered, 'POST');
    }

    /**
     * Refund a completed order
     * @param array $payload ['order_id' => string, 'reference' => string (optional)]
     */
    public function refundOrder($payload) {
        $allowed = ['order_id', 'reference', 'transid', 'amount'];
        $filtered = [];
        foreach ($allowed as $key) {
            if (isset($payload[$key]) && $payload[$key] !== '') {
                $filtered[$key] = $payload[$key];
            }
        }
        return $this->request('/refund', $filtered, 'POST');
    }

    private function isBase64($str) {
        if (!is_string($str) || $str === '') return false;
        $decoded = base64_decode($str, true);
        if ($decoded === false) return false;
        return base64_encode($decoded) === $str;
    }

    public function orderStatus($payload) {
        return $this->request('/order-status', $payload, 'GET');
    }

    public function cancelOrder($payload) {
        return $this->request('/cancel-order', $payload, 'DELETE');
    }

    public function listOrders($payload) {
        return $this->request('/list-orders', $payload, 'GET');
    }

    public function normalizePhone($phone) {
        $digits = preg_replace('/\D+/', '', (string)$phone);
        if ($digits === '') return '';
        if (strpos($digits, '0') === 0 && strlen($digits) === 10) return '255' . substr($digits, 1);
        if (strpos($digits, '255') === 0 && strlen($digits) >= 12) return $digits;
        if ((strpos($digits, '7') === 0 || strpos($digits, '6') === 0) && strlen($digits) === 9) return '255' . $digits;
        return $digits;
    }

    public function parseGatewayStatus($data, string $mode = 'payment') {
        $payload = is_array($data) ? $data : [];
        $hasDataEnvelope = isset($payload['data']) && is_array($payload['data']);

        if (isset($payload['data'][0]) && is_array($payload['data'][0])) {
            $orderInfo = $payload['data'][0];
        } elseif (isset($payload['data']) && is_array($payload['data']) && !empty($payload['data'])) {
            $orderInfo = $payload['data'];
        } else {
            $orderInfo = [];
        }

        $paymentStatus = strtoupper(trim((string)(
            $orderInfo['payment_status']
            ?? $orderInfo['paymentStatus']
            ?? $payload['payment_status']
            ?? $payload['paymentStatus']
            ?? ''
        )));
        $apiResult = strtoupper(trim((string)(
            $orderInfo['result']
            ?? $payload['result']
            ?? $orderInfo['status']
            ?? $payload['status']
            ?? ''
        )));
        $code = trim((string)(
            $orderInfo['resultcode']
            ?? $orderInfo['code']
            ?? $payload['resultcode']
            ?? $payload['code']
            ?? ''
        ));

        $paidStatuses = ['COMPLETED', 'PAID', 'CAPTURED', 'APPROVED'];
        $pendingStatuses = ['PENDING', 'INPROGRESS', 'IN_PROGRESS', 'AMBIGOUS', 'AMBIGUOUS', 'PROCESSING', 'INITIATED', 'CREATED', 'UNPAID'];
        $failedStatuses = ['FAILED', 'FAIL', 'CANCELLED', 'CANCELED', 'USERCANCELLED', 'REJECTED', 'EXPIRED', 'DECLINED', 'ERROR'];

        if ($mode === 'wallet_push') {
            $isSuccess = false;
            $isFailed = in_array($apiResult, $failedStatuses, true)
                || ($code !== '' && $code !== '000' && !in_array($code, ['111', '927', '999'], true));
            $isPending = !$isFailed && (
                $code === '000'
                || $apiResult === 'SUCCESS'
                || in_array($code, ['111', '927', '999'], true)
                || in_array($apiResult, $pendingStatuses, true)
            );
        } elseif ($mode === 'order_status') {
            if ($paymentStatus !== '') {
                $isSuccess = in_array($paymentStatus, $paidStatuses, true)
                    && !in_array($apiResult, $failedStatuses, true)
                    && ($code === '' || $code === '000');
                $isPending = !$isSuccess && in_array($paymentStatus, $pendingStatuses, true);
                $isFailed = !$isSuccess && !$isPending && (
                    in_array($paymentStatus, $failedStatuses, true)
                    || in_array($apiResult, $failedStatuses, true)
                    || ($code !== '' && $code !== '000')
                );
            } else {
                $isSuccess = false;
                $isFailed = in_array($apiResult, $failedStatuses, true)
                    || ($code !== '' && $code !== '000' && !in_array($code, ['111', '927', '999'], true));
                $isPending = !$isFailed;
            }
        } else {
            // Default 'payment' mode (webhooks / callbacks)
            if ($paymentStatus !== '') {
                $isSuccess = in_array($paymentStatus, $paidStatuses, true)
                    && !in_array($apiResult, $failedStatuses, true)
                    && ($code === '' || $code === '000');
                $isPending = !$isSuccess && (
                    in_array($paymentStatus, $pendingStatuses, true)
                    || in_array($code, ['111', '927', '999'], true)
                );
                $isFailed = !$isSuccess && !$isPending && (
                    in_array($paymentStatus, $failedStatuses, true)
                    || in_array($apiResult, $failedStatuses, true)
                    || ($code !== '' && $code !== '000')
                );
            } elseif ($hasDataEnvelope) {
                // Envelope response (e.g. /order-status or /wallet-payment) without payment_status never confirms paid
                $isSuccess = false;
                $isFailed = in_array($apiResult, $failedStatuses, true)
                    || ($code !== '' && $code !== '000' && !in_array($code, ['111', '927', '999'], true));
                $isPending = !$isFailed && ($apiResult !== '' || $code !== '');
            } else {
                // Only paid result keywords confirm payment when no payment_status is supplied; bare result:SUCCESS alone is ambiguous
                $isSuccess = in_array($apiResult, $paidStatuses, true)
                    && ($code === '' || $code === '000');
                $isPending = !$isSuccess && (
                    in_array($apiResult, $pendingStatuses, true)
                    || $apiResult === 'SUCCESS'
                    || in_array($code, ['111', '927', '999'], true)
                );
                $hasStatus = ($apiResult !== '' || $code !== '');
                $isFailed = $hasStatus && !$isSuccess && !$isPending;
            }
        }

        return [
            'result' => $apiResult,
            'code' => $code,
            'payment_status' => $paymentStatus,
            'is_success' => $isSuccess,
            'is_pending' => $isPending,
            'is_failed' => $isFailed
        ];
    }

    private function request($endpoint, $payload, $method = 'POST') {
        if (!$this->isConfigured()) {
            $missing = $this->getMissingConfigFields();
            return ['success' => false, 'message' => 'Selcom not configured. Missing: ' . implode(', ', $missing)];
        }

        $method = strtoupper($method);
        $payload = is_array($payload) ? $payload : [];
        $payload = $this->sanitizePayload($payload);
        $signedFields = array_keys($payload);
        $timestamp = $this->getIsoTimestamp();
        $signingString = $this->buildSigningString($timestamp, $signedFields, $payload);
        $digestRaw = hash_hmac('sha256', $signingString, $this->apiSecret, true);
        $digest = base64_encode($digestRaw);
        $auth = 'SELCOM ' . base64_encode($this->apiKey);

        $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return ['success' => false, 'message' => 'Failed to encode request payload'];
        }
        $attemptedUrls = [];
        $candidates = $this->buildEndpointCandidates($endpoint);
        foreach ($candidates as $url) {
            $attemptedUrls[] = $url;
            if ($method === 'GET' && !empty($payload)) {
                $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($payload);
            }

            $ch = curl_init($url);
            $options = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'Accept: application/json',
                    'Authorization: ' . $auth,
                    'Timestamp: ' . $timestamp,
                    'Digest-Method: HS256',
                    'Digest: ' . $digest,
                    'Signed-Fields: ' . implode(',', $signedFields)
                ],
                CURLOPT_TIMEOUT => 30
            ];
            if (!$this->verifySsl) {
                // Dev only: allow self-signed certificates.
                $options[CURLOPT_SSL_VERIFYPEER] = false;
                $options[CURLOPT_SSL_VERIFYHOST] = 0;
            }
            if ($method === 'POST') {
                $options[CURLOPT_POST] = true;
                $options[CURLOPT_POSTFIELDS] = $json;
            } else {
                $options[CURLOPT_CUSTOMREQUEST] = $method;
                if (!in_array($method, ['GET', 'DELETE'], true)) {
                    $options[CURLOPT_POSTFIELDS] = $json;
                }
            }
            curl_setopt_array($ch, $options);

            $raw = curl_exec($ch);
            $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);

            if ($raw === false) {
                return ['success' => false, 'message' => 'cURL failed: ' . $err];
            }

            $decoded = json_decode($raw, true);
            if ($http >= 200 && $http < 300) {
                if (is_array($decoded) && strtoupper((string)($decoded['result'] ?? '')) === 'FAIL') {
                    return [
                        'success' => false,
                        'message' => (string)($decoded['message'] ?? 'Selcom request failed'),
                        'data' => $decoded,
                        'raw' => $decoded,
                        'url' => $url
                    ];
                }
                return ['success' => true, 'data' => $decoded ?: $raw, 'url' => $url];
            }
            if ($http !== 404) {
                return ['success' => false, 'message' => 'Selcom request failed', 'http' => $http, 'raw' => $decoded ?: $raw, 'url' => $url];
            }
        }

        return [
            'success' => false,
            'message' => 'Selcom request failed',
            'http' => 404,
            'raw' => 'Endpoint not found on configured gateway URL',
            'attempted_urls' => $attemptedUrls
        ];
    }

    private function buildEndpointCandidates($endpoint) {
        $endpoint = '/' . ltrim((string)$endpoint, '/');
        $bases = [$this->baseUrl];
        $baseNoV1 = preg_replace('#/v1$#', '', $this->baseUrl);
        if ($baseNoV1 !== $this->baseUrl) {
            $bases[] = $baseNoV1;
        } else {
            $bases[] = rtrim($this->baseUrl, '/') . '/v1';
        }

        $variants = [$endpoint];
        if (strpos($endpoint, '/checkout/') !== 0) {
            $variants[] = '/checkout' . $endpoint;
        }

        $urls = [];
        foreach ($bases as $base) {
            $base = rtrim((string)$base, '/');
            foreach ($variants as $variant) {
                $u = $base . $variant;
                if (!in_array($u, $urls, true)) {
                    $urls[] = $u;
                }
            }
        }
        return $urls;
    }

    private function sanitizePayload($payload) {
        $clean = [];
        foreach ($payload as $key => $value) {
            if ($value === null) continue;
            $clean[(string)$key] = $value;
        }
        return $clean;
    }

    private function buildSigningString($timestamp, $signedFields, $payload) {
        $parts = ['timestamp=' . $timestamp];
        foreach ($signedFields as $field) {
            $value = array_key_exists($field, $payload) ? $payload[$field] : '';
            if (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            } elseif (is_array($value) || is_object($value)) {
                $value = json_encode($value, JSON_UNESCAPED_SLASHES);
            }
            $parts[] = $field . '=' . (string)$value;
        }
        return implode('&', $parts);
    }

    private function getIsoTimestamp() {
        return date('c');
    }

    private function resolveSetting($settingKeys, $envKeys, $default = '') {
        foreach ($settingKeys as $key) {
            $v = getSetting($key, null);
            if ($v !== null && trim((string)$v) !== '') {
                return trim((string)$v);
            }
        }
        foreach ($envKeys as $ek) {
            $v = getenv($ek);
            if ($v !== false && trim((string)$v) !== '') {
                return trim((string)$v);
            }
            if (isset($_ENV[$ek]) && trim((string)$_ENV[$ek]) !== '') {
                return trim((string)$_ENV[$ek]);
            }
            if (isset($_SERVER[$ek]) && trim((string)$_SERVER[$ek]) !== '') {
                return trim((string)$_SERVER[$ek]);
            }
        }
        return $default;
    }

    private function resolveSslVerificationFlag() {
        $value = $this->resolveSetting(
            ['selcom_verify_ssl', 'selcomVerifySsl', 'selcom_ssl_verify', 'selcomSslVerify'],
            ['SELCOM_VERIFY_SSL', 'SELCOM_SSL_VERIFY'],
            null
        );
        if ($value === null || trim((string)$value) === '') {
            // Default to relaxed SSL only on local development hosts.
            return !$this->isLocalDevelopmentHost();
        }
        $norm = strtolower(trim((string)$value));
        return !in_array($norm, ['0', 'false', 'off', 'no'], true);
    }

    private function isLocalDevelopmentHost() {
        return defined('DEBUG_MODE') && DEBUG_MODE;
    }

    /**
     * Check transaction status with Selcom API
     * Uses GET /v1/checkout/order-status?order_id=X per Selcom docs
     * @param string $orderId Order ID used in createOrderMinimal
     * @return array Status response from Selcom
     */
    public function checkTransactionStatus(string $orderId): array {
        $result = $this->request('/order-status', ['order_id' => $orderId], 'GET');
        if (!$result['success']) {
            return [
                'success' => false,
                'message' => $result['message'] ?? 'Failed to query transaction status',
                'http_code' => $result['http'] ?? 0
            ];
        }
        $data = $result['data'] ?? [];
        $statusInfo = $this->parseGatewayStatus($data, 'order_status');
        // Response data may be wrapped in a 'data' array
        $orderInfo = (is_array($data) && isset($data['data'][0]) && is_array($data['data'][0]))
            ? $data['data'][0]
            : (is_array($data) ? $data : []);
        return [
            'success' => true,
            'data' => $data,
            'order_info' => $orderInfo,
            'payment_state' => $statusInfo,
            'status' => $statusInfo['result'] !== '' ? $statusInfo['result'] : 'unknown',
            'payment_status' => $orderInfo['payment_status'] ?? ($data['payment_status'] ?? ($statusInfo['payment_status'] ?: null)),
            'transid' => $orderInfo['transid'] ?? null,
            'reference' => $orderInfo['reference'] ?? ($data['reference'] ?? null)
        ];
    }
}

<?php

/**
 * ============================================================================
 * Class: PHPA
 * Title: Payment & Courier Gateway
 * ============================================================================
 * 
 * Unified facade for payment gateways and courier services. Features capability-aware adapters, secure webhooks, refunds processing, and shipment tracking.
 * 
 * Features:
 * - Unified payment gateway facade (Stripe, PayPal, local gateways).
 * - Webhook signature verification and idempotency.
 * - Refunds and transaction management.
 * - Courier and shipment tracking adapters.
 * 
 * Usage Example:
 * ```php
 * // Recommended gateway factory usage:
 * $res = PHPA::stripe()->setKeys('sk_test_...')->charge(25.00, 'USD', 'ORD-101');
 *
 * // Or facade helpers & webhook verification:
 * $res = PHPA::charge(25.00, 'USD', 'stripe', 'ORD-101', ['keys' => ['sk_test_...']]);
 * $hook = PHPA::handleWebhook('stripe', $payload, $headers, ['secret' => 'whsec_...']);
 * ```
 * 
 * @package    MyStack
 * @author     Sakibur Rahman (@sakibweb)
 * @published  https://github.com/mystack-framework
 * @web        https://mystack-framework.github.io
 * @license    Apache License 2.0
 * ============================================================================
 */




interface PHPAGatewayInterface {
    public function setKeys(string $key1, string $key2 = '', string $key3 = '', string $key4 = ''): self;
    public function setLogic(?callable $chargeCallback = null, ?callable $verifyCallback = null): self;
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array;
    public function verify(string $transactionId): array;
}

abstract class PHPA_BaseGateway implements PHPAGatewayInterface {
    private static array $seenWebhookEvents = [];
    protected string $key1 = ''; // API Key / Public Key / Store ID
    protected string $key2 = ''; // Secret Key / Private Key / Store Password
    protected string $key3 = ''; // Webhook Secret / Merchant ID / App Key
    protected string $key4 = ''; // Extra credential
    protected bool $isSandbox = false;
    protected bool $isFake = false;
    protected array $fakeConfig = [];
    protected $customChargeLogic = null;
    protected $customVerifyLogic = null;
    protected $customRefundLogic = null;
    protected $customWebhookLogic = null;
    protected $customTransport = null;
    protected int $connectTimeout = 10;
    protected int $requestTimeout = 30;
    protected int $webhookTolerance = 300;
    protected array $expectedPayment = [];

    public function setLogic(?callable $chargeCallback = null, ?callable $verifyCallback = null): self {
        $this->customChargeLogic = $chargeCallback;
        $this->customVerifyLogic = $verifyCallback;
        return $this;
    }

    public function setRefundLogic(?callable $callback): self {
        $this->customRefundLogic = $callback;
        return $this;
    }

    public function setWebhookLogic(?callable $callback): self {
        $this->customWebhookLogic = $callback;
        return $this;
    }

    /**
     * Injectable transport for deterministic tests and private gateway adapters.
     */
    public function setTransport(?callable $callback): self {
        $this->customTransport = $callback;
        return $this;
    }

    public function timeout(int $seconds, ?int $connectSeconds = null): self {
        $this->requestTimeout = max(1, min(120, $seconds));
        $this->connectTimeout = max(1, min(
            $this->requestTimeout,
            $connectSeconds ?? min(10, $this->requestTimeout)
        ));
        return $this;
    }

    public function expect(
        string $orderId,
        ?float $amount = null,
        ?string $currency = null
    ): self {
        $this->expectedPayment = [
            'order_id' => trim($orderId),
            'amount' => $amount,
            'currency' => $currency === null ? null : strtoupper(trim($currency)),
        ];
        return $this;
    }

    public function setKeys(string $key1, string $key2 = '', string $key3 = '', string $key4 = ''): self {
        $this->key1 = trim($key1);
        $this->key2 = trim($key2);
        $this->key3 = trim($key3);
        $this->key4 = trim($key4);
        return $this;
    }
    public function sandbox(bool $status = true): self { $this->isSandbox = $status; return $this; }

    /**
     * Enables built-in local simulator mode for key-free offline/sandbox testing.
     */
    public function fake(bool|array $config = true): self {
        if (is_array($config)) {
            $this->isFake = (bool) ($config['enabled'] ?? true);
            $this->fakeConfig = $config;
        } else {
            $this->isFake = $config;
            if (!$config) $this->fakeConfig = array();
        }
        if ($this->isFake) $this->isSandbox = true;
        return $this;
    }

    public function isFake(): bool {
        return $this->isFake || PHPA::isFake();
    }

    public function capabilities(): array {
        return PHPA::gatewayCapabilities($this->gatewayName());
    }

    protected function gatewayName(): string {
        return strtolower(str_replace('PHPA_', '', static::class));
    }

    protected function requireKeys(int $count): ?array {
        if ($this->isFake()) return null;
        $keys = [$this->key1, $this->key2, $this->key3, $this->key4];
        for ($index = 0; $index < $count; $index++) {
            if ($keys[$index] === '') {
                return $this->failure(
                    'configuration_error',
                    'Required gateway credential key' . ($index + 1) . ' is missing.'
                );
            }
        }
        return null;
    }

    protected function validatePayment(float $amount, string $currency, string $orderId): ?array {
        if (!is_finite($amount) || $amount <= 0) {
            return $this->failure('invalid_amount', 'Amount must be greater than zero.');
        }
        $currency = strtoupper(trim($currency));
        if (!preg_match('/^[A-Z]{3,10}$/', $currency)) {
            return $this->failure('invalid_currency', 'Currency must be a valid currency code.');
        }
        $orderId = trim($orderId);
        if ($orderId === '' || strlen($orderId) > 128) {
            return $this->failure('invalid_order_id', 'Order ID must contain 1 to 128 characters.');
        }
        $this->expectedPayment = [
            'order_id' => $orderId,
            'amount' => $amount,
            'currency' => $currency,
        ];
        return null;
    }

    protected function requireCurrency(string $currency, array $supported): ?array {
        $currency = strtoupper(trim($currency));
        $supported = array_map('strtoupper', $supported);
        return in_array($currency, $supported, true)
            ? null
            : $this->failure(
                'unsupported_currency',
                $this->gatewayName() . ' supports: ' . implode(', ', $supported) . '.'
            );
    }

    protected function decimal(float $amount, int $scale = 2): string {
        return number_format($amount, $scale, '.', '');
    }

    protected function minor(float $amount, string $currency): int {
        $zeroDecimal = [
            'BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA',
            'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF',
        ];
        $threeDecimal = ['BHD', 'JOD', 'KWD', 'OMR', 'TND'];
        $currency = strtoupper($currency);
        $scale = in_array($currency, $zeroDecimal, true)
            ? 0
            : (in_array($currency, $threeDecimal, true) ? 3 : 2);
        return (int) round($amount * (10 ** $scale), 0, PHP_ROUND_HALF_UP);
    }

    protected function idempotencyKey(
        string $operation,
        string $reference,
        array $context = []
    ): string {
        return substr(hash('sha256', implode('|', [
            $this->gatewayName(),
            $operation,
            $reference,
            json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ])), 0, 48);
    }

    protected function success(array $data = []): array {
        unset($data['success'], $data['gateway'], $data['code'], $data['message']);
        return [
            'success' => true,
            'gateway' => $this->gatewayName(),
            'code' => null,
            'message' => null,
            ...$data,
        ];
    }

    protected function failure(
        string $code,
        string $message,
        array $data = []
    ): array {
        unset($data['success'], $data['gateway'], $data['code'], $data['message']);
        return [
            'success' => false,
            'gateway' => $this->gatewayName(),
            'code' => $code,
            'message' => $message,
            ...$data,
        ];
    }

    protected function unsupported(string $operation): array {
        return $this->failure(
            'unsupported_operation',
            ucfirst($operation) . ' is not available for this gateway without a custom merchant adapter.'
        );
    }

    protected function responseFailure(array $response, string $operation): array {
        $message = $response['error']
            ?? ($response['data']['message'] ?? null)
            ?? ($response['data']['error']['message'] ?? null)
            ?? ($response['data']['error'] ?? null)
            ?? ucfirst($operation) . ' request failed.';
        if (!is_string($message)) $message = json_encode($message, JSON_UNESCAPED_UNICODE);
        return $this->failure(
            'gateway_error',
            (string) $message,
            ['http_code' => (int) ($response['code'] ?? 0), 'raw' => $response['data'] ?? null]
        );
    }

    protected function paymentMatches(
        ?string $orderId,
        float|string|null $amount,
        ?string $currency
    ): bool {
        if ($this->expectedPayment === []) return true;
        if (
            ($this->expectedPayment['order_id'] ?? '') !== ''
            && (string) $orderId !== (string) $this->expectedPayment['order_id']
        ) {
            return false;
        }
        if (
            $this->expectedPayment['amount'] !== null
            && $amount !== null
            && abs((float) $amount - (float) $this->expectedPayment['amount']) > 0.00001
        ) {
            return false;
        }
        if (
            $this->expectedPayment['currency'] !== null
            && $currency !== null
            && strtoupper($currency) !== $this->expectedPayment['currency']
        ) {
            return false;
        }
        return true;
    }

    protected function header(array $headers, string $name): ?string {
        foreach ($headers as $key => $value) {
            if (is_int($key) && str_contains((string) $value, ':')) {
                [$key, $value] = explode(':', (string) $value, 2);
            }
            if (strcasecmp(trim((string) $key), $name) === 0) return trim((string) $value);
        }
        return null;
    }

    protected function acceptWebhookEvent(?string $eventId): bool {
        $eventId = trim((string) $eventId);
        if ($eventId === '') return true;
        $key = $this->gatewayName() . ':' . $eventId;
        if (isset(self::$seenWebhookEvents[$key])) return false;
        if (class_exists('PHLS')) {
            try {
                $fresh = PHLS::addIfAbsent(
                    'phpa:webhook:' . hash('sha256', $key),
                    time(),
                    60 * 24 * 7,
                    ['phpa-webhook']
                );
                if (!$fresh) return false;
            } catch (\Throwable $ignored) {
            }
        }
        self::$seenWebhookEvents[$key] = true;
        return true;
    }

    protected function request(
        string $method,
        string $url,
        array $headers = [],
        mixed $data = null,
        array $options = []
    ): array {
        $method = strtoupper($method);
        if (is_callable($this->customTransport)) {
            $result = call_user_func(
                $this->customTransport,
                $method,
                $url,
                $headers,
                $data,
                $options,
                $this
            );
            return is_array($result)
                ? $result
                : ['code' => 0, 'data' => null, 'raw' => null, 'error' => 'Invalid custom transport response.'];
        }
        if (!function_exists('curl_init')) {
            return ['code' => 0, 'data' => null, 'raw' => null, 'error' => 'PHP cURL extension is unavailable.'];
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $allowLegacySandboxHttp = $this->isSandbox
            && !empty($options['allow_insecure_sandbox'])
            && $host === 'sandbox.mynagad.com';
        if ($scheme !== 'https' && !($scheme === 'http' && $allowLegacySandboxHttp)) {
            return ['code' => 0, 'data' => null, 'raw' => null, 'error' => 'Insecure or invalid payment API URL refused.'];
        }

        $hasContentType = false;
        $hasAccept = false;
        foreach ($headers as $header) {
            $hasContentType = $hasContentType || str_starts_with(strtolower($header), 'content-type:');
            $hasAccept = $hasAccept || str_starts_with(strtolower($header), 'accept:');
        }
        if (!$hasAccept) $headers[] = 'Accept: application/json';
        if ($data !== null && !$hasContentType) $headers[] = 'Content-Type: application/json';
        $headers[] = 'User-Agent: MyStack-PHPA/2.0';

        try {
            $payload = $data;
            if (is_array($data)) {
                $payload = json_encode(
                    $data,
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                );
            }
        } catch (\JsonException $error) {
            return ['code' => 0, 'data' => null, 'raw' => null, 'error' => $error->getMessage()];
        }

        $responseHeaders = [];
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_TIMEOUT => $this->requestTimeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROTOCOLS => $allowLegacySandboxHttp
                ? CURLPROTO_HTTPS | CURLPROTO_HTTP
                : CURLPROTO_HTTPS,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                $length = strlen($line);
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $responseHeaders[strtolower(trim($name))] = trim($value);
                }
                return $length;
            },
        ]);
        if ($data !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        $curlErrno = curl_errno($ch);
        curl_close($ch);

        if ($response === false || $curlErrno !== 0) {
            return [
                'code' => $httpCode,
                'data' => null,
                'raw' => $response,
                'headers' => $responseHeaders,
                'error' => $curlError !== '' ? $curlError : 'Payment network request failed.',
            ];
        }

        $contentType = strtolower((string) ($responseHeaders['content-type'] ?? ''));
        $decoded = null;
        if (str_contains($contentType, 'json') || preg_match('/^\s*[\[{]/', $response)) {
            try {
                $decoded = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $error) {
                return [
                    'code' => $httpCode,
                    'data' => null,
                    'raw' => $response,
                    'headers' => $responseHeaders,
                    'error' => 'Invalid JSON response: ' . $error->getMessage(),
                ];
            }
        } else {
            $decoded = $response;
        }
        return [
            'code' => $httpCode,
            'raw' => $response,
            'data' => $decoded,
            'headers' => $responseHeaders,
            'error' => $httpCode >= 200 && $httpCode < 300 ? null : 'Gateway returned HTTP ' . $httpCode . '.',
        ];
    }

    protected function saveSandboxRecord(string $kind, string $id, array $record): void {
        PHPA::recordSandboxEntry($kind, $id, $record);
    }

    protected function loadSandboxRecord(string $kind, string $id): ?array {
        return PHPA::findSandboxEntry($kind, $id);
    }

    protected function maybeFakeCharge(float $amount, string $currency, string $orderId, array $options = []): ?array {
        if (!$this->isFake()) return null;
        if ($error = $this->validatePayment($amount, $currency, $orderId)) return $error;
        $outcome = strtolower((string) ($options['fake_outcome'] ?? $this->fakeConfig['outcome'] ?? 'paid'));
        if ($outcome === 'failed' || $outcome === 'error') {
            return $this->failure('simulated_decline', 'Simulated gateway decline for testing.', [
                'fake' => true,
                'sandbox' => true,
                'order_id' => $orderId,
                'amount' => $amount,
                'currency' => strtoupper($currency),
            ]);
        }
        $prefix = strtoupper((string) ($this->fakeConfig['prefix'] ?? substr($this->gatewayName(), 0, 4)));
        $txId = (string) ($options['fake_transaction_id'] ?? ($prefix . '_SIM_' . strtoupper(bin2hex(random_bytes(5)))));
        $status = $outcome === 'pending' ? 'pending' : 'succeeded';
        $checkoutUrl = ($options['callback_url'] ?? $options['success_url'] ?? $options['return_url'] ?? '')
            ?: 'https://sandbox.mystack.local/checkout/' . rawurlencode($this->gatewayName()) . '/' . rawurlencode($txId);
        $record = [
            'kind' => 'payment',
            'gateway' => $this->gatewayName(),
            'transaction_id' => $txId,
            'order_id' => $orderId,
            'amount' => (float) $amount,
            'currency' => strtoupper($currency),
            'status' => $status,
            'refunded_amount' => 0.0,
            'checkout_url' => $checkoutUrl,
            'created_at' => gmdate('c'),
        ];
        $this->saveSandboxRecord('payment', $txId, $record);
        return $this->success([
            'fake' => true,
            'sandbox' => true,
            'transaction_id' => $txId,
            'client_secret' => $txId . '_secret_sim',
            'checkout_url' => $checkoutUrl,
            'status' => $status,
            'order_id' => $orderId,
            'amount' => (float) $amount,
            'currency' => strtoupper($currency),
            'raw' => $record,
        ]);
    }

    protected function maybeFakeVerify(string $transactionId): ?array {
        if (!$this->isFake()) return null;
        $transactionId = trim($transactionId);
        if ($transactionId === '') {
            return $this->failure('invalid_transaction_id', 'Transaction ID is required.');
        }
        $record = $this->loadSandboxRecord('payment', $transactionId);
        if ($record !== null) {
            if (!$this->paymentMatches($record['order_id'] ?? null, $record['amount'] ?? null, $record['currency'] ?? null)) {
                return $this->failure('payment_mismatch', 'Simulated payment does not match expected order details.', ['fake' => true, 'raw' => $record]);
            }
            $st = strtolower((string) ($record['status'] ?? 'succeeded'));
            if (!in_array($st, ['succeeded', 'paid', 'completed', 'settled', 'valid', 'refunded'], true)) {
                return $this->failure('payment_not_completed', 'Simulated payment is not completed yet.', ['fake' => true, 'status' => $st, 'raw' => $record]);
            }
            return $this->success([
                'fake' => true,
                'sandbox' => true,
                'transaction_id' => $transactionId,
                'order_id' => $record['order_id'] ?? null,
                'amount' => $record['amount'] ?? null,
                'currency' => $record['currency'] ?? null,
                'status' => $record['status'] ?? 'succeeded',
                'raw' => $record,
            ]);
        }
        return $this->success([
            'fake' => true,
            'sandbox' => true,
            'transaction_id' => $transactionId,
            'status' => 'succeeded',
            'raw' => ['transaction_id' => $transactionId, 'simulated' => true],
        ]);
    }

    protected function maybeFakeRefund(string $transactionId, ?float $amount = null): ?array {
        if (!$this->isFake()) return null;
        $transactionId = trim($transactionId);
        if ($transactionId === '') {
            return $this->failure('invalid_transaction_id', 'Transaction ID is required for refund.');
        }
        if ($amount !== null && $amount <= 0) {
            return $this->failure('invalid_amount', 'Refund amount must be greater than zero.');
        }
        $record = $this->loadSandboxRecord('payment', $transactionId);
        $refundId = 'RE_SIM_' . strtoupper(bin2hex(random_bytes(5)));
        if ($record !== null) {
            $total = (float) ($record['amount'] ?? 0);
            $prevRefund = (float) ($record['refunded_amount'] ?? 0);
            $refundAmt = $amount ?? max(0.0, $total - $prevRefund);
            if ($total > 0 && ($prevRefund + $refundAmt) > ($total + 0.0001)) {
                return $this->failure('refund_exceeds_amount', 'Refund amount exceeds original simulated charge.', ['fake' => true]);
            }
            $record['refunded_amount'] = $prevRefund + $refundAmt;
            $record['status'] = ($total > 0 && $record['refunded_amount'] >= ($total - 0.0001)) ? 'refunded' : 'partially_refunded';
            $record['refund_id'] = $refundId;
            $record['updated_at'] = gmdate('c');
            $this->saveSandboxRecord('payment', $transactionId, $record);
        }
        return $this->success([
            'fake' => true,
            'sandbox' => true,
            'refund_id' => $refundId,
            'transaction_id' => $transactionId,
            'status' => $record['status'] ?? 'refunded',
            'raw' => $record ?? ['transaction_id' => $transactionId, 'refund_id' => $refundId],
        ]);
    }

    protected function maybeFakeWebhook(string $payload, array $headers = [], array $context = []): ?array {
        if (!$this->isFake()) return null;
        if (empty($context['fake_bypass_signature'])) {
            return null;
        }
        try {
            $event = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            parse_str($payload, $form);
            if (!is_array($form) || $form === array()) {
                return $this->failure('invalid_payload', $error->getMessage());
            }
            $event = $form;
        }
        $eventId = (string) ($event['id'] ?? $event['event_id'] ?? $event['deliveryId'] ?? ('evt_sim_' . substr(hash('sha256', $payload), 0, 12)));
        if (!$this->acceptWebhookEvent($eventId)) {
            return $this->success(['fake' => true, 'duplicate' => true, 'event_id' => $eventId]);
        }
        return $this->success([
            'fake' => true,
            'sandbox' => true,
            'event_id' => $eventId,
            'event' => $event['type'] ?? $event['event'] ?? $event['eventCode'] ?? 'payment.succeeded',
            'data' => $event,
        ]);
    }

    public function refund(string $transactionId, ?float $amount = null): array {
        if (is_callable($this->customRefundLogic)) {
            return call_user_func($this->customRefundLogic, $this, $transactionId, $amount);
        }
        if ($fake = $this->maybeFakeRefund($transactionId, $amount)) return $fake;
        return $this->unsupported('refund');
    }

    public function webhook(string $payload, array $headers = [], array $context = []): array {
        if (is_callable($this->customWebhookLogic)) {
            return call_user_func($this->customWebhookLogic, $this, $payload, $headers, $context);
        }
        if ($fake = $this->maybeFakeWebhook($payload, $headers, $context)) return $fake;
        return $this->unsupported('webhook');
    }
}

/**
 * Unified courier contract. Courier payloads intentionally remain provider-native:
 * PHPA normalizes transport, authentication and the response envelope without
 * discarding carrier-specific fields required by official APIs.
 */
interface PHPACourierInterface {
    public function setKeys(string $key1, string $key2 = '', string $key3 = '', string $key4 = ''): self;
    public function configure(array $options): self;
    public function sandbox(bool $status = true): self;
    public function setTransport(?callable $callback): self;
    public function create(array $shipment): array;
    public function track(string $trackingId, array $options = []): array;
    public function rate(array $shipment): array;
    public function cancel(string $trackingId, array $options = []): array;
    public function label(string $trackingId, array $options = []): array;
    public function pickup(array $pickup): array;
    public function call(string $operation, array $payload = [], array $options = []): array;
    public function capabilities(): array;
}

final class PHPA_Courier implements PHPACourierInterface {
    private array $profile;
    private array $keys = ['', '', '', ''];
    private array $options = [];
    private bool $isSandbox = false;
    private bool $isFake = false;
    private array $fakeConfig = [];
    private $transport = null;
    private ?string $accessToken = null;
    private int $accessTokenExpiresAt = 0;

    public function __construct(array $profile) { $this->profile = $profile; }

    public function fake(bool|array $config = true): self {
        if (is_array($config)) {
            $this->isFake = (bool) ($config['enabled'] ?? true);
            $this->fakeConfig = $config;
        } else {
            $this->isFake = $config;
            if (!$config) $this->fakeConfig = array();
        }
        if ($this->isFake) $this->isSandbox = true;
        return $this;
    }

    public function isFake(): bool {
        return $this->isFake || PHPA::isFake();
    }

    public function setKeys(string $key1, string $key2 = '', string $key3 = '', string $key4 = ''): self {
        $this->keys = [trim($key1), trim($key2), trim($key3), trim($key4)];
        $this->accessToken = null;
        $this->accessTokenExpiresAt = 0;
        return $this;
    }

    public function configure(array $options): self {
        $this->options = array_replace_recursive($this->options, $options);
        if (array_key_exists('sandbox', $options)) $this->isSandbox = (bool) $options['sandbox'];
        if (isset($options['token'])) {
            $this->accessToken = trim((string) $options['token']);
            $this->accessTokenExpiresAt = PHP_INT_MAX;
        }
        return $this;
    }

    public function sandbox(bool $status = true): self { $this->isSandbox = $status; return $this; }
    public function setTransport(?callable $callback): self { $this->transport = $callback; return $this; }
    public function profile(): array { return $this->profile; }
    public function name(): string { return (string) ($this->profile['name'] ?? 'courier'); }

    public function capabilities(): array {
        $operations = array_keys((array) ($this->profile['endpoints'] ?? []));
        $custom = (array) ($this->options['endpoints'] ?? []);
        $operations = array_values(array_unique([...$operations, ...array_keys($custom)]));
        $result = [];
        foreach (['create', 'track', 'rate', 'cancel', 'label', 'pickup', 'locations', 'webhook'] as $operation) {
            $result[$operation] = in_array($operation, $operations, true);
        }
        $result['sandbox'] = !empty($this->profile['sandbox_url']);
        $result['configurable'] = true;
        return $result;
    }

    public function create(array $shipment): array {
        if ($shipment === []) return $this->failure('invalid_shipment', 'Shipment data is required.', 'create');
        return $this->call('create', $shipment);
    }

    public function track(string $trackingId, array $options = []): array {
        $trackingId = trim($trackingId);
        if ($trackingId === '' || strlen($trackingId) > 160) {
            return $this->failure('invalid_tracking_id', 'A valid tracking ID is required.', 'track');
        }
        return $this->call('track', ['tracking_id' => $trackingId, ...$options], $options);
    }

    public function rate(array $shipment): array {
        if ($shipment === []) return $this->failure('invalid_shipment', 'Shipment data is required.', 'rate');
        return $this->call('rate', $shipment);
    }

    public function cancel(string $trackingId, array $options = []): array {
        $trackingId = trim($trackingId);
        if ($trackingId === '') return $this->failure('invalid_tracking_id', 'A tracking ID is required.', 'cancel');
        return $this->call('cancel', ['tracking_id' => $trackingId, ...$options], $options);
    }

    public function label(string $trackingId, array $options = []): array {
        $trackingId = trim($trackingId);
        if ($trackingId === '') return $this->failure('invalid_tracking_id', 'A tracking ID is required.', 'label');
        return $this->call('label', ['tracking_id' => $trackingId, ...$options], $options);
    }

    public function pickup(array $pickup): array {
        if ($pickup === []) return $this->failure('invalid_pickup', 'Pickup data is required.', 'pickup');
        return $this->call('pickup', $pickup);
    }

    public function call(string $operation, array $payload = [], array $options = []): array {
        $operation = strtolower(trim($operation));
        if (!preg_match('/^[a-z][a-z0-9_-]{0,63}$/', $operation)) {
            return $this->failure('invalid_operation', 'Courier operation is invalid.', $operation);
        }
        if ($this->isFake()) {
            return $this->simulateOperation($operation, $payload, $options);
        }
        $endpoints = array_replace_recursive(
            (array) ($this->profile['endpoints'] ?? []),
            (array) ($this->options['endpoints'] ?? [])
        );
        $endpoint = $endpoints[$operation] ?? null;
        if (is_string($endpoint)) $endpoint = ['method' => 'POST', 'path' => $endpoint];
        if (!is_array($endpoint) || empty($endpoint['path'])) {
            return $this->failure(
                'unsupported_operation',
                ucfirst($operation) . ' requires an official merchant endpoint for ' . $this->name() . '.',
                $operation,
                ['documentation' => $this->profile['docs'] ?? null]
            );
        }

        $method = strtoupper((string) ($options['method'] ?? $endpoint['method'] ?? 'POST'));
        if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $this->failure('invalid_method', 'Courier request method is invalid.', $operation);
        }
        $path = (string) ($options['path'] ?? $endpoint['path']);
        $profileName = strtolower($this->name());
        if ($operation === 'track' && $profileName === 'ecourier' && isset($payload['tracking_id'])) {
            $payload['ecr'] = $payload['tracking_id']; unset($payload['tracking_id']);
        } elseif ($operation === 'cancel' && $profileName === 'ecourier' && isset($payload['tracking_id'])) {
            $payload['tracking'] = $payload['tracking_id']; unset($payload['tracking_id']);
            $payload['comment'] = (string) ($payload['comment'] ?? 'Cancelled by merchant');
        } elseif ($operation === 'label' && $profileName === 'ecourier' && isset($payload['tracking_id'])) {
            $payload['tracking'] = $payload['tracking_id']; unset($payload['tracking_id']);
        } elseif ($operation === 'track' && $profileName === 'fedex' && isset($payload['tracking_id'])) {
            $trackingId = (string) $payload['tracking_id'];
            $payload = ['includeDetailedScans' => true, 'trackingInfo' => [[
                'trackingNumberInfo' => ['trackingNumber' => $trackingId],
            ]]];
        } elseif ($operation === 'track' && $profileName === 'australia post' && isset($payload['tracking_id'])) {
            $payload['tracking_ids'] = $payload['tracking_id']; unset($payload['tracking_id']);
        }
        foreach ($payload as $key => $value) {
            if (is_scalar($value) && str_contains($path, '{' . $key . '}')) {
                $path = str_replace('{' . $key . '}', rawurlencode((string) $value), $path);
                unset($payload[$key]);
            }
        }
        if (preg_match('/\{[a-z0-9_]+\}/i', $path)) {
            return $this->failure('missing_parameter', 'Courier endpoint parameters are incomplete.', $operation);
        }

        $base = rtrim((string) ($this->options['base_url'] ?? (
            $this->isSandbox && !empty($this->profile['sandbox_url'])
                ? $this->profile['sandbox_url']
                : ($this->profile['base_url'] ?? '')
        )), '/');
        if ($base === '') {
            return $this->failure(
                'configuration_error',
                $this->name() . ' uses a merchant/region-specific API. Set base_url and endpoints from your official contract.',
                $operation,
                ['documentation' => $this->profile['docs'] ?? null]
            );
        }
        $url = $base . '/' . ltrim($path, '/');
        $headers = $this->authorizationHeaders($operation);
        if (isset($headers['error'])) return $this->failure('configuration_error', $headers['error'], $operation);
        $headers = [...$headers, ...(array) ($this->options['headers'] ?? []), ...(array) ($options['headers'] ?? [])];

        $query = $method === 'GET' || (($endpoint['payload'] ?? '') === 'query');
        if ($query && $payload !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($payload, '', '&', PHP_QUERY_RFC3986);
            $payload = [];
        }
        $format = strtolower((string) ($options['format'] ?? $endpoint['format'] ?? 'json'));
        $response = $this->send($method, $url, $headers, $payload === [] && $method === 'GET' ? null : $payload, $format);
        return $this->normalize($operation, $response);
    }

    private function authorizationHeaders(string $operation): array {
        $auth = strtolower((string) ($this->options['auth'] ?? $this->profile['auth'] ?? 'none'));
        if ($auth === 'none') return array();
        if ($auth === 'bearer') {
            $token = $this->accessToken ?: $this->keys[0];
            $hdr = (string) ($this->options['auth_header'] ?? $this->profile['auth_header'] ?? 'Authorization');
            return $token !== '' ? [$hdr . ': Bearer ' . $token] : ['error' => 'Bearer token is missing.'];
        }
        if ($auth === 'basic') {
            return $this->keys[0] !== '' && $this->keys[1] !== ''
                ? ['Authorization: Basic ' . base64_encode($this->keys[0] . ':' . $this->keys[1])]
                : ['error' => 'API username and password are required.'];
        }
        if ($auth === 'headers') {
            $names = (array) ($this->profile['key_headers'] ?? []);
            $headers = [];
            foreach ($names as $index => $name) {
                if (($this->keys[$index] ?? '') === '') return ['error' => $name . ' credential is missing.'];
                $headers[] = $name . ': ' . $this->keys[$index];
            }
            return $headers;
        }
        if (in_array($auth, ['oauth_client', 'oauth_password'], true)) {
            $token = $this->token($auth);
            return $token !== null ? ['Authorization: Bearer ' . $token] : ['error' => 'Unable to obtain courier access token.'];
        }
        return ['error' => 'Unsupported courier authentication mode.'];
    }

    private function token(string $auth): ?string {
        if ($this->accessToken !== null && time() < $this->accessTokenExpiresAt - 30) return $this->accessToken;
        $tokenPath = (string) ($this->profile['token_path'] ?? $this->options['token_path'] ?? '');
        if ($tokenPath === '' || $this->keys[0] === '' || $this->keys[1] === '') return null;
        if ($auth === 'oauth_password' && ($this->keys[2] === '' || $this->keys[3] === '')) return null;
        $base = rtrim((string) ($this->options['base_url'] ?? (
            $this->isSandbox && !empty($this->profile['sandbox_url']) ? $this->profile['sandbox_url'] : $this->profile['base_url']
        )), '/');
        $body = $auth === 'oauth_password'
            ? ['client_id' => $this->keys[0], 'client_secret' => $this->keys[1], 'username' => $this->keys[2], 'password' => $this->keys[3], 'grant_type' => 'password']
            : ['client_id' => $this->keys[0], 'client_secret' => $this->keys[1], 'grant_type' => 'client_credentials'];
        $tokenOptions = (array) ($this->profile['token_options'] ?? []);
        $headers = (array) ($tokenOptions['headers'] ?? []);
        if (!empty($tokenOptions['basic'])) {
            $headers[] = 'Authorization: Basic ' . base64_encode($this->keys[0] . ':' . $this->keys[1]);
            if (!empty($tokenOptions['omit_client_body'])) unset($body['client_id'], $body['client_secret']);
        }
        $response = $this->send('POST', $base . '/' . ltrim($tokenPath, '/'), $headers, $body, 'form');
        $data = is_array($response['data'] ?? null) ? $response['data'] : [];
        $token = trim((string) ($data['access_token'] ?? $data['token'] ?? ''));
        if ($token === '') return null;
        $this->accessToken = $token;
        $this->accessTokenExpiresAt = time() + max(60, (int) ($data['expires_in'] ?? 3600));
        return $token;
    }

    private function send(string $method, string $url, array $headers, mixed $data, string $format): array {
        if (is_callable($this->transport)) {
            $result = call_user_func($this->transport, $method, $url, $headers, $data, ['format' => $format], $this);
            return is_array($result) ? $result : ['code' => 0, 'data' => null, 'error' => 'Invalid custom transport response.'];
        }
        if (!function_exists('curl_init')) return ['code' => 0, 'data' => null, 'error' => 'PHP cURL extension is unavailable.'];
        if (strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https') {
            return ['code' => 0, 'data' => null, 'error' => 'Insecure courier API URL refused.'];
        }
        $hasAccept = false; $hasType = false;
        foreach ($headers as $header) {
            $lower = strtolower((string) $header);
            $hasAccept = $hasAccept || str_starts_with($lower, 'accept:');
            $hasType = $hasType || str_starts_with($lower, 'content-type:');
        }
        if (!$hasAccept) $headers[] = 'Accept: application/json';
        $body = $data;
        if ($data !== null && $format === 'form') {
            if (!$hasType) $headers[] = 'Content-Type: application/x-www-form-urlencoded';
            $body = http_build_query((array) $data, '', '&', PHP_QUERY_RFC3986);
        } elseif ($data !== null && $format === 'xml') {
            if (!$hasType) $headers[] = 'Content-Type: text/xml; charset=utf-8';
            $body = is_string($data) ? $data : (string) ($data['xml'] ?? '');
        } elseif ($data !== null) {
            if (!$hasType) $headers[] = 'Content-Type: application/json';
            try { $body = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); }
            catch (\JsonException $error) { return ['code' => 0, 'data' => null, 'error' => $error->getMessage()]; }
        }
        $headers[] = 'User-Agent: MyStack-PHPA-Courier/1.0';
        $responseHeaders = [];
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXREDIRS => 0, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                $length = strlen($line);
                if (str_contains($line, ':')) { [$name, $value] = explode(':', $line, 2); $responseHeaders[strtolower(trim($name))] = trim($value); }
                return $length;
            },
        ]);
        if ($data !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $raw = curl_exec($ch); $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch); $errno = curl_errno($ch); curl_close($ch);
        if ($raw === false || $errno !== 0) return ['code' => $code, 'data' => null, 'raw' => $raw, 'headers' => $responseHeaders, 'error' => $error ?: 'Courier request failed.'];
        $decoded = $raw;
        if (preg_match('/^\s*[\[{]/', $raw)) {
            $json = json_decode($raw, true);
            if (json_last_error() === JSON_ERROR_NONE) $decoded = $json;
        } elseif (preg_match('/^\s*</', $raw) && function_exists('simplexml_load_string')) {
            $previous = libxml_use_internal_errors(true);
            $xml = simplexml_load_string($raw, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
            libxml_clear_errors(); libxml_use_internal_errors($previous);
            if ($xml !== false) {
                $json = json_encode($xml, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $array = is_string($json) ? json_decode($json, true) : null;
                if (is_array($array)) $decoded = $array;
            }
        }
        return ['code' => $code, 'data' => $decoded, 'raw' => $raw, 'headers' => $responseHeaders, 'error' => $code >= 200 && $code < 300 ? null : 'Courier returned HTTP ' . $code . '.'];
    }

    private function normalize(string $operation, array $response): array {
        $code = (int) ($response['code'] ?? 0);
        $data = $response['data'] ?? null;
        $ok = $code >= 200 && $code < 300;
        if (is_array($data)) {
            if (array_key_exists('success', $data)) $ok = $ok && filter_var($data['success'], FILTER_VALIDATE_BOOL);
            if (isset($data['status']) && is_bool($data['status'])) $ok = $ok && $data['status'];
            if (isset($data['response_code']) && is_numeric($data['response_code'])) $ok = $ok && (int) $data['response_code'] < 400;
        }
        $tracking = $this->find($data, ['tracking_code', 'tracking_id', 'tracking_number', 'consignment_id', 'consignmentId', 'shipmentTrackingNumber', 'shipment_number', 'ecr', 'waybill_number', 'airWaybillNumber']);
        $status = $this->find($data, ['delivery_status', 'shipment_status', 'current_status', 'status', 'status_name', 'latestStatus']);
        $label = $this->find($data, ['label_url', 'labelUrl', 'label', 'print_url', 'documents.0.url']);
        $message = $response['error'] ?? $this->find($data, ['message', 'error_description', 'error.message', 'errors.0.message', 'errors.0']);
        return [
            'success' => $ok,
            'courier' => strtolower($this->name()),
            'operation' => $operation,
            'code' => $ok ? null : ($code > 0 ? 'http_' . $code : 'network_error'),
            'message' => $message === null ? ($ok ? null : 'Courier request failed.') : (is_scalar($message) ? (string) $message : json_encode($message)),
            'tracking_id' => is_scalar($tracking) ? (string) $tracking : null,
            'status' => is_scalar($status) ? (string) $status : null,
            'label_url' => is_string($label) && filter_var($label, FILTER_VALIDATE_URL) && in_array(strtolower((string) parse_url($label, PHP_URL_SCHEME)), ['http', 'https'], true) ? $label : null,
            'http_code' => $code,
            'raw' => $data,
        ];
    }

    private function find(mixed $data, array $paths): mixed {
        if (!is_array($data)) return null;
        foreach ($paths as $path) {
            $value = $data;
            foreach (explode('.', $path) as $segment) {
                if (!is_array($value) || !array_key_exists($segment, $value)) { $value = null; break; }
                $value = $value[$segment];
            }
            if ($value !== null && $value !== '') return $value;
        }
        foreach ($data as $value) {
            if (is_array($value) && ($found = $this->find($value, $paths)) !== null) return $found;
        }
        return null;
    }

    private function simulateOperation(string $operation, array $payload, array $options): array {
        $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '', $this->name()) ?? 'courier');
        $prefix = strtoupper(substr($slug, 0, 3));
        $isBd = strtoupper((string) ($this->profile['region'] ?? '')) === 'BD';
        if ($operation === 'create') {
            $trackingId = (string) ($options['fake_tracking_id'] ?? $payload['tracking_id'] ?? ($prefix . '-SIM-' . strtoupper(bin2hex(random_bytes(4)))));
            $record = [
                'kind' => 'courier',
                'courier' => $slug,
                'courier_name' => $this->name(),
                'tracking_id' => $trackingId,
                'status' => 'pending_pickup',
                'recipient' => (string) ($payload['recipient_name'] ?? $payload['consignee_name'] ?? $payload['receiver'] ?? 'Customer'),
                'city' => (string) ($payload['recipient_city'] ?? $payload['city'] ?? ($isBd ? 'Dhaka' : 'New York')),
                'cod_amount' => (float) ($payload['amount_to_collect'] ?? $payload['cod_amount'] ?? 0),
                'label_url' => 'https://sandbox.mystack.local/courier/' . rawurlencode($slug) . '/label/' . rawurlencode($trackingId) . '.pdf',
                'created_at' => gmdate('c'),
                'history' => [
                    ['status' => 'order_created', 'at' => gmdate('c'), 'note' => 'Shipment queued in local simulator'],
                    ['status' => 'pending_pickup', 'at' => gmdate('c'), 'note' => $this->name() . ' pickup scheduled'],
                ],
            ];
            PHPA::recordSandboxEntry('courier', $trackingId, $record);
            return [
                'success' => true,
                'fake' => true,
                'sandbox' => true,
                'courier' => strtolower($this->name()),
                'operation' => 'create',
                'code' => null,
                'message' => 'Simulated shipment created.',
                'tracking_id' => $trackingId,
                'status' => 'pending_pickup',
                'label_url' => $record['label_url'],
                'http_code' => 200,
                'raw' => $record,
            ];
        }
        if ($operation === 'track') {
            $trackingId = (string) ($payload['tracking_id'] ?? '');
            $record = PHPA::findSandboxEntry('courier', $trackingId);
            if ($record === null) {
                $record = [
                    'kind' => 'courier',
                    'courier' => $slug,
                    'courier_name' => $this->name(),
                    'tracking_id' => $trackingId,
                    'status' => (string) ($options['status'] ?? 'in_transit'),
                    'created_at' => gmdate('c'),
                    'history' => [
                        ['status' => 'picked_up', 'at' => gmdate('c', time() - 3600), 'note' => 'Picked up from merchant'],
                        ['status' => 'in_transit', 'at' => gmdate('c'), 'note' => 'In transit to destination hub'],
                    ],
                ];
            } elseif (!empty($options['advance_status'])) {
                $steps = ['pending_pickup', 'picked_up', 'in_transit', 'out_for_delivery', 'delivered'];
                $idx = array_search((string) ($record['status'] ?? 'pending_pickup'), $steps, true);
                $next = $idx === false ? 'picked_up' : ($steps[min(count($steps) - 1, $idx + 1)]);
                $record['status'] = $next;
                $record['history'][] = ['status' => $next, 'at' => gmdate('c'), 'note' => 'Status updated in simulator'];
                PHPA::recordSandboxEntry('courier', $trackingId, $record);
            }
            return [
                'success' => true,
                'fake' => true,
                'sandbox' => true,
                'courier' => strtolower($this->name()),
                'operation' => 'track',
                'code' => null,
                'message' => null,
                'tracking_id' => $trackingId,
                'status' => (string) ($record['status'] ?? 'in_transit'),
                'label_url' => $record['label_url'] ?? null,
                'http_code' => 200,
                'raw' => $record,
            ];
        }
        if ($operation === 'rate') {
            $weight = max(0.5, (float) ($payload['weight'] ?? $payload['item_weight'] ?? 1.0));
            $fee = $isBd ? round(60 + ($weight > 1 ? ($weight - 1) * 20 : 0), 2) : round(18 + ($weight * 6.5), 2);
            $currency = $isBd ? 'BDT' : 'USD';
            return [
                'success' => true,
                'fake' => true,
                'sandbox' => true,
                'courier' => strtolower($this->name()),
                'operation' => 'rate',
                'code' => null,
                'message' => null,
                'tracking_id' => null,
                'status' => 'quoted',
                'label_url' => null,
                'http_code' => 200,
                'raw' => ['estimated_fee' => $fee, 'currency' => $currency, 'weight_kg' => $weight, 'eta_days' => $isBd ? '1-3' : '3-6'],
            ];
        }
        if ($operation === 'cancel') {
            $trackingId = (string) ($payload['tracking_id'] ?? '');
            $record = PHPA::findSandboxEntry('courier', $trackingId);
            if ($record !== null) {
                $record['status'] = 'cancelled';
                $record['history'][] = ['status' => 'cancelled', 'at' => gmdate('c'), 'note' => 'Cancelled in simulator'];
                PHPA::recordSandboxEntry('courier', $trackingId, $record);
            }
            return [
                'success' => true,
                'fake' => true,
                'sandbox' => true,
                'courier' => strtolower($this->name()),
                'operation' => 'cancel',
                'code' => null,
                'message' => 'Simulated parcel cancelled.',
                'tracking_id' => $trackingId,
                'status' => 'cancelled',
                'label_url' => null,
                'http_code' => 200,
                'raw' => $record ?? ['tracking_id' => $trackingId, 'status' => 'cancelled'],
            ];
        }
        if ($operation === 'label') {
            $trackingId = (string) ($payload['tracking_id'] ?? '');
            $labelUrl = 'https://sandbox.mystack.local/courier/' . rawurlencode($slug) . '/label/' . rawurlencode($trackingId) . '.pdf';
            return [
                'success' => true,
                'fake' => true,
                'sandbox' => true,
                'courier' => strtolower($this->name()),
                'operation' => 'label',
                'code' => null,
                'message' => null,
                'tracking_id' => $trackingId,
                'status' => 'label_ready',
                'label_url' => $labelUrl,
                'http_code' => 200,
                'raw' => ['tracking_id' => $trackingId, 'label_url' => $labelUrl],
            ];
        }
        return [
            'success' => true,
            'fake' => true,
            'sandbox' => true,
            'courier' => strtolower($this->name()),
            'operation' => $operation,
            'code' => null,
            'message' => 'Simulated ' . $operation . ' completed.',
            'tracking_id' => $payload['tracking_id'] ?? null,
            'status' => 'completed',
            'label_url' => null,
            'http_code' => 200,
            'raw' => ['operation' => $operation, 'payload' => $payload],
        ];
    }

    private function failure(string $code, string $message, string $operation, array $extra = []): array {
        return ['success' => false, 'courier' => strtolower($this->name()), 'operation' => $operation, 'code' => $code, 'message' => $message, 'tracking_id' => null, 'status' => null, 'label_url' => null, 'http_code' => 0, 'raw' => null, ...$extra];
    }
}

class PHPA {
    private static array $gateways = [];
    private static array $couriers = [];
    private static bool $fakeMode = false;
    private static array $sandboxMemory = [];
    private const COURIERS = [
        // Bangladesh: public merchant APIs are wired directly; contract/private
        // APIs remain first-class configurable profiles instead of guessed URLs.
        'pathao' => [
            'name' => 'Pathao', 'region' => 'BD', 'auth' => 'oauth_password',
            'base_url' => 'https://api-hermes.pathao.com',
            'sandbox_url' => 'https://courier-api-sandbox.pathao.com',
            'token_path' => '/aladdin/api/v1/issue-token',
            'docs' => 'https://merchant.pathao.com/courier/developer-api',
            'endpoints' => [
                'create' => ['method' => 'POST', 'path' => '/aladdin/api/v1/orders'],
                'track' => ['method' => 'GET', 'path' => '/aladdin/api/v1/orders/{tracking_id}/info'],
                'rate' => ['method' => 'POST', 'path' => '/aladdin/api/v1/merchant/price-plan'],
                'locations' => ['method' => 'GET', 'path' => '/aladdin/api/v1/countries/1/city-list'],
                'zones' => ['method' => 'GET', 'path' => '/aladdin/api/v1/cities/{city_id}/zone-list'],
                'areas' => ['method' => 'GET', 'path' => '/aladdin/api/v1/zones/{zone_id}/area-list'],
                'stores' => ['method' => 'GET', 'path' => '/aladdin/api/v1/stores'],
                'create_store' => ['method' => 'POST', 'path' => '/aladdin/api/v1/stores'],
            ],
        ],
        'steadfast' => [
            'name' => 'Steadfast', 'region' => 'BD', 'auth' => 'headers',
            'key_headers' => ['Api-Key', 'Secret-Key'], 'base_url' => 'https://portal.packzy.com/api/v1',
            'docs' => 'https://docs.steadfast.com.bd/',
            'endpoints' => [
                'create' => ['method' => 'POST', 'path' => '/create_order'],
                'track' => ['method' => 'GET', 'path' => '/status_by_trackingcode/{tracking_id}'],
                'balance' => ['method' => 'GET', 'path' => '/get_balance'],
                'bulk' => ['method' => 'POST', 'path' => '/create_order/bulk-order'],
                'return_request' => ['method' => 'POST', 'path' => '/create_return_request'],
                'return_status' => ['method' => 'GET', 'path' => '/get_return_request/{id}'],
                'police_stations' => ['method' => 'GET', 'path' => '/get_police_stations'],
            ],
        ],
        'redx' => [
            'name' => 'RedX', 'region' => 'BD', 'auth' => 'bearer',
            'auth_header' => 'API-ACCESS-TOKEN',
            'base_url' => 'https://openapi.redx.com.bd',
            'sandbox_url' => 'https://sandbox.redx.com.bd',
            'docs' => 'https://redx.com.bd/developer-api/',
            'endpoints' => [
                'create' => ['method' => 'POST', 'path' => '/v1.0.0-beta/parcel'],
                'track' => ['method' => 'GET', 'path' => '/v1.0.0-beta/parcel/track/{tracking_id}'],
                'info' => ['method' => 'GET', 'path' => '/v1.0.0-beta/parcel/info/{tracking_id}'],
                'rate' => ['method' => 'GET', 'path' => '/v1.0.0-beta/charge/charge_calculator', 'payload' => 'query'],
                'pickup' => ['method' => 'GET', 'path' => '/v1.0.0-beta/pickup/stores'],
                'locations' => ['method' => 'GET', 'path' => '/v1.0.0-beta/areas', 'payload' => 'query'],
            ],
        ],
        'ecourier' => [
            'name' => 'eCourier', 'region' => 'BD', 'auth' => 'headers',
            'key_headers' => ['API-KEY', 'API-SECRET', 'USER-ID'],
            'base_url' => 'https://backoffice.ecourier.com.bd/api',
            'sandbox_url' => 'https://staging.ecourier.com.bd/api',
            'docs' => 'https://ecourier.com.bd/wp-content/uploads/eCourier_Merchant_API_Document_General_v5.2.pdf',
            'endpoints' => [
                'create' => ['method' => 'POST', 'path' => '/order-place'],
                'track' => ['method' => 'POST', 'path' => '/track'],
                'cancel' => ['method' => 'POST', 'path' => '/cancel-order'],
                'label' => ['method' => 'POST', 'path' => '/label-print'],
                'locations' => ['method' => 'POST', 'path' => '/city-list'],
            ],
        ],
        'paperfly' => ['name' => 'Paperfly', 'region' => 'BD', 'auth' => 'headers', 'key_headers' => ['API-Key'], 'docs' => 'https://paperfly.com.bd/', 'endpoints' => []],
        'deliverytiger' => ['name' => 'Delivery Tiger', 'region' => 'BD', 'auth' => 'bearer', 'docs' => 'https://deliverytiger.com.bd/', 'endpoints' => []],
        'carrybee' => ['name' => 'CarryBee', 'region' => 'BD', 'auth' => 'bearer', 'docs' => 'https://carrybee.com/', 'endpoints' => []],
        'sundarban' => ['name' => 'Sundarban Courier', 'region' => 'BD', 'auth' => 'headers', 'key_headers' => ['API-Key'], 'docs' => 'https://www.sundarbancourierltd.com/', 'endpoints' => []],
        'saparibahan' => ['name' => 'S.A. Paribahan', 'region' => 'BD', 'auth' => 'headers', 'key_headers' => ['API-Key'], 'docs' => 'https://saparibahan.com/', 'endpoints' => []],
        'ajr' => ['name' => 'AJR Courier', 'region' => 'BD', 'auth' => 'headers', 'key_headers' => ['API-Key'], 'docs' => 'https://ajrcourier.com/', 'endpoints' => []],

        // International carriers. Payloads are the official provider-native
        // request objects; PHPA handles auth, transport, environment and output.
        'dhl' => [
            'name' => 'DHL', 'region' => 'GLOBAL', 'auth' => 'basic',
            'base_url' => 'https://express.api.dhl.com/mydhlapi',
            'sandbox_url' => 'https://express.api.dhl.com/mydhlapi/test',
            'docs' => 'https://developer.dhl.com/api-reference/mydhl-api-dhl-express',
            'endpoints' => [
                'create' => ['method' => 'POST', 'path' => '/shipments'],
                'track' => ['method' => 'GET', 'path' => '/shipments/{tracking_id}/tracking'],
                'rate' => ['method' => 'POST', 'path' => '/rates'],
                'pickup' => ['method' => 'POST', 'path' => '/pickups'],
            ],
        ],
        'fedex' => [
            'name' => 'FedEx', 'region' => 'GLOBAL', 'auth' => 'oauth_client',
            'base_url' => 'https://apis.fedex.com', 'sandbox_url' => 'https://apis-sandbox.fedex.com',
            'token_path' => '/oauth/token', 'docs' => 'https://developer.fedex.com/api/en-us/catalog.html',
            'endpoints' => [
                'create' => ['method' => 'POST', 'path' => '/ship/v1/shipments'],
                'track' => ['method' => 'POST', 'path' => '/track/v1/trackingnumbers'],
                'rate' => ['method' => 'POST', 'path' => '/rate/v1/rates/quotes'],
                'cancel' => ['method' => 'PUT', 'path' => '/ship/v1/shipments/cancel'],
            ],
        ],
        'ups' => [
            'name' => 'UPS', 'region' => 'GLOBAL', 'auth' => 'oauth_client',
            'base_url' => 'https://onlinetools.ups.com', 'sandbox_url' => 'https://wwwcie.ups.com',
            'token_path' => '/security/v1/oauth/token',
            'token_options' => ['basic' => true, 'omit_client_body' => true],
            'docs' => 'https://developer.ups.com/',
            'endpoints' => [
                'create' => ['method' => 'POST', 'path' => '/api/shipments/v2409/ship'],
                'track' => ['method' => 'GET', 'path' => '/api/track/v1/details/{tracking_id}'],
                'rate' => ['method' => 'POST', 'path' => '/api/rating/v2409/Rate'],
                'cancel' => ['method' => 'DELETE', 'path' => '/api/shipments/v2409/void/cancel/{tracking_id}'],
            ],
        ],
        'usps' => [
            'name' => 'USPS', 'region' => 'US', 'auth' => 'oauth_client',
            'base_url' => 'https://apis.usps.com', 'sandbox_url' => 'https://apis-tem.usps.com',
            'token_path' => '/oauth2/v3/token', 'docs' => 'https://developers.usps.com/',
            'endpoints' => [
                'create' => ['method' => 'POST', 'path' => '/labels/v3/label'],
                'track' => ['method' => 'GET', 'path' => '/tracking/v3/tracking/{tracking_id}'],
                'rate' => ['method' => 'POST', 'path' => '/prices/v3/base-rates/search'],
                'cancel' => ['method' => 'DELETE', 'path' => '/labels/v3/label/{tracking_id}'],
            ],
        ],
        'royalmail' => [
            'name' => 'Royal Mail', 'region' => 'GB', 'auth' => 'headers',
            'key_headers' => ['X-IBM-Client-Id', 'X-IBM-Client-Secret'],
            'base_url' => 'https://api.royalmail.net/shipping/v2',
            'sandbox_url' => 'https://pp.api.royalmail.net/shipping/v2',
            'docs' => 'https://developer.royalmail.net/',
            'endpoints' => [
                'create' => ['method' => 'POST', 'path' => '/shipments'],
                'cancel' => ['method' => 'DELETE', 'path' => '/{tracking_id}'],
                'label' => ['method' => 'PUT', 'path' => '/{tracking_id}/label'],
            ],
        ],
        'canadapost' => [
            'name' => 'Canada Post', 'region' => 'CA', 'auth' => 'basic',
            'base_url' => 'https://soa-gw.canadapost.ca', 'sandbox_url' => 'https://ct.soa-gw.canadapost.ca',
            'docs' => 'https://www.canadapost-postescanada.ca/cpc/en/commercial/integrate-apis.page',
            'endpoints' => [
                'track' => ['method' => 'GET', 'path' => '/vis/track/pin/{tracking_id}/detail'],
            ],
        ],
        'australiapost' => [
            'name' => 'Australia Post', 'region' => 'AU', 'auth' => 'basic',
            'base_url' => 'https://digitalapi.auspost.com.au/shipping/v1',
            'sandbox_url' => 'https://digitalapi.auspost.com.au/test/shipping/v1',
            'docs' => 'https://developers.auspost.com.au/apis/shipping-and-tracking/reference',
            'endpoints' => [
                'create' => ['method' => 'POST', 'path' => '/shipments'],
                'track' => ['method' => 'GET', 'path' => '/track', 'payload' => 'query'],
                'label' => ['method' => 'POST', 'path' => '/labels'],
            ],
        ],
        'aramex' => [
            'name' => 'Aramex', 'region' => 'GLOBAL', 'auth' => 'none',
            'base_url' => 'https://ws.aramex.net',
            'docs' => 'https://www.aramex.com/ws/en/developers-solution-center/aramex-apis',
            'endpoints' => [
                'create' => ['method' => 'POST', 'path' => '/ShippingAPI.V2/Shipping/Service_1_0.svc', 'format' => 'xml'],
                'track' => ['method' => 'POST', 'path' => '/ShippingAPI.V2/Tracking/Service_1_0.svc', 'format' => 'xml'],
                'rate' => ['method' => 'POST', 'path' => '/ShippingAPI.V2/RateCalculator/Service_1_0.svc', 'format' => 'xml'],
            ],
        ],
        'dpd' => ['name' => 'DPD', 'region' => 'EU', 'auth' => 'bearer', 'docs' => 'https://developer.dpd.com/', 'endpoints' => []],
        'gls' => ['name' => 'GLS', 'region' => 'EU', 'auth' => 'headers', 'key_headers' => ['X-API-Key'], 'docs' => 'https://api-portal.gls.nl/', 'endpoints' => []],
    ];
    private const CAPABILITIES = [
        'stripe' =>       ['charge', 'verify', 'refund', 'webhook', 'sandbox', 'fake'],
        'paypal' =>       ['charge', 'verify', 'refund', 'sandbox', 'fake'],
        'razorpay' =>     ['charge', 'verify', 'refund', 'webhook', 'sandbox', 'fake'],
        'braintree' =>    ['charge', 'verify', 'refund', 'sandbox', 'fake'],
        'authorize' =>    ['charge', 'verify', 'sandbox', 'fake'],
        'twocheckout' =>  ['charge', 'fake'],
        'payoneer' =>     ['charge', 'fake'],
        'square' =>       ['charge', 'verify', 'refund', 'sandbox', 'fake'],
        'adyen' =>        ['charge', 'refund', 'webhook', 'sandbox', 'fake'],
        'mollie' =>       ['charge', 'verify', 'refund', 'webhook', 'fake'],
        'paystack' =>     ['charge', 'verify', 'refund', 'webhook', 'fake'],
        'flutterwave' =>  ['charge', 'verify', 'refund', 'webhook', 'fake'],
        'paddle' =>       ['charge', 'verify', 'refund', 'webhook', 'sandbox', 'fake'],
        'lemonsqueezy' => ['charge', 'verify', 'webhook', 'fake'],
        'coinbase' =>     ['charge', 'verify', 'webhook', 'fake'],
        'binance' =>      ['charge', 'verify', 'fake'],
        'coinpayments' => ['charge', 'verify', 'fake'],
        'bitpay' =>       ['charge', 'verify', 'sandbox', 'fake'],
        'nowpayments' =>  ['charge', 'verify', 'webhook', 'fake'],
        'cryptocom' =>    ['charge', 'fake'],
        'coingate' =>     ['charge', 'verify', 'sandbox', 'fake'],
        'btcpay' =>       ['charge', 'verify', 'refund', 'webhook', 'sandbox', 'fake'],
        'trustwallet' =>  ['fake'],
        'metamask' =>     ['fake'],
        'bkash' =>        ['charge', 'verify', 'refund', 'sandbox', 'fake'],
        'nagad' =>        ['charge', 'verify', 'sandbox', 'fake'],
        'eps' =>          ['charge', 'verify', 'webhook', 'sandbox', 'fake'],
        'rocket' =>       ['fake'],
        'sslcommerz' =>   ['charge', 'verify', 'refund', 'webhook', 'sandbox', 'fake'],
        'aamarpay' =>     ['charge', 'verify', 'webhook', 'sandbox', 'fake'],
        'surjopay' =>     ['charge', 'verify', 'sandbox', 'fake'],
        'portwallet' =>   ['charge', 'verify', 'refund', 'sandbox', 'fake'],
        'upay' =>         ['fake'],
        'shurjomukhi' =>  ['fake'],
        'nexuspay' =>     ['fake'],
    ];

    public static function fake(bool $enabled = true): void {
        self::$fakeMode = $enabled;
    }

    public static function isFake(): bool {
        return self::$fakeMode;
    }

    public static function recordSandboxEntry(string $kind, string $id, array $record): void {
        $id = trim($id);
        if ($id === '') return;
        $key = $kind . ':' . $id;
        self::$sandboxMemory[$key] = $record;
        if (count(self::$sandboxMemory) > 60) {
            self::$sandboxMemory = array_slice(self::$sandboxMemory, -60, null, true);
        }
        if (class_exists('PHLS')) {
            try {
                PHLS::add('phpa:sim:' . hash('sha256', $key), $record, 60 * 24 * 7, ['phpa-sandbox']);
                $index = PHLS::get('phpa:sim:index');
                $index = is_array($index) ? $index : array();
                array_unshift($index, ['kind' => $kind, 'id' => $id, 'at' => $record['created_at'] ?? gmdate('c')]);
                $dedup = array();
                $seen = array();
                foreach ($index as $row) {
                    $k = ($row['kind'] ?? '') . ':' . ($row['id'] ?? '');
                    if ($k === ':' || isset($seen[$k])) continue;
                    $seen[$k] = true;
                    $dedup[] = $row;
                    if (count($dedup) >= 50) break;
                }
                PHLS::add('phpa:sim:index', $dedup, 60 * 24 * 7, ['phpa-sandbox']);
            } catch (\Throwable $ignored) {}
        }
    }

    public static function findSandboxEntry(string $kind, string $id): ?array {
        $id = trim($id);
        if ($id === '') return null;
        $key = $kind . ':' . $id;
        if (isset(self::$sandboxMemory[$key])) return self::$sandboxMemory[$key];
        if (class_exists('PHLS')) {
            try {
                $row = PHLS::get('phpa:sim:' . hash('sha256', $key));
                if (is_array($row)) {
                    self::$sandboxMemory[$key] = $row;
                    return $row;
                }
            } catch (\Throwable $ignored) {}
        }
        return null;
    }

    public static function sandboxHistory(int $limit = 30): array {
        $limit = max(1, min(50, $limit));
        $out = array();
        if (class_exists('PHLS')) {
            try {
                $index = PHLS::get('phpa:sim:index');
                if (is_array($index)) {
                    foreach (array_slice($index, 0, $limit) as $meta) {
                        $row = self::findSandboxEntry((string) ($meta['kind'] ?? ''), (string) ($meta['id'] ?? ''));
                        if ($row !== null) $out[] = $row;
                    }
                    return $out;
                }
            } catch (\Throwable $ignored) {}
        }
        return array_slice(array_reverse(array_values(self::$sandboxMemory)), 0, $limit);
    }

    public static function clearSandboxHistory(): bool {
        self::$sandboxMemory = array();
        if (class_exists('PHLS')) {
            try {
                if (method_exists('PHLS', 'flushByTag')) {
                    PHLS::flushByTag('phpa-sandbox');
                }
                PHLS::remove('phpa:sim:index');
                return true;
            } catch (\Throwable $ignored) {}
        }
        return true;
    }

    public static function gateway(string $name): PHPAGatewayInterface {
        return self::__callStatic($name, array());
    }

    public static function charge(
        float $amount,
        string $currency,
        string|PHPAGatewayInterface $gateway,
        string $orderId = '',
        array $options = []
    ): array {
        $adapter = is_string($gateway) ? self::gateway($gateway) : $gateway;
        if (!empty($options['keys']) && is_array($options['keys'])) {
            $k = array_values($options['keys']);
            $adapter->setKeys((string) ($k[0] ?? ''), (string) ($k[1] ?? ''), (string) ($k[2] ?? ''), (string) ($k[3] ?? ''));
        }
        if (isset($options['sandbox']) && method_exists($adapter, 'sandbox')) $adapter->sandbox((bool) $options['sandbox']);
        if (!empty($options['fake']) && method_exists($adapter, 'fake')) $adapter->fake($options['fake']);
        $resolvedOrderId = trim($orderId) !== '' ? $orderId : ('ORD-' . strtoupper(bin2hex(random_bytes(4))));
        return $adapter->charge($amount, $currency, $resolvedOrderId, $options);
    }

    public static function verify(string|PHPAGatewayInterface $gateway, string $transactionId, array $options = []): array {
        $adapter = is_string($gateway) ? self::gateway($gateway) : $gateway;
        if (!empty($options['keys']) && is_array($options['keys'])) {
            $k = array_values($options['keys']);
            $adapter->setKeys((string) ($k[0] ?? ''), (string) ($k[1] ?? ''), (string) ($k[2] ?? ''), (string) ($k[3] ?? ''));
        }
        if (isset($options['sandbox']) && method_exists($adapter, 'sandbox')) $adapter->sandbox((bool) $options['sandbox']);
        if (!empty($options['fake']) && method_exists($adapter, 'fake')) $adapter->fake($options['fake']);
        return $adapter->verify($transactionId);
    }

    public static function refund(string|PHPAGatewayInterface $gateway, string $transactionId, ?float $amount = null, array $options = []): array {
        $adapter = is_string($gateway) ? self::gateway($gateway) : $gateway;
        if (!empty($options['keys']) && is_array($options['keys'])) {
            $k = array_values($options['keys']);
            $adapter->setKeys((string) ($k[0] ?? ''), (string) ($k[1] ?? ''), (string) ($k[2] ?? ''), (string) ($k[3] ?? ''));
        }
        if (isset($options['sandbox']) && method_exists($adapter, 'sandbox')) $adapter->sandbox((bool) $options['sandbox']);
        if (!empty($options['fake']) && method_exists($adapter, 'fake')) $adapter->fake($options['fake']);
        if (method_exists($adapter, 'refund')) {
            return $adapter->refund($transactionId, $amount);
        }
        return ['success' => false, 'gateway' => '', 'code' => 'unsupported_operation', 'message' => 'Refund is not supported by this adapter.'];
    }

    public static function handleWebhook(string|PHPAGatewayInterface $gateway, string $payload, array $headers = [], array $context = []): array {
        $adapter = is_string($gateway) ? self::gateway($gateway) : $gateway;
        if (!empty($context['keys']) && is_array($context['keys'])) {
            $k = array_values($context['keys']);
            $adapter->setKeys((string) ($k[0] ?? ''), (string) ($k[1] ?? ''), (string) ($k[2] ?? ''), (string) ($k[3] ?? ''));
        }
        if (isset($context['sandbox']) && method_exists($adapter, 'sandbox')) $adapter->sandbox((bool) $context['sandbox']);
        if (!empty($context['fake']) && method_exists($adapter, 'fake')) $adapter->fake($context['fake']);
        if (method_exists($adapter, 'webhook')) {
            return $adapter->webhook($payload, $headers, $context);
        }
        return ['success' => false, 'gateway' => '', 'code' => 'unsupported_operation', 'message' => 'Webhook handling is not supported by this adapter.'];
    }

    public static function gatewayProfiles(): array {
        $profiles = [
            'stripe'       => ['name' => 'Stripe', 'region' => 'GLOBAL', 'keys' => ['Secret Key (sk_*)', 'Publishable Key (optional)', 'Webhook Secret (whsec_*)']],
            'paypal'       => ['name' => 'PayPal', 'region' => 'GLOBAL', 'keys' => ['Client ID', 'Client Secret']],
            'razorpay'     => ['name' => 'Razorpay', 'region' => 'GLOBAL', 'keys' => ['Key ID', 'Key Secret', 'Webhook Secret']],
            'braintree'    => ['name' => 'Braintree', 'region' => 'GLOBAL', 'keys' => ['Merchant ID', 'Public Key', 'Private Key']],
            'authorize'    => ['name' => 'Authorize.Net', 'region' => 'GLOBAL', 'keys' => ['API Login ID', 'Transaction Key']],
            'twocheckout'  => ['name' => '2Checkout / Verifone', 'region' => 'GLOBAL', 'keys' => ['Merchant Code', 'Secret Key']],
            'payoneer'     => ['name' => 'Payoneer', 'region' => 'GLOBAL', 'keys' => ['Program ID / User', 'API Token']],
            'square'       => ['name' => 'Square', 'region' => 'GLOBAL', 'keys' => ['Access Token']],
            'adyen'        => ['name' => 'Adyen', 'region' => 'GLOBAL', 'keys' => ['API Key', 'Merchant Account', 'HMAC Key (hex)', 'Live URL Prefix']],
            'mollie'       => ['name' => 'Mollie', 'region' => 'GLOBAL', 'keys' => ['API Key (live_*/test_*)']],
            'paystack'     => ['name' => 'Paystack', 'region' => 'GLOBAL', 'keys' => ['Secret Key (sk_*)']],
            'flutterwave'  => ['name' => 'Flutterwave', 'region' => 'GLOBAL', 'keys' => ['Secret Key', 'Webhook Hash']],
            'paddle'       => ['name' => 'Paddle Billing', 'region' => 'GLOBAL', 'keys' => ['API Key', 'Webhook Secret']],
            'lemonsqueezy' => ['name' => 'Lemon Squeezy', 'region' => 'GLOBAL', 'keys' => ['API Key', 'Store ID', 'Webhook Secret']],
            'coinbase'     => ['name' => 'Coinbase Commerce', 'region' => 'CRYPTO', 'keys' => ['API Key', '', 'Webhook Secret']],
            'binance'      => ['name' => 'Binance Pay', 'region' => 'CRYPTO', 'keys' => ['Certificate SN / API Key', 'Secret Key']],
            'coinpayments' => ['name' => 'CoinPayments', 'region' => 'CRYPTO', 'keys' => ['Public Key', 'Private Key']],
            'bitpay'       => ['name' => 'BitPay', 'region' => 'CRYPTO', 'keys' => ['Merchant Token']],
            'nowpayments'  => ['name' => 'NOWPayments', 'region' => 'CRYPTO', 'keys' => ['API Key', 'IPN Secret']],
            'cryptocom'    => ['name' => 'Crypto.com Pay', 'region' => 'CRYPTO', 'keys' => ['Secret Key']],
            'coingate'     => ['name' => 'CoinGate', 'region' => 'CRYPTO', 'keys' => ['API Auth Token']],
            'btcpay'       => ['name' => 'BTCPay Server', 'region' => 'CRYPTO', 'keys' => ['API Key', 'Server Base URL', 'Store ID', 'Webhook Secret']],
            'trustwallet'  => ['name' => 'Trust Wallet (Adapter)', 'region' => 'CRYPTO', 'keys' => ['Custom Logic / Wallet Address']],
            'metamask'     => ['name' => 'MetaMask Web3 (Adapter)', 'region' => 'CRYPTO', 'keys' => ['Custom Logic / RPC Endpoint']],
            'bkash'        => ['name' => 'bKash Tokenized', 'region' => 'BD', 'keys' => ['App Key', 'App Secret', 'Username', 'Password']],
            'nagad'        => ['name' => 'Nagad', 'region' => 'BD', 'keys' => ['Nagad Public Key', 'Merchant Private Key', 'Merchant ID']],
            'eps'          => ['name' => 'EPS (Easy Payment System)', 'region' => 'BD', 'keys' => ['User Name', 'Password', 'Hash Key', 'MerchantID|StoreID']],
            'rocket'       => ['name' => 'Rocket (Adapter)', 'region' => 'BD', 'keys' => ['Custom Merchant Logic']],
            'sslcommerz'   => ['name' => 'SSLCommerz', 'region' => 'BD', 'keys' => ['Store ID', 'Store Password']],
            'aamarpay'     => ['name' => 'aamarPay', 'region' => 'BD', 'keys' => ['Store ID', 'Signature Key']],
            'surjopay'     => ['name' => 'shurjoPay', 'region' => 'BD', 'keys' => ['Username', 'Password', 'Prefix']],
            'portwallet'   => ['name' => 'PortWallet', 'region' => 'BD', 'keys' => ['App Key', 'Secret Key']],
            'upay'         => ['name' => 'Upay (Adapter)', 'region' => 'BD', 'keys' => ['Custom Merchant Logic']],
            'shurjomukhi'  => ['name' => 'Shurjomukhi (Adapter)', 'region' => 'BD', 'keys' => ['Custom Merchant Logic']],
            'nexuspay'     => ['name' => 'NexusPay (Adapter)', 'region' => 'BD', 'keys' => ['Custom Merchant Logic']],
        ];
        $out = array();
        foreach (self::available() as $slug) {
            $meta = $profiles[$slug] ?? ['name' => ucfirst($slug), 'region' => 'CUSTOM', 'keys' => ['API Key', 'Secret Key']];
            $meta['slug'] = $slug;
            $meta['capabilities'] = self::gatewayCapabilities($slug);
            $out[$slug] = $meta;
        }
        return $out;
    }

    public static function studioHandler(array $input = []): array { return PHPA_Studio::handle($input); }
    public static function studioMarkup(string $dataUrl = ''): string { return PHPA_Studio::markup($dataUrl); }
    public static function studioCss(): string { return PHPA_Studio::css(); }
    public static function studioScript(string $dataUrl = ''): string { return PHPA_Studio::script($dataUrl); }
    public static function courier(string $name): PHPACourierInterface {
        $name = self::normalizeCourierName($name);
        if (isset(self::$couriers[$name])) {
            $factory = self::$couriers[$name];
            $courier = $factory();
            if (!$courier instanceof PHPACourierInterface) {
                throw new RuntimeException("PHPA: Courier factory '$name' returned an invalid adapter.");
            }
            return $courier;
        }
        if (!isset(self::COURIERS[$name])) throw new InvalidArgumentException("PHPA: Courier '$name' is not registered.");
        return new PHPA_Courier(self::COURIERS[$name]);
    }
    public static function extendCourier(string $name, callable $factory): void {
        $name = self::normalizeCourierName($name);
        if ($name === '') throw new InvalidArgumentException('PHPA: Courier name is invalid.');
        self::$couriers[$name] = $factory;
    }
    public static function courierAvailable(?string $region = null): array {
        $region = $region === null ? null : strtoupper(trim($region));
        $result = [];
        foreach (self::COURIERS as $slug => $profile) {
            if ($region !== null && strtoupper((string) ($profile['region'] ?? '')) !== $region) continue;
            $result[$slug] = [
                'name' => $profile['name'],
                'region' => $profile['region'],
                'capabilities' => (new PHPA_Courier($profile))->capabilities(),
                'documentation' => $profile['docs'] ?? null,
                'requires_endpoint_configuration' => empty($profile['base_url']),
            ];
        }
        foreach (self::$couriers as $slug => $_) {
            if (!isset($result[$slug]) && $region === null) $result[$slug] = ['name' => $slug, 'region' => 'CUSTOM', 'capabilities' => [], 'documentation' => null, 'requires_endpoint_configuration' => false];
        }
        return $result;
    }
    public static function courierProfile(string $name): array {
        $name = self::normalizeCourierName($name);
        if (!isset(self::COURIERS[$name])) return array();
        $profile = self::COURIERS[$name];
        unset($profile['token_options']);
        return $profile;
    }
    private static function normalizeCourierName(string $name): string {
        $name = strtolower(preg_replace('/[^a-z0-9]+/i', '', trim($name)) ?? '');
        return match ($name) {
            'sa', 'saparibahanlimited' => 'saparibahan',
            'auspost', 'australiapost' => 'australiapost',
            'canadapost', 'postcanada' => 'canadapost',
            'royalmailgroup' => 'royalmail',
            default => $name,
        };
    }
    public static function extend(string $name, string $className): void {
        if (class_exists($className) && is_subclass_of($className, PHPAGatewayInterface::class)) {
            self::$gateways[strtolower($name)] = $className;
        } else { throw new Exception("PHPA: Gateway class '$className' must implement PHPAGatewayInterface."); }
    }
    public static function available(): array {
        $classes = get_declared_classes();
        $gateways = [];
        foreach ($classes as $class) {
            if ($class !== PHPA_BaseGateway::class && str_starts_with($class, 'PHPA_') && is_subclass_of($class, PHPAGatewayInterface::class)) {
                $gateways[] = strtolower(substr($class, 5));
            }
        }
        return array_values(array_unique([...array_keys(self::$gateways), ...$gateways]));
    }
    public static function gatewayCapabilities(string $name): array {
        $enabled = self::CAPABILITIES[strtolower($name)] ?? [];
        return [
            'charge' => in_array('charge', $enabled, true),
            'verify' => in_array('verify', $enabled, true),
            'refund' => in_array('refund', $enabled, true),
            'webhook' => in_array('webhook', $enabled, true),
            'sandbox' => in_array('sandbox', $enabled, true),
            'fake' => true,
        ];
    }
    public static function __callStatic($name, $arguments): PHPAGatewayInterface {
        $name = strtolower($name);
        if (!isset(self::$gateways[$name])) {
            $prebuiltClass = 'PHPA_' . ucfirst($name);
            if (class_exists($prebuiltClass)) { self::$gateways[$name] = $prebuiltClass; } 
            else { throw new Exception("PHPA: Payment Gateway '$name' is not registered."); }
        }
        $className = self::$gateways[$name]; return new $className();
    }
}

// ==========================================
// 🌍 Top 10 International Gateways
// ==========================================
class PHPA_Stripe extends PHPA_BaseGateway {
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        if ($error = $this->validatePayment($amount, $currency, $orderId)) return $error;
        if ($error = $this->requireKeys(1)) return $error;
        $url = "https://api.stripe.com/v1/payment_intents";
        $data = [
            'amount' => $this->minor($amount, $currency),
            'currency' => strtolower($currency),
            'metadata' => ['order_id' => $orderId],
            'automatic_payment_methods' => ['enabled' => 'true'],
        ];
        if (!empty($options['customer'])) $data['customer'] = $options['customer'];
        if (!empty($options['description'])) $data['description'] = $options['description'];
        $res = $this->request('POST', $url, [
            "Authorization: Bearer {$this->key1}",
            "Content-Type: application/x-www-form-urlencoded",
            'Idempotency-Key: ' . ($options['idempotency_key']
                ?? $this->idempotencyKey('charge', $orderId, [$amount, strtoupper($currency)])),
        ], http_build_query($data));
        if ($res['code'] !== 200 || empty($res['data']['id'])) return $this->responseFailure($res, 'charge');
        return $this->success([
            'transaction_id' => $res['data']['id'],
            'client_secret' => $res['data']['client_secret'] ?? null,
            'checkout_url' => null,
            'status' => $res['data']['status'] ?? null,
            'raw' => $res['data'],
        ]);
    }
    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        if ($error = $this->requireKeys(1)) return $error;
        $res = $this->request('GET', "https://api.stripe.com/v1/payment_intents/" . rawurlencode($transactionId), ["Authorization: Bearer {$this->key1}"]);
        if ($res['code'] !== 200) return $this->responseFailure($res, 'verify');
        $data = (array) $res['data'];
        $matches = $this->paymentMatches(
            $data['metadata']['order_id'] ?? null,
            null,
            $data['currency'] ?? null
        );
        return ($data['status'] ?? '') === 'succeeded' && $matches
            ? $this->success(['transaction_id' => $data['id'] ?? $transactionId, 'status' => $data['status'], 'raw' => $data])
            : $this->failure('payment_not_completed', $matches ? 'Payment is not completed.' : 'Payment does not match the expected order.', ['status' => $data['status'] ?? null, 'raw' => $data]);
    }
    public function refund(string $transactionId, ?float $amount = null): array {
        if (is_callable($this->customRefundLogic)) return parent::refund($transactionId, $amount);
        if ($fake = $this->maybeFakeRefund($transactionId, $amount)) return $fake;
        if ($error = $this->requireKeys(1)) return $error;
        $data = ['payment_intent' => $transactionId];
        if ($amount !== null) {
            if ($amount <= 0) return $this->failure('invalid_amount', 'Refund amount must be greater than zero.');
            $data['amount'] = $this->minor($amount, $this->expectedPayment['currency'] ?? 'USD');
        }
        $res = $this->request('POST', 'https://api.stripe.com/v1/refunds', [
            "Authorization: Bearer {$this->key1}",
            'Content-Type: application/x-www-form-urlencoded',
            'Idempotency-Key: ' . $this->idempotencyKey('refund', $transactionId, [$amount]),
        ], http_build_query($data));
        if ($res['code'] !== 200 || empty($res['data']['id'])) return $this->responseFailure($res, 'refund');
        return $this->success(['refund_id' => $res['data']['id'], 'status' => $res['data']['status'] ?? null, 'raw' => $res['data']]);
    }
    public function webhook(string $payload, array $headers = [], array $context = []): array {
        if (is_callable($this->customWebhookLogic)) return parent::webhook($payload, $headers, $context);
        if ($fake = $this->maybeFakeWebhook($payload, $headers, $context)) return $fake;
        $secret = $context['secret'] ?? $this->key3;
        $signatureHeader = $this->header($headers, 'Stripe-Signature');
        if ($secret === '' || $signatureHeader === null) return $this->failure('invalid_webhook', 'Stripe webhook secret or signature is missing.');
        $parts = [];
        foreach (explode(',', $signatureHeader) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, null);
            if ($key !== null && $value !== null) $parts[$key][] = $value;
        }
        $timestamp = (int) ($parts['t'][0] ?? 0);
        if ($timestamp <= 0 || abs(time() - $timestamp) > $this->webhookTolerance) {
            return $this->failure('expired_webhook', 'Stripe webhook timestamp is outside the allowed tolerance.');
        }
        $expected = hash_hmac('sha256', $timestamp . '.' . $payload, $secret);
        $valid = false;
        foreach ($parts['v1'] ?? [] as $signature) $valid = $valid || hash_equals($expected, $signature);
        if (!$valid) return $this->failure('invalid_signature', 'Stripe webhook signature is invalid.');
        try {
            $event = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            return $this->failure('invalid_payload', $error->getMessage());
        }
        if (!$this->acceptWebhookEvent($event['id'] ?? null)) return $this->success(['duplicate' => true, 'event_id' => $event['id'] ?? null]);
        return $this->success(['event_id' => $event['id'] ?? null, 'event' => $event['type'] ?? null, 'data' => $event['data']['object'] ?? null]);
    }
    public function capabilities(): array {
        return ['charge' => true, 'verify' => true, 'refund' => true, 'webhook' => true, 'sandbox' => true, 'fake' => true];
    }
}

class PHPA_Paypal extends PHPA_BaseGateway {
    private function getToken(): ?string {
        if ($this->key1 === '' || $this->key2 === '') return null;
        $url = $this->isSandbox ? "https://api-m.sandbox.paypal.com/v1/oauth2/token" : "https://api-m.paypal.com/v1/oauth2/token";
        $auth = base64_encode("{$this->key1}:{$this->key2}");
        $res = $this->request('POST', $url, ["Authorization: Basic $auth", "Content-Type: application/x-www-form-urlencoded"], "grant_type=client_credentials");
        return $res['data']['access_token'] ?? null;
    }
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        if ($error = $this->validatePayment($amount, $currency, $orderId)) return $error;
        if ($error = $this->requireKeys(2)) return $error;
        $token = $this->getToken();
        if ($token === null) return $this->failure('authentication_failed', 'PayPal access token could not be obtained.');
        $url = $this->isSandbox ? "https://api-m.sandbox.paypal.com/v2/checkout/orders" : "https://api-m.paypal.com/v2/checkout/orders";
        $data = ['intent' => 'CAPTURE', 'purchase_units' => [['reference_id' => $orderId, 'custom_id' => $orderId, 'amount' => ['currency_code' => strtoupper($currency), 'value' => $this->decimal($amount)]]]];
        $returnUrl = (string) ($options['return_url'] ?? $options['success_url'] ?? $options['callback_url'] ?? '');
        $cancelUrl = (string) ($options['cancel_url'] ?? $options['fail_url'] ?? $returnUrl);
        if ($returnUrl !== '' && $cancelUrl !== '') {
            $data['payment_source']['paypal']['experience_context'] = [
                'return_url' => $returnUrl,
                'cancel_url' => $cancelUrl,
                'user_action' => 'PAY_NOW',
            ];
        }
        $res = $this->request('POST', $url, [
            "Authorization: Bearer $token",
            "Content-Type: application/json",
            'PayPal-Request-Id: ' . ($options['idempotency_key'] ?? $this->idempotencyKey('charge', $orderId, [$amount, strtoupper($currency)])),
        ], $data);
        if ($res['code'] !== 201 || empty($res['data']['id'])) return $this->responseFailure($res, 'charge');
        $link = null;
        if(isset($res['data']['links'])) foreach($res['data']['links'] as $l) if($l['rel'] == 'approve') $link = $l['href'];
        return $this->success(['transaction_id' => $res['data']['id'], 'checkout_url' => $link, 'status' => $res['data']['status'] ?? null, 'raw' => $res['data']]);
    }
    public function capture(string $orderId): array {
        if ($error = $this->requireKeys(2)) return $error;
        $token = $this->getToken();
        if ($token === null) return $this->failure('authentication_failed', 'PayPal access token could not be obtained.');
        $base = $this->isSandbox ? "https://api-m.sandbox.paypal.com" : "https://api-m.paypal.com";
        $res = $this->request('POST', $base . '/v2/checkout/orders/' . rawurlencode($orderId) . '/capture', [
            "Authorization: Bearer $token",
            'Content-Type: application/json',
            'PayPal-Request-Id: ' . $this->idempotencyKey('capture', $orderId),
        ], '{}');
        if (!in_array($res['code'], [200, 201], true)) return $this->responseFailure($res, 'capture');
        $capture = $res['data']['purchase_units'][0]['payments']['captures'][0] ?? [];
        return ($res['data']['status'] ?? '') === 'COMPLETED'
            ? $this->success(['transaction_id' => $res['data']['id'] ?? $orderId, 'capture_id' => $capture['id'] ?? null, 'status' => $res['data']['status'], 'raw' => $res['data']])
            : $this->failure('payment_not_completed', 'PayPal order capture is not completed.', ['raw' => $res['data']]);
    }
    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        if ($error = $this->requireKeys(2)) return $error;
        $token = $this->getToken();
        if ($token === null) return $this->failure('authentication_failed', 'PayPal access token could not be obtained.');
        $base = $this->isSandbox ? "https://api-m.sandbox.paypal.com" : "https://api-m.paypal.com";
        $url = $base . '/v2/checkout/orders/' . rawurlencode($transactionId);
        $res = $this->request('GET', $url, ["Authorization: Bearer $token", "Content-Type: application/json"]);
        if ($res['code'] !== 200) return $this->responseFailure($res, 'verify');
        $unit = $res['data']['purchase_units'][0] ?? [];
        $matches = $this->paymentMatches(
            $unit['reference_id'] ?? $unit['custom_id'] ?? null,
            $unit['amount']['value'] ?? null,
            $unit['amount']['currency_code'] ?? null
        );
        return ($res['data']['status'] ?? '') === 'COMPLETED' && $matches
            ? $this->success(['transaction_id' => $res['data']['id'] ?? $transactionId, 'status' => $res['data']['status'], 'raw' => $res['data']])
            : $this->failure('payment_not_completed', $matches ? 'PayPal order is not completed.' : 'PayPal order does not match the expected payment.', ['raw' => $res['data']]);
    }
    public function refund(string $transactionId, ?float $amount = null): array {
        if (is_callable($this->customRefundLogic)) return parent::refund($transactionId, $amount);
        if ($fake = $this->maybeFakeRefund($transactionId, $amount)) return $fake;
        if ($error = $this->requireKeys(2)) return $error;
        $token = $this->getToken();
        if ($token === null) return $this->failure('authentication_failed', 'PayPal access token could not be obtained.');
        $base = $this->isSandbox ? "https://api-m.sandbox.paypal.com" : "https://api-m.paypal.com";
        $data = '{}';
        if ($amount !== null) {
            if ($amount <= 0) return $this->failure('invalid_amount', 'Refund amount must be greater than zero.');
            $data = ['amount' => ['value' => $this->decimal($amount), 'currency_code' => $this->expectedPayment['currency'] ?? 'USD']];
        }
        $res = $this->request('POST', $base . '/v2/payments/captures/' . rawurlencode($transactionId) . '/refund', [
            "Authorization: Bearer $token",
            'Content-Type: application/json',
            'PayPal-Request-Id: ' . $this->idempotencyKey('refund', $transactionId, [$amount]),
        ], $data);
        if (!in_array($res['code'], [200, 201], true) || empty($res['data']['id'])) return $this->responseFailure($res, 'refund');
        return $this->success(['refund_id' => $res['data']['id'], 'status' => $res['data']['status'] ?? null, 'raw' => $res['data']]);
    }
}

class PHPA_Razorpay extends PHPA_BaseGateway {
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        if ($error = $this->validatePayment($amount, $currency, $orderId)) return $error;
        if ($error = $this->requireKeys(2)) return $error;
        $auth = base64_encode("{$this->key1}:{$this->key2}");
        $res = $this->request('POST', 'https://api.razorpay.com/v1/orders', ["Authorization: Basic $auth", "Content-Type: application/json"], ['amount' => $this->minor($amount, $currency), 'currency' => strtoupper($currency), 'receipt' => $orderId, 'notes' => ['order_id' => $orderId]]);
        if ($res['code'] !== 200 || empty($res['data']['id'])) return $this->responseFailure($res, 'charge');
        return $this->success(['transaction_id' => $res['data']['id'], 'status' => $res['data']['status'] ?? null, 'raw' => $res['data']]);
    }
    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        if ($error = $this->requireKeys(2)) return $error;
        $auth = base64_encode("{$this->key1}:{$this->key2}");
        $res = $this->request('GET', "https://api.razorpay.com/v1/orders/" . rawurlencode($transactionId) . "/payments", ["Authorization: Basic $auth"]);
        if ($res['code'] !== 200) return $this->responseFailure($res, 'verify');
        foreach ((array) ($res['data']['items'] ?? []) as $item) {
            if (($item['status'] ?? '') === 'captured') {
                return $this->success(['transaction_id' => $item['id'] ?? null, 'order_id' => $transactionId, 'status' => 'captured', 'raw' => $item]);
            }
        }
        return $this->failure('payment_not_completed', 'No captured Razorpay payment was found for this order.', ['raw' => $res['data']]);
    }
    public function verifySignature(string $orderId, string $paymentId, string $signature): bool {
        if ($this->key2 === '' || $signature === '') return false;
        return hash_equals(hash_hmac('sha256', $orderId . '|' . $paymentId, $this->key2), $signature);
    }
    public function refund(string $transactionId, ?float $amount = null): array {
        if (is_callable($this->customRefundLogic)) return parent::refund($transactionId, $amount);
        if ($fake = $this->maybeFakeRefund($transactionId, $amount)) return $fake;
        if ($error = $this->requireKeys(2)) return $error;
        $auth = base64_encode("{$this->key1}:{$this->key2}");
        $data = new \stdClass();
        if ($amount !== null) {
            if ($amount <= 0) return $this->failure('invalid_amount', 'Refund amount must be greater than zero.');
            $data = ['amount' => $this->minor($amount, $this->expectedPayment['currency'] ?? 'INR')];
        }
        $res = $this->request('POST', 'https://api.razorpay.com/v1/payments/' . rawurlencode($transactionId) . '/refund', [
            "Authorization: Basic $auth",
            'Content-Type: application/json',
            'X-Razorpay-Idempotency-Key: ' . $this->idempotencyKey('refund', $transactionId, [$amount]),
        ], $data);
        if ($res['code'] !== 200 || empty($res['data']['id'])) return $this->responseFailure($res, 'refund');
        return $this->success(['refund_id' => $res['data']['id'], 'status' => $res['data']['status'] ?? null, 'raw' => $res['data']]);
    }
    public function webhook(string $payload, array $headers = [], array $context = []): array {
        if (is_callable($this->customWebhookLogic)) return parent::webhook($payload, $headers, $context);
        if ($fake = $this->maybeFakeWebhook($payload, $headers, $context)) return $fake;
        $secret = $context['secret'] ?? $this->key3;
        $signature = $this->header($headers, 'X-Razorpay-Signature');
        if ($secret === '' || $signature === null) return $this->failure('invalid_webhook', 'Razorpay webhook secret or signature is missing.');
        if (!hash_equals(hash_hmac('sha256', $payload, $secret), $signature)) return $this->failure('invalid_signature', 'Razorpay webhook signature is invalid.');
        try {
            $event = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            return $this->failure('invalid_payload', $error->getMessage());
        }
        $eventId = $this->header($headers, 'X-Razorpay-Event-Id');
        if (!$this->acceptWebhookEvent($eventId)) return $this->success(['duplicate' => true, 'event_id' => $eventId]);
        return $this->success(['event_id' => $eventId, 'event' => $event['event'] ?? null, 'data' => $event['payload'] ?? null]);
    }
}

class PHPA_Braintree extends PHPA_BaseGateway {
    private function graphqlEndpoint(): string {
        return $this->isSandbox ? 'https://payments.sandbox.braintree-api.com/graphql' : 'https://payments.braintree-api.com/graphql';
    }
    private function authHeaders(): array {
        return ['Authorization: Basic ' . base64_encode("{$this->key2}:{$this->key3}"), 'Braintree-Version: 2024-08-01', 'Content-Type: application/json'];
    }
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        if (empty($options['payment_method_id'])) return $this->unsupported('charge');
        if ($error = $this->validatePayment($amount, $currency, $orderId)) return $error;
        if ($error = $this->requireKeys(3)) return $error;
        $query = 'mutation($input: ChargePaymentMethodInput!) { chargePaymentMethod(input: $input) { transaction { id status orderId amount { value currencyCode } } } }';
        $res = $this->request('POST', $this->graphqlEndpoint(), $this->authHeaders(), [
            'query' => $query,
            'variables' => ['input' => [
                'paymentMethodId' => $options['payment_method_id'],
                'transaction' => ['amount' => $this->decimal($amount), 'orderId' => $orderId, 'merchantAccountId' => $options['merchant_account_id'] ?? null],
            ]],
        ]);
        $tx = $res['data']['data']['chargePaymentMethod']['transaction'] ?? null;
        if ($res['code'] !== 200 || empty($tx['id'])) return $this->responseFailure($res, 'charge');
        return $this->success(['transaction_id' => $tx['id'], 'status' => $tx['status'] ?? null, 'raw' => $tx]);
    }
    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        if ($error = $this->requireKeys(3)) return $error;
        $query = 'query($id: ID!) { node(id: $id) { ... on Transaction { id status orderId amount { value currencyCode } } } }';
        $res = $this->request('POST', $this->graphqlEndpoint(), $this->authHeaders(), ['query' => $query, 'variables' => ['id' => $transactionId]]);
        $tx = $res['data']['data']['node'] ?? null;
        if ($res['code'] !== 200 || empty($tx['id'])) return $this->responseFailure($res, 'verify');
        $status = strtoupper((string) ($tx['status'] ?? ''));
        $matches = $this->paymentMatches($tx['orderId'] ?? null, $tx['amount']['value'] ?? null, $tx['amount']['currencyCode'] ?? null);
        return in_array($status, ['SETTLED', 'SETTLING', 'SUBMITTED_FOR_SETTLEMENT'], true) && $matches
            ? $this->success(['transaction_id' => $tx['id'], 'status' => $status, 'raw' => $tx])
            : $this->failure('payment_not_completed', $matches ? 'Braintree transaction is not settled.' : 'Braintree transaction mismatch.', ['status' => $status, 'raw' => $tx]);
    }
    public function refund(string $transactionId, ?float $amount = null): array {
        if (is_callable($this->customRefundLogic)) return parent::refund($transactionId, $amount);
        if ($fake = $this->maybeFakeRefund($transactionId, $amount)) return $fake;
        if ($error = $this->requireKeys(3)) return $error;
        $txInput = ['transactionId' => $transactionId, 'refund' => $amount !== null ? ['amount' => $this->decimal($amount)] : new \stdClass()];
        $query = 'mutation($input: RefundTransactionInput!) { refundTransaction(input: $input) { refund { id status } } }';
        $res = $this->request('POST', $this->graphqlEndpoint(), $this->authHeaders(), ['query' => $query, 'variables' => ['input' => $txInput]]);
        $ref = $res['data']['data']['refundTransaction']['refund'] ?? null;
        if ($res['code'] !== 200 || empty($ref['id'])) return $this->responseFailure($res, 'refund');
        return $this->success(['refund_id' => $ref['id'], 'status' => $ref['status'] ?? null, 'raw' => $ref]);
    }
}

class PHPA_Authorize extends PHPA_BaseGateway {
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        if ($error = $this->validatePayment($amount, $currency, $orderId)) return $error;
        if ($error = $this->requireKeys(2)) return $error;
        $url = $this->isSandbox ? "https://apitest.authorize.net/xml/v1/request.api" : "https://api.authorize.net/xml/v1/request.api";
        $data = ['createTransactionRequest' => ['merchantAuthentication' => ['name' => $this->key1, 'transactionKey' => $this->key2], 'transactionRequest' => ['transactionType' => 'authCaptureTransaction', 'amount' => $this->decimal($amount), 'order' => ['invoiceNumber' => $orderId]]]];
        $res = $this->request('POST', $url, ["Content-Type: application/json"], $data);
        if (($res['data']['messages']['resultCode'] ?? '') !== 'Ok') return $this->responseFailure($res, 'charge');
        return $this->success(['transaction_id' => $res['data']['transactionResponse']['transId'] ?? null, 'status' => 'captured', 'raw' => $res['data']]);
    }
    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        if ($error = $this->requireKeys(2)) return $error;
        $url = $this->isSandbox ? "https://apitest.authorize.net/xml/v1/request.api" : "https://api.authorize.net/xml/v1/request.api";
        $res = $this->request('POST', $url, ['Content-Type: application/json'], [
            'getTransactionDetailsRequest' => [
                'merchantAuthentication' => ['name' => $this->key1, 'transactionKey' => $this->key2],
                'transId' => $transactionId,
            ],
        ]);
        if ($res['code'] !== 200 || ($res['data']['messages']['resultCode'] ?? '') !== 'Ok') return $this->responseFailure($res, 'verify');
        $transaction = (array) ($res['data']['transaction'] ?? []);
        $status = (string) ($transaction['transactionStatus'] ?? '');
        return in_array($status, ['settledSuccessfully', 'capturedPendingSettlement'], true)
            ? $this->success(['transaction_id' => $transaction['transId'] ?? $transactionId, 'status' => $status, 'raw' => $transaction])
            : $this->failure('payment_not_completed', 'Authorize.Net transaction is not captured or settled.', ['status' => $status, 'raw' => $transaction]);
    }
    public function refund(string $transactionId, ?float $amount = null): array { return parent::refund($transactionId, $amount); }
}

class PHPA_Twocheckout extends PHPA_BaseGateway {
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        if ($error = $this->validatePayment($amount, $currency, $orderId)) return $error;
        if ($error = $this->requireKeys(2)) return $error;
        $auth = base64_encode("{$this->key1}:{$this->key2}");
        $res = $this->request('POST', 'https://api.2checkout.com/rest/6.0/orders/', ["Accept: application/json", "Authorization: Basic $auth"], ['Amount' => $this->decimal($amount), 'Currency' => strtoupper($currency), 'ExternalReference' => $orderId]);
        if (($res['code'] ?? 0) !== 200 || empty($res['data']['RefNo'])) return $this->responseFailure($res, 'charge');
        return $this->success(['transaction_id' => $res['data']['RefNo'], 'status' => $res['data']['Status'] ?? 'created', 'raw' => $res['data']]);
    }
    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        return $this->unsupported('verify');
    }
    public function refund(string $transactionId, ?float $amount = null): array { return parent::refund($transactionId, $amount); }
}

class PHPA_Payoneer extends PHPA_BaseGateway {
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        if ($error = $this->validatePayment($amount, $currency, $orderId)) return $error;
        if ($error = $this->requireKeys(2)) return $error;
        $auth = base64_encode("{$this->key1}:{$this->key2}");
        $res = $this->request('POST', 'https://api.payoneer.com/v2/programs/charges', ["Authorization: Basic $auth"], ['amount' => $this->decimal($amount), 'currency' => strtoupper($currency), 'client_reference_id' => $orderId]);
        if (($res['code'] ?? 0) !== 200 || empty($res['data']['charge_id'])) return $this->responseFailure($res, 'charge');
        return $this->success(['transaction_id' => $res['data']['charge_id'], 'status' => $res['data']['status'] ?? 'charged', 'raw' => $res['data']]);
    }
    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        return $this->unsupported('verify');
    }
    public function refund(string $transactionId, ?float $amount = null): array { return parent::refund($transactionId, $amount); }
}

class PHPA_Square extends PHPA_BaseGateway {
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        if ($error = $this->validatePayment($amount, $currency, $orderId)) return $error;
        if ($error = $this->requireKeys(1)) return $error;
        if (empty($options['source_id'])) return $this->failure('missing_payment_source', 'Square source_id is required.');
        $url = $this->isSandbox ? "https://connect.squareupsandbox.com/v2/payments" : "https://connect.squareup.com/v2/payments";
        $res = $this->request('POST', $url, ["Authorization: Bearer {$this->key1}", "Content-Type: application/json", "Square-Version: 2026-05-20"], [
            'source_id' => $options['source_id'],
            'idempotency_key' => $options['idempotency_key'] ?? $this->idempotencyKey('charge', $orderId, [$amount, strtoupper($currency)]),
            'amount_money' => ['amount' => $this->minor($amount, $currency), 'currency' => strtoupper($currency)],
            'reference_id' => $orderId,
            'autocomplete' => $options['autocomplete'] ?? true,
        ]);
        if ($res['code'] !== 200 || empty($res['data']['payment']['id'])) return $this->responseFailure($res, 'charge');
        return $this->success(['transaction_id' => $res['data']['payment']['id'], 'status' => $res['data']['payment']['status'] ?? null, 'raw' => $res['data']['payment']]);
    }
    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        if ($error = $this->requireKeys(1)) return $error;
        $url = $this->isSandbox ? "https://connect.squareupsandbox.com/v2/payments/" : "https://connect.squareup.com/v2/payments/";
        $res = $this->request('GET', $url . rawurlencode($transactionId), ["Authorization: Bearer {$this->key1}", "Square-Version: 2026-05-20"]);
        if ($res['code'] !== 200) return $this->responseFailure($res, 'verify');
        $payment = (array) ($res['data']['payment'] ?? []);
        return ($payment['status'] ?? '') === 'COMPLETED'
            ? $this->success(['transaction_id' => $payment['id'] ?? $transactionId, 'status' => $payment['status'], 'raw' => $payment])
            : $this->failure('payment_not_completed', 'Square payment is not completed.', ['status' => $payment['status'] ?? null, 'raw' => $payment]);
    }
    public function refund(string $transactionId, ?float $amount = null): array {
        if (is_callable($this->customRefundLogic)) return parent::refund($transactionId, $amount);
        if ($fake = $this->maybeFakeRefund($transactionId, $amount)) return $fake;
        if ($error = $this->requireKeys(1)) return $error;
        if ($amount === null || $amount <= 0) return $this->failure('invalid_amount', 'Square refund requires a positive amount.');
        $currency = $this->expectedPayment['currency'] ?? 'USD';
        $url = $this->isSandbox ? "https://connect.squareupsandbox.com/v2/refunds" : "https://connect.squareup.com/v2/refunds";
        $res = $this->request('POST', $url, ["Authorization: Bearer {$this->key1}", "Content-Type: application/json", "Square-Version: 2026-05-20"], [
            'idempotency_key' => $this->idempotencyKey('refund', $transactionId, [$amount]),
            'payment_id' => $transactionId,
            'amount_money' => ['amount' => $this->minor($amount, $currency), 'currency' => $currency],
        ]);
        if ($res['code'] !== 200 || empty($res['data']['refund']['id'])) return $this->responseFailure($res, 'refund');
        return $this->success(['refund_id' => $res['data']['refund']['id'], 'status' => $res['data']['refund']['status'] ?? null, 'raw' => $res['data']['refund']]);
    }
}

class PHPA_Adyen extends PHPA_BaseGateway {
    private function escapeHmacValue(mixed $value): string {
        return str_replace(['\\', ':'], ['\\\\', '\\:'], (string) $value);
    }
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        if ($error = $this->validatePayment($amount, $currency, $orderId)) return $error;
        if ($error = $this->requireKeys(2)) return $error;
        $returnUrl = (string) ($options['return_url'] ?? $options['callback_url'] ?? '');
        if (empty($options['payment_method']) || $returnUrl === '') {
            return $this->failure('missing_payment_data', 'Adyen payment_method and return_url (or callback_url) are required.');
        }
        if (!$this->isSandbox && $this->key4 === '') return $this->failure('configuration_error', 'Adyen live URL prefix (key4) is required.');
        $base = $this->isSandbox
            ? 'https://checkout-test.adyen.com'
            : 'https://' . preg_replace('/[^a-zA-Z0-9-]/', '', $this->key4) . '-checkout-live.adyenpayments.com/checkout';
        $res = $this->request('POST', $base . '/v72/payments', ["X-API-Key: {$this->key1}", "Content-Type: application/json", 'Idempotency-Key: ' . $this->idempotencyKey('charge', $orderId, [$amount, strtoupper($currency)])], [
            'amount' => ['currency' => strtoupper($currency), 'value' => $this->minor($amount, $currency)],
            'reference' => $orderId,
            'merchantAccount' => $this->key2,
            'paymentMethod' => $options['payment_method'],
            'returnUrl' => $returnUrl,
            'shopperReference' => $options['shopper_reference'] ?? null,
        ]);
        if ($res['code'] !== 200) return $this->responseFailure($res, 'charge');
        return $this->success(['transaction_id' => $res['data']['pspReference'] ?? null, 'status' => $res['data']['resultCode'] ?? null, 'action' => $res['data']['action'] ?? null, 'raw' => $res['data']]);
    }
    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        return $this->unsupported('verify');
    }
    public function refund(string $transactionId, ?float $amount = null): array {
        if (is_callable($this->customRefundLogic)) return parent::refund($transactionId, $amount);
        if ($fake = $this->maybeFakeRefund($transactionId, $amount)) return $fake;
        if ($error = $this->requireKeys(2)) return $error;
        if (!$this->isSandbox && $this->key4 === '') return $this->failure('configuration_error', 'Adyen live URL prefix (key4) is required.');
        $base = $this->isSandbox ? 'https://checkout-test.adyen.com' : 'https://' . preg_replace('/[^a-zA-Z0-9-]/', '', $this->key4) . '-checkout-live.adyenpayments.com/checkout';
        $data = ['merchantAccount' => $this->key2, 'reference' => $this->idempotencyKey('refund', $transactionId, [$amount])];
        if ($amount !== null) {
            if ($amount <= 0) return $this->failure('invalid_amount', 'Refund amount must be greater than zero.');
            $currency = $this->expectedPayment['currency'] ?? 'USD';
            $data['amount'] = ['currency' => $currency, 'value' => $this->minor($amount, $currency)];
        }
        $res = $this->request('POST', $base . '/v72/payments/' . rawurlencode($transactionId) . '/refunds', ["X-API-Key: {$this->key1}", "Content-Type: application/json", 'Idempotency-Key: ' . $this->idempotencyKey('refund', $transactionId, [$amount])], $data);
        if ($res['code'] !== 201 || empty($res['data']['pspReference'])) return $this->responseFailure($res, 'refund');
        return $this->success(['refund_id' => $res['data']['pspReference'], 'status' => $res['data']['status'] ?? 'received', 'raw' => $res['data']]);
    }
    public function webhook(string $payload, array $headers = [], array $context = []): array {
        if (is_callable($this->customWebhookLogic)) return parent::webhook($payload, $headers, $context);
        if ($fake = $this->maybeFakeWebhook($payload, $headers, $context)) return $fake;
        $hexKey = (string) ($context['secret'] ?? $this->key3);
        if ($hexKey === '' || !ctype_xdigit($hexKey) || strlen($hexKey) % 2 !== 0) {
            return $this->failure('invalid_webhook', 'Adyen HMAC key is missing or invalid.');
        }
        try {
            $body = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            return $this->failure('invalid_payload', $error->getMessage());
        }
        $events = [];
        foreach ((array) ($body['notificationItems'] ?? []) as $wrapper) {
            $item = (array) ($wrapper['NotificationRequestItem'] ?? []);
            $fields = [
                $item['pspReference'] ?? '',
                $item['originalReference'] ?? '',
                $item['merchantAccountCode'] ?? '',
                $item['merchantReference'] ?? '',
                $item['amount']['value'] ?? '',
                $item['amount']['currency'] ?? '',
                $item['eventCode'] ?? '',
                $item['success'] ?? '',
            ];
            $signing = implode(':', array_map(fn($value) => $this->escapeHmacValue($value), $fields));
            $expected = base64_encode(hash_hmac('sha256', $signing, hex2bin($hexKey), true));
            $provided = (string) ($item['additionalData']['hmacSignature'] ?? '');
            if ($provided === '' || !hash_equals($expected, $provided)) {
                return $this->failure('invalid_signature', 'Adyen webhook HMAC signature is invalid.');
            }
            $events[] = $item;
        }
        if ($events === []) return $this->failure('invalid_payload', 'Adyen notification items are missing.');
        $eventId = ($events[0]['pspReference'] ?? '') . ':' . ($events[0]['eventCode'] ?? '');
        if (!$this->acceptWebhookEvent($eventId)) return $this->success(['duplicate' => true, 'event_id' => $eventId]);
        return $this->success(['event_id' => $eventId, 'event' => $events[0]['eventCode'] ?? null, 'transaction_id' => $events[0]['pspReference'] ?? null, 'data' => $events]);
    }
}

class PHPA_Mollie extends PHPA_BaseGateway {
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        if ($error = $this->validatePayment($amount, $currency, $orderId)) return $error;
        if ($error = $this->requireKeys(1)) return $error;
        $redirectUrl = (string) ($options['redirect_url'] ?? $options['callback_url'] ?? '');
        if ($redirectUrl === '') return $this->failure('missing_redirect_url', 'Mollie redirect_url (or callback_url) is required.');
        $data = ['amount' => ['currency' => strtoupper($currency), 'value' => $this->decimal($amount)], 'description' => $options['description'] ?? $orderId, 'redirectUrl' => $redirectUrl, 'metadata' => ['order_id' => $orderId]];
        if (!empty($options['webhook_url'])) $data['webhookUrl'] = $options['webhook_url'];
        $res = $this->request('POST', 'https://api.mollie.com/v2/payments', ["Authorization: Bearer {$this->key1}", 'Content-Type: application/json', 'Idempotency-Key: ' . ($options['idempotency_key'] ?? $this->idempotencyKey('charge', $orderId, [$amount, strtoupper($currency)]))], $data);
        if ($res['code'] !== 201 || empty($res['data']['id'])) return $this->responseFailure($res, 'charge');
        return $this->success(['transaction_id' => $res['data']['id'], 'checkout_url' => $res['data']['_links']['checkout']['href'] ?? null, 'status' => $res['data']['status'] ?? null, 'raw' => $res['data']]);
    }
    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        if ($error = $this->requireKeys(1)) return $error;
        $res = $this->request('GET', "https://api.mollie.com/v2/payments/" . rawurlencode($transactionId), ["Authorization: Bearer {$this->key1}"]);
        if ($res['code'] !== 200) return $this->responseFailure($res, 'verify');
        $matches = $this->paymentMatches($res['data']['metadata']['order_id'] ?? null, $res['data']['amount']['value'] ?? null, $res['data']['amount']['currency'] ?? null);
        return ($res['data']['status'] ?? '') === 'paid' && $matches
            ? $this->success(['transaction_id' => $res['data']['id'] ?? $transactionId, 'status' => 'paid', 'raw' => $res['data']])
            : $this->failure('payment_not_completed', $matches ? 'Mollie payment is not paid.' : 'Mollie payment does not match the expected payment.', ['status' => $res['data']['status'] ?? null, 'raw' => $res['data']]);
    }
    public function refund(string $transactionId, ?float $amount = null): array {
        if (is_callable($this->customRefundLogic)) return parent::refund($transactionId, $amount);
        if ($fake = $this->maybeFakeRefund($transactionId, $amount)) return $fake;
        if ($error = $this->requireKeys(1)) return $error;
        $data = new \stdClass();
        if ($amount !== null) {
            if ($amount <= 0) return $this->failure('invalid_amount', 'Refund amount must be greater than zero.');
            $data = ['amount' => ['currency' => $this->expectedPayment['currency'] ?? 'EUR', 'value' => $this->decimal($amount)]];
        }
        $res = $this->request('POST', 'https://api.mollie.com/v2/payments/' . rawurlencode($transactionId) . '/refunds', ["Authorization: Bearer {$this->key1}", 'Content-Type: application/json', 'Idempotency-Key: ' . $this->idempotencyKey('refund', $transactionId, [$amount])], $data);
        if ($res['code'] !== 201 || empty($res['data']['id'])) return $this->responseFailure($res, 'refund');
        return $this->success(['refund_id' => $res['data']['id'], 'status' => $res['data']['status'] ?? null, 'raw' => $res['data']]);
    }
    public function webhook(string $payload, array $headers = [], array $context = []): array {
        if (is_callable($this->customWebhookLogic)) return parent::webhook($payload, $headers, $context);
        if ($fake = $this->maybeFakeWebhook($payload, $headers, $context)) return $fake;
        $form = array();
        if (preg_match('/^\s*[\{\[]/', $payload)) {
            $decoded = json_decode($payload, true);
            if (is_array($decoded)) $form = $decoded;
        }
        if ($form === array()) {
            parse_str($payload, $form);
        }
        $id = (string) ($context['id'] ?? $form['id'] ?? '');
        if ($id === '') return $this->failure('invalid_payload', 'Mollie payment ID is missing.');
        return $this->verify($id);
    }
}

class PHPA_Paystack extends PHPA_BaseGateway {
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        if ($error = $this->validatePayment($amount, $currency, $orderId)) return $error;
        if ($error = $this->requireKeys(1)) return $error;
        $email = trim((string) ($options['email'] ?? 'customer@example.com'));
        $data = [
            'email' => $email,
            'amount' => $this->minor($amount, $currency),
            'currency' => strtoupper($currency),
            'reference' => $orderId,
        ];
        if (!empty($options['callback_url'])) $data['callback_url'] = $options['callback_url'];
        $res = $this->request('POST', 'https://api.paystack.co/transaction/initialize', [
            "Authorization: Bearer {$this->key1}",
            'Content-Type: application/json',
        ], $data);
        if (($res['code'] ?? 0) !== 200 || empty($res['data']['status']) || empty($res['data']['data']['reference'])) {
            return $this->responseFailure($res, 'charge');
        }
        return $this->success([
            'transaction_id' => $res['data']['data']['reference'],
            'access_code' => $res['data']['data']['access_code'] ?? null,
            'checkout_url' => $res['data']['data']['authorization_url'] ?? null,
            'status' => 'pending',
            'raw' => $res['data']['data'],
        ]);
    }
    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        if ($error = $this->requireKeys(1)) return $error;
        $res = $this->request('GET', 'https://api.paystack.co/transaction/verify/' . rawurlencode($transactionId), ["Authorization: Bearer {$this->key1}"]);
        if (($res['code'] ?? 0) !== 200 || empty($res['data']['status'])) return $this->responseFailure($res, 'verify');
        $d = (array) ($res['data']['data'] ?? array());
        $currency = strtoupper((string) ($d['currency'] ?? 'NGN'));
        $minorPaid = isset($d['amount']) ? (float) $d['amount'] / 100 : null;
        $matches = $this->paymentMatches($d['reference'] ?? null, $minorPaid, $currency);
        return ($d['status'] ?? '') === 'success' && $matches
            ? $this->success(['transaction_id' => $d['reference'] ?? $transactionId, 'status' => 'success', 'raw' => $d])
            : $this->failure('payment_not_completed', $matches ? 'Paystack transaction is not successful.' : 'Paystack payment mismatch.', ['status' => $d['status'] ?? null, 'raw' => $d]);
    }
    public function refund(string $transactionId, ?float $amount = null): array {
        if (is_callable($this->customRefundLogic)) return parent::refund($transactionId, $amount);
        if ($fake = $this->maybeFakeRefund($transactionId, $amount)) return $fake;
        if ($error = $this->requireKeys(1)) return $error;
        $data = ['transaction' => $transactionId];
        if ($amount !== null) {
            if ($amount <= 0) return $this->failure('invalid_amount', 'Refund amount must be greater than zero.');
            $data['amount'] = $this->minor($amount, $this->expectedPayment['currency'] ?? 'NGN');
        }
        $res = $this->request('POST', 'https://api.paystack.co/refund', ["Authorization: Bearer {$this->key1}", 'Content-Type: application/json'], $data);
        if (!in_array($res['code'] ?? 0, [200, 201], true) || empty($res['data']['status'])) return $this->responseFailure($res, 'refund');
        return $this->success(['refund_id' => $res['data']['data']['id'] ?? $transactionId, 'status' => $res['data']['data']['status'] ?? 'pending', 'raw' => $res['data']]);
    }
    public function webhook(string $payload, array $headers = [], array $context = []): array {
        if (is_callable($this->customWebhookLogic)) return parent::webhook($payload, $headers, $context);
        if ($fake = $this->maybeFakeWebhook($payload, $headers, $context)) return $fake;
        $secret = $context['secret'] ?? ($this->key3 !== '' ? $this->key3 : $this->key1);
        $sig = $this->header($headers, 'X-Paystack-Signature');
        if ($secret === '' || $sig === null) return $this->failure('invalid_webhook', 'Paystack webhook secret or signature is missing.');
        if (!hash_equals(hash_hmac('sha512', $payload, $secret), strtolower($sig))) return $this->failure('invalid_signature', 'Paystack webhook signature is invalid.');
        try { $event = json_decode($payload, true, 512, JSON_THROW_ON_ERROR); }
        catch (\JsonException $e) { return $this->failure('invalid_payload', $e->getMessage()); }
        $eventId = (string) (($event['data']['id'] ?? '') . ':' . ($event['event'] ?? ''));
        if (!$this->acceptWebhookEvent($eventId)) return $this->success(['duplicate' => true, 'event_id' => $eventId]);
        return $this->success(['event_id' => $eventId, 'event' => $event['event'] ?? null, 'transaction_id' => $event['data']['reference'] ?? null, 'data' => $event['data'] ?? null]);
    }
}

class PHPA_Flutterwave extends PHPA_BaseGateway {
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        if ($error = $this->validatePayment($amount, $currency, $orderId)) return $error;
        if ($error = $this->requireKeys(1)) return $error;
        $res = $this->request('POST', 'https://api.flutterwave.com/v3/payments', ["Authorization: Bearer {$this->key1}", 'Content-Type: application/json'], [
            'tx_ref' => $orderId,
            'amount' => $this->decimal($amount),
            'currency' => strtoupper($currency),
            'redirect_url' => $options['callback_url'] ?? $options['redirect_url'] ?? '',
            'customer' => [
                'email' => $options['email'] ?? 'customer@example.com',
                'name' => $options['name'] ?? 'Customer',
            ],
        ]);
        if (($res['code'] ?? 0) !== 200 || ($res['data']['status'] ?? '') !== 'success') return $this->responseFailure($res, 'charge');
        return $this->success([
            'transaction_id' => $orderId,
            'checkout_url' => $res['data']['data']['link'] ?? null,
            'status' => 'pending',
            'raw' => $res['data'],
        ]);
    }
    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        if ($error = $this->requireKeys(1)) return $error;
        $res = $this->request('GET', 'https://api.flutterwave.com/v3/transactions/' . rawurlencode($transactionId) . '/verify', ["Authorization: Bearer {$this->key1}"]);
        if (($res['code'] ?? 0) !== 200 || ($res['data']['status'] ?? '') !== 'success') return $this->responseFailure($res, 'verify');
        $d = (array) ($res['data']['data'] ?? array());
        $matches = $this->paymentMatches($d['tx_ref'] ?? null, $d['amount'] ?? null, $d['currency'] ?? null);
        return ($d['status'] ?? '') === 'successful' && $matches
            ? $this->success(['transaction_id' => (string) ($d['id'] ?? $transactionId), 'status' => 'successful', 'raw' => $d])
            : $this->failure('payment_not_completed', $matches ? 'Flutterwave payment is not successful.' : 'Flutterwave payment mismatch.', ['status' => $d['status'] ?? null, 'raw' => $d]);
    }
    public function refund(string $transactionId, ?float $amount = null): array {
        if (is_callable($this->customRefundLogic)) return parent::refund($transactionId, $amount);
        if ($fake = $this->maybeFakeRefund($transactionId, $amount)) return $fake;
        if ($error = $this->requireKeys(1)) return $error;
        $data = $amount !== null ? ['amount' => $this->decimal($amount)] : new \stdClass();
        $res = $this->request('POST', 'https://api.flutterwave.com/v3/transactions/' . rawurlencode($transactionId) . '/refund', ["Authorization: Bearer {$this->key1}", 'Content-Type: application/json'], $data);
        if (($res['code'] ?? 0) !== 200 || ($res['data']['status'] ?? '') !== 'success') return $this->responseFailure($res, 'refund');
        return $this->success(['refund_id' => $res['data']['data']['id'] ?? null, 'status' => $res['data']['data']['status'] ?? 'completed', 'raw' => $res['data']]);
    }
    public function webhook(string $payload, array $headers = [], array $context = []): array {
        if (is_callable($this->customWebhookLogic)) return parent::webhook($payload, $headers, $context);
        if ($fake = $this->maybeFakeWebhook($payload, $headers, $context)) return $fake;
        $secret = $context['secret'] ?? ($this->key2 !== '' ? $this->key2 : $this->key3);
        $sig = $this->header($headers, 'Verif-Hash');
        if ($secret === '' || $sig === null || !hash_equals($secret, $sig)) return $this->failure('invalid_signature', 'Flutterwave webhook verification hash is missing or invalid.');
        try { $event = json_decode($payload, true, 512, JSON_THROW_ON_ERROR); }
        catch (\JsonException $e) { return $this->failure('invalid_payload', $e->getMessage()); }
        $eventId = (string) (($event['data']['id'] ?? '') . ':' . ($event['event'] ?? ''));
        if (!$this->acceptWebhookEvent($eventId)) return $this->success(['duplicate' => true, 'event_id' => $eventId]);
        return $this->success(['event_id' => $eventId, 'event' => $event['event'] ?? null, 'transaction_id' => $event['data']['tx_ref'] ?? null, 'data' => $event['data'] ?? null]);
    }
}

class PHPA_Paddle extends PHPA_BaseGateway {
    private function baseUrl(): string {
        return $this->isSandbox ? 'https://sandbox-api.paddle.com' : 'https://api.paddle.com';
    }
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        if ($error = $this->validatePayment($amount, $currency, $orderId)) return $error;
        if ($error = $this->requireKeys(1)) return $error;
        $items = $options['items'] ?? [['quantity' => (int) ($options['quantity'] ?? 1), 'price' => [
            'description' => $options['description'] ?? ('Order ' . $orderId),
            'name' => $options['item_name'] ?? ('Order ' . $orderId),
            'unit_price' => ['amount' => (string) $this->minor($amount, $currency), 'currency_code' => strtoupper($currency)],
            'product' => ['name' => $options['product_name'] ?? ('Order ' . $orderId), 'tax_category' => $options['tax_category'] ?? 'standard'],
        ]]];
        $res = $this->request('POST', $this->baseUrl() . '/transactions', ["Authorization: Bearer {$this->key1}", 'Content-Type: application/json'], [
            'items' => $items,
            'currency_code' => strtoupper($currency),
            'custom_data' => ['order_id' => $orderId],
        ]);
        if (!in_array($res['code'] ?? 0, [200, 201], true) || empty($res['data']['data']['id'])) return $this->responseFailure($res, 'charge');
        $d = $res['data']['data'];
        return $this->success([
            'transaction_id' => $d['id'],
            'checkout_url' => $d['checkout']['url'] ?? null,
            'status' => $d['status'] ?? null,
            'raw' => $d,
        ]);
    }
    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        if ($error = $this->requireKeys(1)) return $error;
        $res = $this->request('GET', $this->baseUrl() . '/transactions/' . rawurlencode($transactionId), ["Authorization: Bearer {$this->key1}"]);
        if (($res['code'] ?? 0) !== 200 || empty($res['data']['data']['id'])) return $this->responseFailure($res, 'verify');
        $d = (array) $res['data']['data'];
        $status = strtolower((string) ($d['status'] ?? ''));
        return in_array($status, ['completed', 'paid', 'billed'], true)
            ? $this->success(['transaction_id' => $d['id'], 'status' => $status, 'raw' => $d])
            : $this->failure('payment_not_completed', 'Paddle transaction is not completed.', ['status' => $status, 'raw' => $d]);
    }
    public function refund(string $transactionId, ?float $amount = null): array {
        if (is_callable($this->customRefundLogic)) return parent::refund($transactionId, $amount);
        if ($fake = $this->maybeFakeRefund($transactionId, $amount)) return $fake;
        if ($error = $this->requireKeys(1)) return $error;
        $data = [
            'action' => 'refund',
            'transaction_id' => $transactionId,
            'reason' => 'Customer refund',
            'type' => $amount === null ? 'full' : 'partial',
        ];
        $res = $this->request('POST', $this->baseUrl() . '/adjustments', ["Authorization: Bearer {$this->key1}", 'Content-Type: application/json'], $data);
        if (!in_array($res['code'] ?? 0, [200, 201], true) || empty($res['data']['data']['id'])) return $this->responseFailure($res, 'refund');
        return $this->success(['refund_id' => $res['data']['data']['id'], 'status' => $res['data']['data']['status'] ?? 'pending', 'raw' => $res['data']['data']]);
    }
    public function webhook(string $payload, array $headers = [], array $context = []): array {
        if (is_callable($this->customWebhookLogic)) return parent::webhook($payload, $headers, $context);
        if ($fake = $this->maybeFakeWebhook($payload, $headers, $context)) return $fake;
        $secret = $context['secret'] ?? ($this->key2 !== '' ? $this->key2 : $this->key3);
        $sigHdr = $this->header($headers, 'Paddle-Signature');
        if ($secret === '' || $sigHdr === null) return $this->failure('invalid_webhook', 'Paddle webhook secret or signature is missing.');
        $parts = array();
        foreach (explode(';', $sigHdr) as $segment) {
            [$k, $v] = array_pad(explode('=', trim($segment), 2), 2, null);
            if ($k !== null && $v !== null) $parts[$k] = $v;
        }
        $ts = (int) ($parts['ts'] ?? 0);
        if ($ts <= 0 || abs(time() - $ts) > $this->webhookTolerance) return $this->failure('expired_webhook', 'Paddle webhook timestamp expired.');
        $expected = hash_hmac('sha256', $ts . ':' . $payload, $secret);
        if (empty($parts['h1']) || !hash_equals($expected, $parts['h1'])) return $this->failure('invalid_signature', 'Paddle webhook signature invalid.');
        try { $event = json_decode($payload, true, 512, JSON_THROW_ON_ERROR); }
        catch (\JsonException $e) { return $this->failure('invalid_payload', $e->getMessage()); }
        $eventId = (string) ($event['event_id'] ?? '');
        if (!$this->acceptWebhookEvent($eventId)) return $this->success(['duplicate' => true, 'event_id' => $eventId]);
        return $this->success(['event_id' => $eventId, 'event' => $event['event_type'] ?? null, 'data' => $event['data'] ?? null]);
    }
}

class PHPA_Lemonsqueezy extends PHPA_BaseGateway {
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        if ($error = $this->validatePayment($amount, $currency, $orderId)) return $error;
        if ($error = $this->requireKeys(2)) return $error;
        $variantId = (string) ($options['variant_id'] ?? '');
        if ($variantId === '') return $this->failure('missing_variant_id', 'Lemon Squeezy variant_id option is required.');
        $res = $this->request('POST', 'https://api.lemonsqueezy.com/v1/checkouts', [
            "Authorization: Bearer {$this->key1}",
            'Accept: application/vnd.api+json',
            'Content-Type: application/vnd.api+json',
        ], [
            'data' => [
                'type' => 'checkouts',
                'attributes' => ['custom_price' => $this->minor($amount, $currency), 'checkout_data' => ['custom' => ['order_id' => $orderId]]],
                'relationships' => [
                    'store' => ['data' => ['type' => 'stores', 'id' => (string) $this->key2]],
                    'variant' => ['data' => ['type' => 'variants', 'id' => $variantId]],
                ],
            ],
        ]);
        $d = $res['data']['data'] ?? null;
        if (!in_array($res['code'] ?? 0, [200, 201], true) || empty($d['id'])) return $this->responseFailure($res, 'charge');
        return $this->success(['transaction_id' => $d['id'], 'checkout_url' => $d['attributes']['url'] ?? null, 'status' => 'created', 'raw' => $d]);
    }
    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        if ($error = $this->requireKeys(1)) return $error;
        $res = $this->request('GET', 'https://api.lemonsqueezy.com/v1/orders/' . rawurlencode($transactionId), ["Authorization: Bearer {$this->key1}", 'Accept: application/vnd.api+json']);
        if (($res['code'] ?? 0) !== 200 || empty($res['data']['data'])) return $this->responseFailure($res, 'verify');
        $attrs = (array) ($res['data']['data']['attributes'] ?? array());
        return ($attrs['status'] ?? '') === 'paid'
            ? $this->success(['transaction_id' => $res['data']['data']['id'] ?? $transactionId, 'status' => 'paid', 'raw' => $res['data']['data']])
            : $this->failure('payment_not_completed', 'Lemon Squeezy order is not paid.', ['status' => $attrs['status'] ?? null, 'raw' => $res['data']['data']]);
    }
    public function webhook(string $payload, array $headers = [], array $context = []): array {
        if (is_callable($this->customWebhookLogic)) return parent::webhook($payload, $headers, $context);
        if ($fake = $this->maybeFakeWebhook($payload, $headers, $context)) return $fake;
        $secret = $context['secret'] ?? $this->key3;
        $sig = $this->header($headers, 'X-Signature');
        if ($secret === '' || $sig === null || !hash_equals(hash_hmac('sha256', $payload, $secret), $sig)) return $this->failure('invalid_signature', 'Lemon Squeezy webhook signature invalid.');
        try { $event = json_decode($payload, true, 512, JSON_THROW_ON_ERROR); }
        catch (\JsonException $e) { return $this->failure('invalid_payload', $e->getMessage()); }
        $eventId = (string) (($event['data']['id'] ?? '') . ':' . ($event['meta']['event_name'] ?? ''));
        if (!$this->acceptWebhookEvent($eventId)) return $this->success(['duplicate' => true, 'event_id' => $eventId]);
        return $this->success(['event_id' => $eventId, 'event' => $event['meta']['event_name'] ?? null, 'data' => $event['data'] ?? null]);
    }
}

// ==========================================
// 🪙 Top 10 Crypto Gateways
// ==========================================
class PHPA_Coinbase extends PHPA_BaseGateway {
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        if ($error = $this->validatePayment($amount, $currency, $orderId)) return $error;
        if ($error = $this->requireKeys(1)) return $error;
        $res = $this->request('POST', 'https://api.commerce.coinbase.com/charges', ["X-CC-Api-Key: {$this->key1}", "X-CC-Version: 2018-03-22"], ['name' => $options['description'] ?? ('Order ' . $orderId), 'description' => $options['description'] ?? 'Payment for order', 'pricing_type' => 'fixed_price', 'local_price' => ['amount' => $this->decimal($amount), 'currency' => strtoupper($currency)]]);
        if (($res['code'] ?? 0) !== 201 || empty($res['data']['data']['id'])) return $this->responseFailure($res, 'charge');
        return $this->success(['transaction_id' => $res['data']['data']['id'], 'checkout_url' => $res['data']['data']['hosted_url'] ?? null, 'status' => 'created', 'raw' => $res['data']['data']]);
    }
    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        if ($error = $this->requireKeys(1)) return $error;
        $res = $this->request('GET', "https://api.commerce.coinbase.com/charges/" . rawurlencode($transactionId), ["X-CC-Api-Key: {$this->key1}", "X-CC-Version: 2018-03-22"]);
        if ($res['code'] !== 200) return $this->responseFailure($res, 'verify');
        $timeline = $res['data']['data']['timeline'] ?? [];
        $status = end($timeline)['status'] ?? '';
        return $status === 'COMPLETED'
            ? $this->success(['transaction_id' => $res['data']['data']['id'] ?? $transactionId, 'status' => $status, 'raw' => $res['data']['data'] ?? $res['data']])
            : $this->failure('payment_not_completed', 'Coinbase charge is not completed.', ['status' => $status, 'raw' => $res['data']]);
    }
    public function webhook(string $payload, array $headers = [], array $context = []): array {
        if (is_callable($this->customWebhookLogic)) return parent::webhook($payload, $headers, $context);
        if ($fake = $this->maybeFakeWebhook($payload, $headers, $context)) return $fake;
        $secret = $context['secret'] ?? $this->key3;
        $signature = $this->header($headers, 'X-CC-Webhook-Signature');
        if ($secret === '' || $signature === null) return $this->failure('invalid_webhook', 'Coinbase webhook secret or signature is missing.');
        if (!hash_equals(hash_hmac('sha256', $payload, $secret), $signature)) return $this->failure('invalid_signature', 'Coinbase webhook signature is invalid.');
        try {
            $event = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            return $this->failure('invalid_payload', $error->getMessage());
        }
        $eventId = $event['event']['id'] ?? null;
        if (!$this->acceptWebhookEvent($eventId)) return $this->success(['duplicate' => true, 'event_id' => $eventId]);
        return $this->success(['event_id' => $eventId, 'event' => $event['event']['type'] ?? null, 'data' => $event['event']['data'] ?? null]);
    }
    public function refund(string $transactionId, ?float $amount = null): array { return parent::refund($transactionId, $amount); }
}

class PHPA_Binance extends PHPA_BaseGateway {
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        if ($error = $this->validatePayment($amount, $currency, $orderId)) return $error;
        if ($error = $this->requireKeys(2)) return $error;
        $nonce = bin2hex(random_bytes(16));
        $timestamp = round(microtime(true) * 1000);
        $payload = json_encode(['env' => ['terminalType' => 'WEB'], 'merchantTradeNo' => $orderId, 'orderAmount' => $amount, 'currency' => strtoupper($currency), 'goods' => ['goodsType' => '02', 'goodsCategory' => 'Z000', 'referenceGoodsId' => $orderId, 'goodsName' => $options['description'] ?? 'Order']]);
        $signature = strtoupper(hash_hmac('sha512', "$timestamp\n$nonce\n$payload\n", $this->key2));
        $res = $this->request('POST', 'https://bpay.binanceapi.com/binancepay/openapi/v2/order', ["Content-Type: application/json", "BinancePay-Timestamp: $timestamp", "BinancePay-Nonce: $nonce", "BinancePay-Certificate-SN: {$this->key1}", "BinancePay-Signature: $signature"], $payload);
        if (($res['data']['status'] ?? '') !== 'SUCCESS') return $this->responseFailure($res, 'charge');
        return $this->success(['transaction_id' => $res['data']['data']['prepayId'] ?? null, 'checkout_url' => $res['data']['data']['checkoutUrl'] ?? null, 'status' => 'created', 'raw' => $res['data']['data'] ?? $res['data']]);
    }
    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        if ($error = $this->requireKeys(2)) return $error;
        $nonce = bin2hex(random_bytes(16));
        $timestamp = (string) round(microtime(true) * 1000);
        $payload = json_encode(['merchantTradeNo' => $transactionId], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $signature = strtoupper(hash_hmac('sha512', "$timestamp\n$nonce\n$payload\n", $this->key2));
        $res = $this->request('POST', 'https://bpay.binanceapi.com/binancepay/openapi/v2/order/query', ["Content-Type: application/json", "BinancePay-Timestamp: $timestamp", "BinancePay-Nonce: $nonce", "BinancePay-Certificate-SN: {$this->key1}", "BinancePay-Signature: $signature"], $payload);
        if ($res['code'] !== 200 || ($res['data']['status'] ?? '') !== 'SUCCESS') return $this->responseFailure($res, 'verify');
        $status = strtoupper((string) ($res['data']['data']['status'] ?? ''));
        return $status === 'PAID'
            ? $this->success(['transaction_id' => $res['data']['data']['prepayId'] ?? $transactionId, 'status' => $status, 'raw' => $res['data']['data']])
            : $this->failure('payment_not_completed', 'Binance Pay order is not paid.', ['status' => $status, 'raw' => $res['data']['data'] ?? null]);
    }
    public function refund(string $transactionId, ?float $amount = null): array { return parent::refund($transactionId, $amount); }
}

class PHPA_Coinpayments extends PHPA_BaseGateway {
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        if ($error = $this->validatePayment($amount, $currency, $orderId)) return $error;
        if ($error = $this->requireKeys(2)) return $error;
        $req = ['version' => 1, 'cmd' => 'create_transaction', 'amount' => $amount, 'currency1' => strtoupper($currency), 'currency2' => $options['crypto'] ?? 'BTC', 'buyer_email' => $options['email'] ?? 'customer@example.com', 'key' => $this->key1, 'format' => 'json'];
        $post_data = http_build_query($req, '', '&');
        $hmac = hash_hmac('sha512', $post_data, $this->key2);
        $res = $this->request('POST', 'https://www.coinpayments.net/api.php', ["HMAC: $hmac", "Content-Type: application/x-www-form-urlencoded"], $post_data);
        if (($res['data']['error'] ?? '') !== 'ok') return $this->responseFailure($res, 'charge');
        return $this->success(['transaction_id' => $res['data']['result']['txn_id'] ?? null, 'checkout_url' => $res['data']['result']['checkout_url'] ?? null, 'status' => 'created', 'raw' => $res['data']['result'] ?? $res['data']]);
    }
    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        if ($error = $this->requireKeys(2)) return $error;
        $request = ['version' => 1, 'cmd' => 'get_tx_info', 'txid' => $transactionId, 'key' => $this->key1, 'format' => 'json'];
        $payload = http_build_query($request, '', '&');
        $res = $this->request('POST', 'https://www.coinpayments.net/api.php', ['HMAC: ' . hash_hmac('sha512', $payload, $this->key2), 'Content-Type: application/x-www-form-urlencoded'], $payload);
        if ($res['code'] !== 200 || ($res['data']['error'] ?? '') !== 'ok') return $this->responseFailure($res, 'verify');
        $status = (int) ($res['data']['result']['status'] ?? -1);
        return ($status >= 100 || $status === 2)
            ? $this->success(['transaction_id' => $transactionId, 'status' => $status, 'raw' => $res['data']['result']])
            : $this->failure('payment_not_completed', 'CoinPayments transaction is not complete.', ['status' => $status, 'raw' => $res['data']['result'] ?? null]);
    }
    public function refund(string $transactionId, ?float $amount = null): array { return parent::refund($transactionId, $amount); }
}

class PHPA_Bitpay extends PHPA_BaseGateway {
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        if ($error = $this->validatePayment($amount, $currency, $orderId)) return $error;
        if ($error = $this->requireKeys(1)) return $error;
        $url = $this->isSandbox ? "https://test.bitpay.com/invoices" : "https://bitpay.com/invoices";
        $res = $this->request('POST', $url, ["X-Accept-Version: 2.0.0", "Content-Type: application/json"], ['price' => $amount, 'currency' => strtoupper($currency), 'orderId' => $orderId, 'token' => $this->key1]);
        if (empty($res['data']['data']['id'])) return $this->responseFailure($res, 'charge');
        return $this->success(['transaction_id' => $res['data']['data']['id'], 'checkout_url' => $res['data']['data']['url'] ?? null, 'status' => $res['data']['data']['status'] ?? 'new', 'raw' => $res['data']['data']]);
    }
    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        if ($error = $this->requireKeys(1)) return $error;
        $base = $this->isSandbox ? 'https://test.bitpay.com' : 'https://bitpay.com';
        $res = $this->request('GET', $base . '/invoices/' . rawurlencode($transactionId) . '?' . http_build_query(['token' => $this->key1]), ['X-Accept-Version: 2.0.0']);
        if ($res['code'] !== 200) return $this->responseFailure($res, 'verify');
        $invoice = (array) ($res['data']['data'] ?? []);
        $status = strtolower((string) ($invoice['status'] ?? ''));
        return in_array($status, ['confirmed', 'complete'], true)
            ? $this->success(['transaction_id' => $invoice['id'] ?? $transactionId, 'status' => $status, 'raw' => $invoice])
            : $this->failure('payment_not_confirmed', 'BitPay invoice is not confirmed.', ['status' => $status, 'raw' => $invoice]);
    }
    public function refund(string $transactionId, ?float $amount = null): array { return parent::refund($transactionId, $amount); }
}

class PHPA_Nowpayments extends PHPA_BaseGateway {
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        if ($error = $this->validatePayment($amount, $currency, $orderId)) return $error;
        if ($error = $this->requireKeys(1)) return $error;
        $res = $this->request('POST', 'https://api.nowpayments.io/v1/invoice', ["x-api-key: {$this->key1}", "Content-Type: application/json"], ['price_amount' => $amount, 'price_currency' => strtolower($currency), 'order_id' => $orderId]);
        if (empty($res['data']['id'])) return $this->responseFailure($res, 'charge');
        return $this->success(['transaction_id' => $res['data']['id'], 'checkout_url' => $res['data']['invoice_url'] ?? null, 'status' => 'created', 'raw' => $res['data']]);
    }
    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        if ($error = $this->requireKeys(1)) return $error;
        $res = $this->request('GET', 'https://api.nowpayments.io/v1/payment/' . rawurlencode($transactionId), ["x-api-key: {$this->key1}"]);
        if ($res['code'] !== 200) return $this->responseFailure($res, 'verify');
        $status = strtolower((string) ($res['data']['payment_status'] ?? ''));
        return in_array($status, ['finished', 'confirmed'], true)
            ? $this->success(['transaction_id' => $res['data']['payment_id'] ?? $transactionId, 'status' => $status, 'raw' => $res['data']])
            : $this->failure('payment_not_completed', 'NOWPayments payment is not completed.', ['status' => $status, 'raw' => $res['data']]);
    }
    public function webhook(string $payload, array $headers = [], array $context = []): array {
        if (is_callable($this->customWebhookLogic)) return parent::webhook($payload, $headers, $context);
        if ($fake = $this->maybeFakeWebhook($payload, $headers, $context)) return $fake;
        $secret = $context['secret'] ?? $this->key2;
        $signature = $this->header($headers, 'X-Nowpayments-Sig');
        if ($secret === '' || $signature === null) return $this->failure('invalid_webhook', 'NOWPayments IPN secret or signature is missing.');
        try {
            $data = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            ksort($data);
            $canonical = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            return $this->failure('invalid_payload', $error->getMessage());
        }
        if (!hash_equals(hash_hmac('sha512', $canonical, $secret), strtolower($signature))) return $this->failure('invalid_signature', 'NOWPayments IPN signature is invalid.');
        $eventId = ($data['payment_id'] ?? '') . ':' . ($data['payment_status'] ?? '');
        if (!$this->acceptWebhookEvent($eventId)) return $this->success(['duplicate' => true, 'event_id' => $eventId]);
        return $this->success(['event_id' => $eventId, 'event' => 'payment.' . strtolower((string) ($data['payment_status'] ?? 'unknown')), 'transaction_id' => $data['payment_id'] ?? null, 'data' => $data]);
    }
    public function refund(string $transactionId, ?float $amount = null): array { return parent::refund($transactionId, $amount); }
}

class PHPA_Cryptocom extends PHPA_BaseGateway {
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        if ($error = $this->validatePayment($amount, $currency, $orderId)) return $error;
        if ($error = $this->requireKeys(1)) return $error;
        $res = $this->request('POST', 'https://pay.crypto.com/api/payments', ["Authorization: Bearer {$this->key1}"], ['amount' => $this->minor($amount, $currency), 'currency' => strtoupper($currency), 'description' => $options['description'] ?? $orderId]);
        if (empty($res['data']['id'])) return $this->responseFailure($res, 'charge');
        return $this->success(['transaction_id' => $res['data']['id'], 'checkout_url' => $res['data']['payment_url'] ?? null, 'status' => $res['data']['status'] ?? 'pending', 'raw' => $res['data']]);
    }
    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        return $this->unsupported('verify');
    }
    public function refund(string $transactionId, ?float $amount = null): array { return parent::refund($transactionId, $amount); }
}

class PHPA_Coingate extends PHPA_BaseGateway {
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        if ($error = $this->validatePayment($amount, $currency, $orderId)) return $error;
        if ($error = $this->requireKeys(1)) return $error;
        $url = $this->isSandbox ? "https://api-sandbox.coingate.com/v2/orders" : "https://api.coingate.com/v2/orders";
        $res = $this->request('POST', $url, ["Authorization: Token {$this->key1}"], ['order_id' => $orderId, 'price_amount' => $amount, 'price_currency' => strtoupper($currency), 'receive_currency' => $options['receive_currency'] ?? strtoupper($currency)]);
        if (empty($res['data']['id'])) return $this->responseFailure($res, 'charge');
        return $this->success(['transaction_id' => $res['data']['id'], 'checkout_url' => $res['data']['payment_url'] ?? null, 'status' => $res['data']['status'] ?? 'new', 'raw' => $res['data']]);
    }
    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        if ($error = $this->requireKeys(1)) return $error;
        $url = $this->isSandbox ? "https://api-sandbox.coingate.com/v2/orders/" : "https://api.coingate.com/v2/orders/";
        $res = $this->request('GET', $url . rawurlencode($transactionId), ["Authorization: Token {$this->key1}"]);
        if ($res['code'] !== 200) return $this->responseFailure($res, 'verify');
        $status = strtolower((string) ($res['data']['status'] ?? ''));
        return $status === 'paid'
            ? $this->success(['transaction_id' => $res['data']['id'] ?? $transactionId, 'status' => $status, 'raw' => $res['data']])
            : $this->failure('payment_not_completed', 'CoinGate order is not paid.', ['status' => $status, 'raw' => $res['data']]);
    }
    public function refund(string $transactionId, ?float $amount = null): array { return parent::refund($transactionId, $amount); }
}

class PHPA_Trustwallet extends PHPA_BaseGateway {
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        return $this->unsupported('charge');
    }
    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        return $this->unsupported('verify');
    }
    public function refund(string $transactionId, ?float $amount = null): array { return parent::refund($transactionId, $amount); }
}

class PHPA_Btcpay extends PHPA_BaseGateway {
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        if ($error = $this->validatePayment($amount, $currency, $orderId)) return $error;
        if ($error = $this->requireKeys(3)) return $error;
        $res = $this->request('POST', rtrim($this->key2, '/')."/api/v1/stores/{$this->key3}/invoices", ["Authorization: token {$this->key1}"], ['amount' => $amount, 'currency' => strtoupper($currency), 'metadata' => ['orderId' => $orderId]]);
        if (empty($res['data']['id'])) return $this->responseFailure($res, 'charge');
        return $this->success(['transaction_id' => $res['data']['id'], 'checkout_url' => $res['data']['checkoutLink'] ?? null, 'status' => $res['data']['status'] ?? 'New', 'raw' => $res['data']]);
    }
    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        if ($error = $this->requireKeys(3)) return $error;
        $url = rtrim($this->key2, '/') . "/api/v1/stores/" . rawurlencode($this->key3) . "/invoices/" . rawurlencode($transactionId);
        $res = $this->request('GET', $url, ["Authorization: token {$this->key1}"]);
        if ($res['code'] !== 200) return $this->responseFailure($res, 'verify');
        $status = strtolower((string) ($res['data']['status'] ?? ''));
        $additional = strtolower((string) ($res['data']['additionalStatus'] ?? 'none'));
        return $status === 'settled' && in_array($additional, ['none', 'paidover'], true)
            ? $this->success(['transaction_id' => $res['data']['id'] ?? $transactionId, 'status' => $status, 'raw' => $res['data']])
            : $this->failure('payment_not_settled', 'BTCPay invoice is not safely settled.', ['status' => $status, 'additional_status' => $additional, 'raw' => $res['data']]);
    }
    public function refund(string $transactionId, ?float $amount = null): array {
        if (is_callable($this->customRefundLogic)) return parent::refund($transactionId, $amount);
        if ($fake = $this->maybeFakeRefund($transactionId, $amount)) return $fake;
        if ($error = $this->requireKeys(3)) return $error;
        $url = rtrim($this->key2, '/') . "/api/v1/stores/" . rawurlencode($this->key3) . "/invoices/" . rawurlencode($transactionId) . '/refund';
        $data = ['refundVariant' => $amount === null ? 'CurrentRate' : 'Fiat'];
        if ($amount !== null) {
            if ($amount <= 0) return $this->failure('invalid_amount', 'Refund amount must be greater than zero.');
            $data['amount'] = $this->decimal($amount);
            $data['currency'] = $this->expectedPayment['currency'] ?? 'USD';
        }
        $res = $this->request('POST', $url, ["Authorization: token {$this->key1}", 'Content-Type: application/json'], $data);
        if (!in_array($res['code'], [200, 201], true)) return $this->responseFailure($res, 'refund');
        return $this->success(['refund_id' => $res['data']['id'] ?? null, 'checkout_url' => $res['data']['viewLink'] ?? null, 'raw' => $res['data']]);
    }
    public function webhook(string $payload, array $headers = [], array $context = []): array {
        if (is_callable($this->customWebhookLogic)) return parent::webhook($payload, $headers, $context);
        if ($fake = $this->maybeFakeWebhook($payload, $headers, $context)) return $fake;
        $secret = $context['secret'] ?? $this->key4;
        $signature = $this->header($headers, 'BTCPay-Sig');
        if ($secret === '' || $signature === null) return $this->failure('invalid_webhook', 'BTCPay webhook secret or signature is missing.');
        $expected = 'sha256=' . hash_hmac('sha256', $payload, $secret);
        if (!hash_equals($expected, $signature)) return $this->failure('invalid_signature', 'BTCPay webhook signature is invalid.');
        try {
            $event = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            return $this->failure('invalid_payload', $error->getMessage());
        }
        $eventId = $event['deliveryId'] ?? null;
        if (!$this->acceptWebhookEvent($eventId)) return $this->success(['duplicate' => true, 'event_id' => $eventId]);
        return $this->success(['event_id' => $eventId, 'event' => $event['type'] ?? null, 'transaction_id' => $event['invoiceId'] ?? null, 'data' => $event]);
    }
}

class PHPA_Metamask extends PHPA_BaseGateway {
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        return $this->unsupported('charge');
    }
    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        return $this->unsupported('verify');
    }
    public function refund(string $transactionId, ?float $amount = null): array { return parent::refund($transactionId, $amount); }
}

// ==========================================
// 🇧🇩 Top 10 Bangladesh Gateways
// ==========================================
class PHPA_Bkash extends PHPA_BaseGateway {
    private function getToken() {
        $url = $this->isSandbox ? "https://tokenized.sandbox.bka.sh/v1.2.0-beta/tokenized/checkout/token/grant" : "https://tokenized.bka.sh/v1.2.0-beta/tokenized/checkout/token/grant";
        $res = $this->request('POST', $url, ["username: {$this->key3}", "password: {$this->key4}", "Content-Type: application/json"], ['app_key' => $this->key1, 'app_secret' => $this->key2]);
        return $res['data']['id_token'] ?? null;
    }
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($error = $this->requireCurrency($currency, ['BDT'])) return $error;
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        if ($error = $this->validatePayment($amount, $currency, $orderId)) return $error;
        if ($error = $this->requireKeys(4)) return $error;
        $token = $this->getToken();
        if ($token === null) return $this->failure('authentication_failed', 'bKash access token could not be obtained.');
        $url = $this->isSandbox ? "https://tokenized.sandbox.bka.sh/v1.2.0-beta/tokenized/checkout/create" : "https://tokenized.bka.sh/v1.2.0-beta/tokenized/checkout/create";
        $res = $this->request('POST', $url, ["Authorization: $token", "X-APP-Key: {$this->key1}", "Content-Type: application/json"], [
            'mode' => $options['mode'] ?? '0011',
            'payerReference' => $options['payer_reference'] ?? ' ',
            'callbackURL' => $options['callback_url'] ?? '',
            'amount' => $this->decimal($amount),
            'currency' => 'BDT',
            'intent' => 'sale',
            'merchantInvoiceNumber' => $orderId,
        ]);
        if (empty($res['data']['paymentID'])) return $this->responseFailure($res, 'charge');
        return $this->success(['transaction_id' => $res['data']['paymentID'], 'checkout_url' => $res['data']['bkashURL'] ?? null, 'status' => $res['data']['transactionStatus'] ?? 'Initiated', 'raw' => $res['data']]);
    }
    public function verify(string $paymentId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $paymentId); }
        if ($fake = $this->maybeFakeVerify($paymentId)) return $fake;
        if ($error = $this->requireKeys(4)) return $error;
        $token = $this->getToken();
        if ($token === null) return $this->failure('authentication_failed', 'bKash access token could not be obtained.');
        $base = $this->isSandbox ? "https://tokenized.sandbox.bka.sh/v1.2.0-beta/tokenized/checkout" : "https://tokenized.bka.sh/v1.2.0-beta/tokenized/checkout";
        $res = $this->request('POST', $base . '/payment/status', ["Authorization: $token", "X-APP-Key: {$this->key1}", "Content-Type: application/json"], ['paymentID' => $paymentId]);
        if ($res['code'] !== 200) return $this->responseFailure($res, 'verify');
        $matches = $this->paymentMatches($res['data']['merchantInvoiceNumber'] ?? null, $res['data']['amount'] ?? null, $res['data']['currency'] ?? 'BDT');
        return ($res['data']['transactionStatus'] ?? '') === 'Completed' && $matches
            ? $this->success(['transaction_id' => $res['data']['trxID'] ?? $paymentId, 'payment_id' => $paymentId, 'status' => $res['data']['transactionStatus'], 'raw' => $res['data']])
            : $this->failure('payment_not_completed', $matches ? 'bKash payment is not completed.' : 'bKash payment does not match expected order.', ['status' => $res['data']['transactionStatus'] ?? null, 'raw' => $res['data']]);
    }
    public function execute(string $paymentId): array {
        if ($fake = $this->maybeFakeVerify($paymentId)) return $fake;
        if ($error = $this->requireKeys(4)) return $error;
        $token = $this->getToken();
        if ($token === null) return $this->failure('authentication_failed', 'bKash access token could not be obtained.');
        $url = $this->isSandbox ? "https://tokenized.sandbox.bka.sh/v1.2.0-beta/tokenized/checkout/execute" : "https://tokenized.bka.sh/v1.2.0-beta/tokenized/checkout/execute";
        $res = $this->request('POST', $url, ["Authorization: $token", "X-APP-Key: {$this->key1}", "Content-Type: application/json"], ['paymentID' => $paymentId]);
        if ($res['code'] !== 200) return $this->responseFailure($res, 'execute');
        return ($res['data']['transactionStatus'] ?? '') === 'Completed'
            ? $this->success(['transaction_id' => $res['data']['trxID'] ?? null, 'payment_id' => $paymentId, 'status' => $res['data']['transactionStatus'], 'raw' => $res['data']])
            : $this->failure('payment_not_completed', 'bKash payment execution did not complete.', ['raw' => $res['data']]);
    }
    public function refundPayment(string $paymentId, string $trxId, float $amount, string $sku = 'refund', string $reason = 'Customer refund'): array {
        if ($fake = $this->maybeFakeRefund($paymentId, $amount)) return $fake;
        if ($error = $this->requireKeys(4)) return $error;
        if ($amount <= 0) return $this->failure('invalid_amount', 'Refund amount must be greater than zero.');
        $token = $this->getToken();
        if ($token === null) return $this->failure('authentication_failed', 'bKash access token could not be obtained.');
        $base = $this->isSandbox ? "https://tokenized.sandbox.bka.sh/v1.2.0-beta/tokenized/checkout" : "https://tokenized.bka.sh/v1.2.0-beta/tokenized/checkout";
        $res = $this->request('POST', $base . '/payment/refund', ["Authorization: $token", "X-APP-Key: {$this->key1}", "Content-Type: application/json"], [
            'paymentID' => $paymentId,
            'trxID' => $trxId,
            'amount' => $this->decimal($amount),
            'sku' => $sku,
            'reason' => $reason,
        ]);
        if ($res['code'] !== 200 || empty($res['data']['refundTrxID'])) return $this->responseFailure($res, 'refund');
        return $this->success(['refund_id' => $res['data']['refundTrxID'], 'status' => $res['data']['transactionStatus'] ?? null, 'raw' => $res['data']]);
    }
    public function refund(string $transactionId, ?float $amount = null): array {
        if (is_callable($this->customRefundLogic)) return parent::refund($transactionId, $amount);
        if ($fake = $this->maybeFakeRefund($transactionId, $amount)) return $fake;
        if (str_contains($transactionId, '|')) {
            [$paymentId, $trxId] = array_pad(explode('|', $transactionId, 2), 2, '');
            $amt = $amount ?? (float) ($this->expectedPayment['amount'] ?? 0);
            if ($paymentId !== '' && $trxId !== '' && $amt > 0) {
                return $this->refundPayment($paymentId, $trxId, $amt);
            }
        }
        return $this->failure('invalid_refund_reference', 'bKash refund requires paymentID|trxID with a positive amount, or call refundPayment($paymentId, $trxId, $amount).');
    }
}

class PHPA_Nagad extends PHPA_BaseGateway {
    private function getPrivateKey() {
        $key = trim((string) $this->key2);
        if (str_contains($key, 'BEGIN RSA PRIVATE KEY') || str_contains($key, 'BEGIN PRIVATE KEY')) {
            return $key;
        }
        return "-----BEGIN RSA PRIVATE KEY-----\n" . wordwrap($key, 64, "\n", true) . "\n-----END RSA PRIVATE KEY-----";
    }

    private function getPublicKey() {
        $key = $this->key1;
        if (strpos($key, 'BEGIN PUBLIC KEY') === false) {
            $key = "-----BEGIN PUBLIC KEY-----\n" . wordwrap($key, 64, "\n", true) . "\n-----END PUBLIC KEY-----";
        }
        return $key;
    }

    private function encryptData($data) {
        if (!openssl_public_encrypt($data, $encrypted, $this->getPublicKey())) {
            throw new \RuntimeException('Nagad public-key encryption failed.');
        }
        return base64_encode($encrypted);
    }

    private function decryptData($data) {
        $decoded = base64_decode($data, true);
        if ($decoded === false || !openssl_private_decrypt($decoded, $decrypted, $this->getPrivateKey())) {
            throw new \RuntimeException('Nagad private-key decryption failed.');
        }
        return $decrypted;
    }

    private function signData($data) {
        if (!openssl_sign($data, $signature, $this->getPrivateKey(), OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Nagad signature generation failed.');
        }
        return base64_encode($signature);
    }

    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($error = $this->requireCurrency($currency, ['BDT'])) return $error;
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        if ($error = $this->validatePayment($amount, $currency, $orderId)) return $error;
        if ($error = $this->requireKeys(3)) return $error;
        $merchantId = $this->key3;
        $datetime = date('YmdHis');
        $random = random_int(1000, 9999);
        $urlBase = $this->isSandbox ? "http://sandbox.mynagad.com:10080/remote-payment-gateway-1.0/api/dfs" : "https://api.mynagad.com/api/dfs";

        try {
            $initData = ['merchant' => $merchantId, 'datetime' => $datetime, 'orderId' => $orderId, 'challenge' => $random];
            $initPayload = json_encode($initData);
            $initRes = $this->request('POST', "$urlBase/check-out/initialize/$merchantId/$orderId", ["X-KM-Api-Version: v-0.2.0", "X-KM-IP-V4: " . ($options['client_ip'] ?? '127.0.0.1'), "X-KM-Client-Type: PC_WEB", "Content-Type: application/json"], ['accountNumber' => $options['account'] ?? $merchantId, 'dateTime' => $datetime, 'sensitiveData' => $this->encryptData($initPayload), 'signature' => $this->signData($initPayload)], ['allow_insecure_sandbox' => true]);

            if (empty($initRes['data']['sensitiveData'])) return $this->responseFailure($initRes, 'charge');

            $resData = json_decode($this->decryptData($initRes['data']['sensitiveData']), true);
            $completePayload = json_encode(['merchant' => $merchantId, 'orderId' => $orderId, 'amount' => $this->decimal($amount), 'currencyCode' => '050', 'challenge' => $resData['challenge'] ?? '']);

            $completeRes = $this->request('POST', "$urlBase/check-out/complete/$merchantId/$orderId", ["X-KM-Api-Version: v-0.2.0", "X-KM-IP-V4: " . ($options['client_ip'] ?? '127.0.0.1'), "X-KM-Client-Type: PC_WEB", "Content-Type: application/json"], ['sensitiveData' => $this->encryptData($completePayload), 'signature' => $this->signData($completePayload), 'merchantCallbackURL' => $options['callback_url'] ?? ''], ['allow_insecure_sandbox' => true]);
            if (empty($completeRes['data']['callBackUrl'])) return $this->responseFailure($completeRes, 'charge');
            return $this->success(['transaction_id' => $orderId, 'checkout_url' => $completeRes['data']['callBackUrl'], 'status' => $completeRes['data']['status'] ?? 'Ready', 'raw' => $completeRes['data']]);
        } catch (\Throwable $cryptoError) {
            return $this->failure('crypto_error', $cryptoError->getMessage());
        }
    }

    public function verify(string $paymentRefId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $paymentRefId); }
        if ($fake = $this->maybeFakeVerify($paymentRefId)) return $fake;
        if ($error = $this->requireKeys(3)) return $error;
        $urlBase = $this->isSandbox ? "http://sandbox.mynagad.com:10080/remote-payment-gateway-1.0/api/dfs" : "https://api.mynagad.com/api/dfs";
        $res = $this->request('GET', "$urlBase/verify/payment/" . rawurlencode($paymentRefId), [], null, ['allow_insecure_sandbox' => true]);
        if ($res['code'] !== 200) return $this->responseFailure($res, 'verify');
        $status = (string) ($res['data']['status'] ?? '');
        $matches = $this->paymentMatches($res['data']['orderId'] ?? null, $res['data']['amount'] ?? null, 'BDT');
        return $status === 'Success' && $matches
            ? $this->success(['transaction_id' => $res['data']['paymentRefId'] ?? $paymentRefId, 'status' => $status, 'raw' => $res['data']])
            : $this->failure('payment_not_completed', $matches ? 'Nagad payment is not successful.' : 'Nagad payment mismatch.', ['status' => $status, 'raw' => $res['data']]);
    }
    public function refund(string $transactionId, ?float $amount = null): array { return parent::refund($transactionId, $amount); }
}
class PHPA_Rocket extends PHPA_BaseGateway {
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        return $this->unsupported('charge');
    }
    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        return $this->unsupported('verify');
    }
    public function refund(string $transactionId, ?float $amount = null): array { return parent::refund($transactionId, $amount); }
}

class PHPA_Sslcommerz extends PHPA_BaseGateway {
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($error = $this->requireCurrency($currency, ['BDT'])) return $error;
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        if ($error = $this->validatePayment($amount, $currency, $orderId)) return $error;
        if ($error = $this->requireKeys(2)) return $error;
        $url = $this->isSandbox ? "https://sandbox.sslcommerz.com/gwprocess/v3/api.php" : "https://securepay.sslcommerz.com/gwprocess/v3/api.php";
        $successUrl = (string) ($options['success_url'] ?? $options['callback_url'] ?? '');
        $failUrl = (string) ($options['fail_url'] ?? $successUrl);
        $cancelUrl = (string) ($options['cancel_url'] ?? $failUrl);
        $data = [
            'store_id' => $this->key1,
            'store_passwd' => $this->key2,
            'total_amount' => $this->decimal($amount),
            'currency' => 'BDT',
            'tran_id' => $orderId,
            'success_url' => $successUrl,
            'fail_url' => $failUrl,
            'cancel_url' => $cancelUrl,
            'cus_name' => $options['name'] ?? 'Customer',
            'cus_email' => $options['email'] ?? 'customer@example.com',
            'cus_add1' => $options['address'] ?? 'Dhaka',
            'cus_phone' => $options['phone'] ?? '01700000000',
        ];
        if (!empty($options['ipn_url'])) $data['ipn_url'] = $options['ipn_url'];
        $res = $this->request('POST', $url, ['Content-Type: application/x-www-form-urlencoded'], http_build_query($data));
        if (($res['data']['status'] ?? '') !== 'SUCCESS' || empty($res['data']['GatewayPageURL'])) return $this->responseFailure($res, 'charge');
        return $this->success(['transaction_id' => $res['data']['sessionkey'] ?? null, 'checkout_url' => $res['data']['GatewayPageURL'], 'status' => $res['data']['status'], 'raw' => $res['data']]);
    }
    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        if ($error = $this->requireKeys(2)) return $error;
        $url = $this->isSandbox ? "https://sandbox.sslcommerz.com/validator/api/validationserverAPI.php" : "https://securepay.sslcommerz.com/validator/api/validationserverAPI.php";
        $res = $this->request('GET', $url . '?' . http_build_query(['val_id' => $transactionId, 'store_id' => $this->key1, 'store_passwd' => $this->key2, 'v' => 1, 'format' => 'json']));
        if ($res['code'] !== 200) return $this->responseFailure($res, 'verify');
        $status = strtoupper((string) ($res['data']['status'] ?? ''));
        $matches = $this->paymentMatches($res['data']['tran_id'] ?? null, $res['data']['amount'] ?? null, $res['data']['currency'] ?? $res['data']['currency_type'] ?? null);
        return in_array($status, ['VALID', 'VALIDATED'], true) && $matches
            ? $this->success(['transaction_id' => $res['data']['tran_id'] ?? null, 'validation_id' => $transactionId, 'status' => $status, 'risk_level' => $res['data']['risk_level'] ?? null, 'raw' => $res['data']])
            : $this->failure('payment_not_valid', $matches ? 'SSLCommerz transaction is not valid.' : 'SSLCommerz transaction does not match the expected payment.', ['status' => $status, 'raw' => $res['data']]);
    }
    public function refund(string $transactionId, ?float $amount = null): array {
        if (is_callable($this->customRefundLogic)) return parent::refund($transactionId, $amount);
        if ($fake = $this->maybeFakeRefund($transactionId, $amount)) return $fake;
        if ($error = $this->requireKeys(2)) return $error;
        if ($amount === null || $amount <= 0) return $this->failure('invalid_amount', 'SSLCommerz refund requires a positive amount.');
        $url = $this->isSandbox ? "https://sandbox.sslcommerz.com/validator/api/merchantTransIDvalidationAPI.php" : "https://securepay.sslcommerz.com/validator/api/merchantTransIDvalidationAPI.php";
        $refundId = $this->idempotencyKey('refund', $transactionId, [$amount]);
        $res = $this->request('GET', $url . '?' . http_build_query([
            'bank_tran_id' => $transactionId,
            'refund_amount' => $this->decimal($amount),
            'refund_remarks' => 'Customer refund',
            'refund_trans_id' => $refundId,
            'store_id' => $this->key1,
            'store_passwd' => $this->key2,
            'format' => 'json',
        ]));
        if ($res['code'] !== 200 || strtoupper((string) ($res['data']['APIConnect'] ?? '')) !== 'DONE') return $this->responseFailure($res, 'refund');
        return $this->success(['refund_id' => $res['data']['refund_ref_id'] ?? $refundId, 'status' => $res['data']['status'] ?? 'processing', 'raw' => $res['data']]);
    }
    public function webhook(string $payload, array $headers = [], array $context = []): array {
        if (is_callable($this->customWebhookLogic)) return parent::webhook($payload, $headers, $context);
        if ($fake = $this->maybeFakeWebhook($payload, $headers, $context)) return $fake;
        $form = array();
        if (preg_match('/^\s*[\{\[]/', $payload)) {
            $decoded = json_decode($payload, true);
            if (is_array($decoded)) $form = $decoded;
        }
        if ($form === array()) {
            parse_str($payload, $form);
        }
        if ($this->key2 !== '' && (empty($form['verify_sign']) || empty($form['verify_key']))) {
            return $this->failure('invalid_signature', 'SSLCommerz IPN verify_sign/verify_key is missing.');
        }
        if (!empty($form['verify_sign']) && !empty($form['verify_key']) && $this->key2 !== '') {
            $keys = array_filter(array_map('trim', explode(',', (string) $form['verify_key'])));
            $hashPairs = array('store_passwd=' . md5($this->key2));
            foreach ($keys as $k) {
                $hashPairs[] = $k . '=' . (string) ($form[$k] ?? '');
            }
            sort($hashPairs, SORT_STRING);
            $expected = md5(implode('&', $hashPairs));
            if (!hash_equals($expected, strtolower((string) $form['verify_sign']))) {
                return $this->failure('invalid_signature', 'SSLCommerz IPN verify_sign is invalid.');
            }
        }
        $validationId = (string) ($context['val_id'] ?? $form['val_id'] ?? '');
        if ($validationId === '') return $this->failure('invalid_payload', 'SSLCommerz val_id is missing.');
        $res = $this->verify($validationId);
        if (!empty($res['success']) && !$this->acceptWebhookEvent($validationId)) {
            return $this->success(['transaction_id' => $res['transaction_id'] ?? $validationId, 'duplicate' => true, 'raw' => $res['raw'] ?? null]);
        }
        return $res;
    }
}

class PHPA_Aamarpay extends PHPA_BaseGateway {
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($error = $this->requireCurrency($currency, ['BDT'])) return $error;
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        if ($error = $this->validatePayment($amount, $currency, $orderId)) return $error;
        if ($error = $this->requireKeys(2)) return $error;
        $url = $this->isSandbox ? "https://sandbox.aamarpay.com/jsonpost.php" : "https://secure.aamarpay.com/jsonpost.php";
        $successUrl = (string) ($options['success_url'] ?? $options['callback_url'] ?? '');
        $failUrl = (string) ($options['fail_url'] ?? $successUrl);
        $cancelUrl = (string) ($options['cancel_url'] ?? $failUrl);
        $data = [
            'store_id' => $this->key1,
            'signature_key' => $this->key2,
            'amount' => $this->decimal($amount),
            'currency' => 'BDT',
            'tran_id' => $orderId,
            'success_url' => $successUrl,
            'fail_url' => $failUrl,
            'cancel_url' => $cancelUrl,
            'cus_name' => $options['name'] ?? 'Customer',
            'cus_email' => $options['email'] ?? 'customer@example.com',
            'cus_phone' => $options['phone'] ?? '01700000000',
            'desc' => $options['description'] ?? ('Order ' . $orderId),
            'type' => 'json',
        ];
        $res = $this->request('POST', $url, ["Content-Type: application/json"], $data);
        if (!isset($res['data']['result']) || $res['data']['result'] === 'false' || empty($res['data']['payment_url'])) {
            return $this->responseFailure($res, 'charge');
        }
        return $this->success(['transaction_id' => $orderId, 'checkout_url' => $res['data']['payment_url'], 'status' => 'created', 'raw' => $res['data']]);
    }
    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        if ($error = $this->requireKeys(2)) return $error;
        $url = $this->isSandbox ? "https://sandbox.aamarpay.com/api/v1/trxcheck/request.php" : "https://secure.aamarpay.com/api/v1/trxcheck/request.php";
        $res = $this->request('GET', $url . '?' . http_build_query([
            'request_id' => $transactionId,
            'store_id' => $this->key1,
            'signature_key' => $this->key2,
            'type' => 'json',
        ]));
        if (($res['code'] ?? 0) !== 200) return $this->responseFailure($res, 'verify');
        $d = (array) ($res['data'] ?? array());
        $matches = $this->paymentMatches($d['mer_txnid'] ?? null, $d['amount'] ?? null, $d['currency'] ?? 'BDT');
        return ($d['pay_status'] ?? '') === 'Successful' && $matches
            ? $this->success(['transaction_id' => $d['pg_txnid'] ?? $transactionId, 'order_id' => $d['mer_txnid'] ?? $transactionId, 'status' => 'Successful', 'raw' => $d])
            : $this->failure('payment_not_completed', $matches ? 'aamarPay payment is not successful.' : 'aamarPay payment mismatch.', ['status' => $d['pay_status'] ?? null, 'raw' => $d]);
    }
    public function webhook(string $payload, array $headers = [], array $context = []): array {
        if (is_callable($this->customWebhookLogic)) return parent::webhook($payload, $headers, $context);
        if ($fake = $this->maybeFakeWebhook($payload, $headers, $context)) return $fake;
        $form = array();
        if (preg_match('/^\s*[\{\[]/', $payload)) {
            $decoded = json_decode($payload, true);
            if (is_array($decoded)) $form = $decoded;
        }
        if ($form === array()) {
            parse_str($payload, $form);
        }
        $txId = (string) ($context['mer_txnid'] ?? $form['mer_txnid'] ?? $form['tran_id'] ?? '');
        if ($txId === '') return $this->failure('invalid_payload', 'aamarPay mer_txnid is missing.');
        $res = $this->verify($txId);
        if (!empty($res['success']) && !$this->acceptWebhookEvent($txId)) {
            return $this->success(['transaction_id' => $res['transaction_id'] ?? $txId, 'duplicate' => true, 'raw' => $res['raw'] ?? null]);
        }
        return $res;
    }
    public function refund(string $transactionId, ?float $amount = null): array { return parent::refund($transactionId, $amount); }
}

class PHPA_Surjopay extends PHPA_BaseGateway {
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($error = $this->requireCurrency($currency, ['BDT'])) return $error;
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        if ($error = $this->validatePayment($amount, $currency, $orderId)) return $error;
        if ($error = $this->requireKeys(3)) return $error;
        $urlBase = $this->isSandbox ? "https://sandbox.surjopay.bd.com" : "https://securepay.surjopay.bd.com";
        $authRes = $this->request('POST', "$urlBase/api/get_token", ["Content-Type: application/json"], ['username' => $this->key1, 'password' => $this->key2]);
        $token = (string) ($authRes['data']['token'] ?? '');
        if ($token === '') return $this->responseFailure($authRes, 'authentication');

        $successUrl = (string) ($options['success_url'] ?? $options['callback_url'] ?? '');
        $cancelUrl = (string) ($options['cancel_url'] ?? $options['fail_url'] ?? $successUrl);
        $data = [
            'prefix' => $this->key3,
            'token' => $token,
            'return_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'store_id' => $authRes['data']['store_id'] ?? '',
            'amount' => $this->decimal($amount),
            'order_id' => $orderId,
            'currency' => 'BDT',
            'customer_name' => $options['name'] ?? 'Customer',
            'customer_phone' => $options['phone'] ?? '01700000000',
            'customer_email' => $options['email'] ?? 'customer@example.com',
            'customer_address' => $options['address'] ?? 'Dhaka',
            'customer_city' => $options['city'] ?? 'Dhaka',
            'client_ip' => $options['client_ip'] ?? '127.0.0.1',
        ];
        $res = $this->request('POST', "$urlBase/api/secret-pay", ["Authorization: Bearer $token", "Content-Type: application/json"], $data);
        if (empty($res['data']['checkout_url'])) return $this->responseFailure($res, 'charge');
        return $this->success(['transaction_id' => $res['data']['sp_order_id'] ?? $orderId, 'checkout_url' => $res['data']['checkout_url'], 'status' => 'created', 'raw' => $res['data']]);
    }
    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        if ($error = $this->requireKeys(3)) return $error;
        $urlBase = $this->isSandbox ? "https://sandbox.surjopay.bd.com" : "https://securepay.surjopay.bd.com";
        $auth = $this->request('POST', "$urlBase/api/get_token", ['Content-Type: application/json'], ['username' => $this->key1, 'password' => $this->key2]);
        $token = $auth['data']['token'] ?? '';
        if ($token === '') return $this->responseFailure($auth, 'authentication');
        $res = $this->request('POST', "$urlBase/api/verification", ["Authorization: Bearer $token", 'Content-Type: application/json'], ['order_id' => $transactionId]);
        if ($res['code'] !== 200) return $this->responseFailure($res, 'verify');
        $payment = isset($res['data'][0]) ? $res['data'][0] : $res['data'];
        $code = (string) ($payment['sp_code'] ?? '');
        $matches = $this->paymentMatches($payment['customer_order_id'] ?? $payment['order_id'] ?? null, $payment['amount'] ?? null, $payment['currency'] ?? 'BDT');
        return $code === '1000' && $matches
            ? $this->success(['transaction_id' => $payment['order_id'] ?? $transactionId, 'status' => $payment['transaction_status'] ?? 'completed', 'raw' => $payment])
            : $this->failure('payment_not_completed', $matches ? 'SurjoPay payment is not completed.' : 'SurjoPay payment mismatch.', ['status' => $code, 'raw' => $payment]);
    }
    public function refund(string $transactionId, ?float $amount = null): array { return parent::refund($transactionId, $amount); }
}

class PHPA_Portwallet extends PHPA_BaseGateway {
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($error = $this->requireCurrency($currency, ['BDT'])) return $error;
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        if ($error = $this->validatePayment($amount, $currency, $orderId)) return $error;
        if ($error = $this->requireKeys(2)) return $error;
        $url = $this->isSandbox ? "https://api-sandbox.portwallet.com/payment/v2/invoice" : "https://api.portwallet.com/payment/v2/invoice";
        $auth = base64_encode("{$this->key1}:{$this->key2}");
        $data = [
            'order' => ['amount' => $this->decimal($amount), 'currency' => 'BDT', 'redirect_url' => (string) ($options['success_url'] ?? $options['callback_url'] ?? '')],
            'product' => ['name' => $options['product_name'] ?? 'Order', 'description' => $options['description'] ?? $orderId],
            'billing' => ['customer' => [
                'name' => $options['name'] ?? 'Customer',
                'email' => $options['email'] ?? 'customer@example.com',
                'phone' => $options['phone'] ?? '01700000000',
                'address' => ['street' => $options['address'] ?? 'Dhaka', 'city' => $options['city'] ?? 'Dhaka', 'country' => $options['country'] ?? 'BD', 'zipcode' => $options['zipcode'] ?? '1000'],
            ]],
        ];
        $res = $this->request('POST', $url, ["Authorization: Bearer $auth", "Content-Type: application/json"], $data);
        if (($res['data']['result'] ?? '') !== 'success' || empty($res['data']['data']['invoice_id'])) return $this->responseFailure($res, 'charge');
        return $this->success(['transaction_id' => $res['data']['data']['invoice_id'], 'checkout_url' => $res['data']['data']['action']['url'] ?? null, 'status' => 'created', 'raw' => $res['data']['data']]);
    }
    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        if ($error = $this->requireKeys(2)) return $error;
        $url = ($this->isSandbox ? "https://api-sandbox.portwallet.com/payment/v2/invoice/" : "https://api.portwallet.com/payment/v2/invoice/") . rawurlencode($transactionId);
        $auth = base64_encode("{$this->key1}:{$this->key2}");
        $res = $this->request('GET', $url, ["Authorization: Bearer $auth"]);
        if (($res['code'] ?? 0) !== 200) return $this->responseFailure($res, 'verify');
        $status = strtoupper((string) ($res['data']['data']['order']['status'] ?? ''));
        return $status === 'ACCEPTED'
            ? $this->success(['transaction_id' => $res['data']['data']['invoice_id'] ?? $transactionId, 'status' => $status, 'raw' => $res['data']['data']])
            : $this->failure('payment_not_completed', 'PortWallet invoice is not accepted.', ['status' => $status, 'raw' => $res['data']]);
    }
    public function refund(string $transactionId, ?float $amount = null): array {
        if (is_callable($this->customRefundLogic)) return parent::refund($transactionId, $amount);
        if ($fake = $this->maybeFakeRefund($transactionId, $amount)) return $fake;
        if ($error = $this->requireKeys(2)) return $error;
        $url = ($this->isSandbox ? "https://api-sandbox.portwallet.com/payment/v2/invoice/refund/" : "https://api.portwallet.com/payment/v2/invoice/refund/") . rawurlencode($transactionId);
        $auth = base64_encode("{$this->key1}:{$this->key2}");
        $payload = $amount !== null ? ['refund' => ['amount' => $this->decimal($amount)]] : new \stdClass();
        $res = $this->request('POST', $url, ["Authorization: Bearer $auth", "Content-Type: application/json"], $payload);
        if (($res['code'] ?? 0) !== 200 || ($res['data']['result'] ?? '') !== 'success') return $this->responseFailure($res, 'refund');
        return $this->success(['refund_id' => $res['data']['data']['invoice_id'] ?? $transactionId, 'status' => 'refunded', 'raw' => $res['data']]);
    }
}

class PHPA_Upay extends PHPA_BaseGateway {
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        return $this->unsupported('charge');
    }
    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        return $this->unsupported('verify');
    }
    public function refund(string $transactionId, ?float $amount = null): array { return parent::refund($transactionId, $amount); }
}

class PHPA_Shurjomukhi extends PHPA_BaseGateway {
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        return $this->unsupported('charge');
    }
    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        return $this->unsupported('verify');
    }
    public function refund(string $transactionId, ?float $amount = null): array { return parent::refund($transactionId, $amount); }
}

class PHPA_Nexuspay extends PHPA_BaseGateway {
    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        return $this->unsupported('charge');
    }
    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        return $this->unsupported('verify');
    }
    public function refund(string $transactionId, ?float $amount = null): array { return parent::refund($transactionId, $amount); }
}

class PHPA_Eps extends PHPA_BaseGateway {
    private string $merchantId = '';
    private string $storeId = '';
    private string $customBaseUrl = '';

    public function setIds(string $merchantId, string $storeId): self {
        $this->merchantId = trim($merchantId);
        $this->storeId = trim($storeId);
        return $this;
    }

    public function setBaseUrl(string $baseUrl): self {
        $this->customBaseUrl = rtrim(trim($baseUrl), '/');
        return $this;
    }

    private function baseUrl(array $options = []): string {
        if (!empty($options['base_url'])) return rtrim((string) $options['base_url'], '/');
        if ($this->customBaseUrl !== '') return $this->customBaseUrl;
        return $this->isSandbox ? 'https://sandboxpgapi.eps.com.bd' : 'https://pgapi.eps.com.bd';
    }

    private function computeHash(string $data): string {
        return base64_encode(hash_hmac('sha512', $data, $this->key3, true));
    }

    private function resolveMerchantAndStore(array $options = []): array {
        $m = trim((string) ($options['merchant_id'] ?? $options['merchantId'] ?? $this->merchantId));
        $s = trim((string) ($options['store_id'] ?? $options['storeId'] ?? $this->storeId));
        if (($m === '' || $s === '') && $this->key4 !== '') {
            $raw = trim($this->key4);
            $parts = preg_split('/[\s|,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY);
            if (is_array($parts) && count($parts) >= 2) {
                if ($m === '') $m = trim((string) $parts[0]);
                if ($s === '') $s = trim((string) $parts[1]);
            } elseif ($m === '' && str_contains($raw, '|')) {
                [$km, $ks] = array_pad(explode('|', $raw, 2), 2, '');
                $m = trim($km);
                if ($s === '') $s = trim($ks);
            } elseif ($s === '') {
                $s = $raw;
            }
        }
        return [$m, $s];
    }

    private function getToken(string $base): ?array {
        $res = $this->request('POST', $base . '/v1/Auth/GetToken', [
            'x-hash: ' . $this->computeHash($this->key1),
            'Content-Type: application/json',
        ], [
            'userName' => $this->key1,
            'password' => $this->key2,
        ]);
        if (($res['code'] ?? 0) !== 200 || empty($res['data']['token'])) {
            return ['ok' => false, 'res' => $res];
        }
        return ['ok' => true, 'token' => (string) $res['data']['token'], 'expireDate' => $res['data']['expireDate'] ?? null];
    }

    public function charge(float $amount, string $currency, string $orderId, array $options = []): array {
        if (is_callable($this->customChargeLogic)) { return call_user_func($this->customChargeLogic, $this, $amount, $currency, $orderId, $options); }
        if ($error = $this->requireCurrency($currency, ['BDT'])) return $error;
        if ($fake = $this->maybeFakeCharge($amount, $currency, $orderId, $options)) return $fake;
        if ($error = $this->validatePayment($amount, $currency, $orderId)) return $error;
        if ($error = $this->requireKeys(3)) return $error;

        [$merchantId, $storeId] = $this->resolveMerchantAndStore($options);
        if ($merchantId === '' || $storeId === '') {
            return $this->failure('configuration_error', 'EPS requires both merchant_id and store_id (pass Key 4 as "merchantId|storeId", call setIds($merchantId, $storeId), or set merchant_id & store_id in options).');
        }

        $base = $this->baseUrl($options);
        $auth = $this->getToken($base);
        if (empty($auth['ok'])) {
            return $this->responseFailure($auth['res'] ?? array(), 'authentication');
        }

        $merchantTxId = trim((string) ($options['merchant_transaction_id'] ?? ''));
        if ($merchantTxId === '') {
            $digits = preg_replace('/\D+/', '', $orderId) ?? '';
            $merchantTxId = strlen($digits) >= 10
                ? $digits
                : (date('YmdHis') . str_pad((string) random_int(1000, 9999), 4, '0', STR_PAD_LEFT));
        }

        $successUrl = (string) ($options['success_url'] ?? $options['callback_url'] ?? '');
        $failUrl = (string) ($options['fail_url'] ?? $successUrl);
        $cancelUrl = (string) ($options['cancel_url'] ?? $failUrl);
        $payload = [
            'merchantId' => $merchantId,
            'storeId' => $storeId,
            'CustomerOrderId' => $orderId,
            'merchantTransactionId' => $merchantTxId,
            'transactionTypeId' => (int) ($options['transaction_type_id'] ?? 1),
            'totalAmount' => (float) $this->decimal($amount),
            'ipAddress' => (string) ($options['ip_address'] ?? ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1')),
            'version' => (string) ($options['version'] ?? '1'),
            'successUrl' => $successUrl,
            'failUrl' => $failUrl,
            'cancelUrl' => $cancelUrl,
            'customerName' => (string) ($options['customer_name'] ?? $options['name'] ?? 'Customer'),
            'customerEmail' => (string) ($options['customer_email'] ?? $options['email'] ?? 'customer@example.com'),
            'customerAddress' => (string) ($options['customer_address'] ?? $options['address'] ?? 'Dhaka'),
            'customerAddress2' => (string) ($options['customer_address2'] ?? $options['address2'] ?? ''),
            'customerCity' => (string) ($options['customer_city'] ?? $options['city'] ?? 'Dhaka'),
            'customerState' => (string) ($options['customer_state'] ?? $options['state'] ?? 'Dhaka'),
            'customerPostcode' => (string) ($options['customer_postcode'] ?? $options['postcode'] ?? '1000'),
            'customerCountry' => (string) ($options['customer_country'] ?? $options['country'] ?? 'BD'),
            'customerPhone' => (string) ($options['customer_phone'] ?? $options['phone'] ?? '01700000000'),
            'productName' => (string) ($options['product_name'] ?? ('Order ' . $orderId)),
            'productProfile' => (string) ($options['product_profile'] ?? 'general'),
            'productCategory' => (string) ($options['product_category'] ?? 'general'),
        ];
        if (!empty($options['product_list']) && is_array($options['product_list'])) {
            $payload['ProductList'] = $options['product_list'];
        }
        foreach (['shipmentName', 'shipmentAddress', 'shipmentAddress2', 'shipmentCity', 'shipmentState', 'shipmentPostcode', 'shipmentCountry', 'valueA', 'valueB', 'valueC', 'valueD', 'shippingMethod', 'noOfItem'] as $optKey) {
            if (isset($options[$optKey])) $payload[$optKey] = (string) $options[$optKey];
        }

        $res = $this->request('POST', $base . '/v1/EPSEngine/InitializeEPS', [
            'Authorization: Bearer ' . $auth['token'],
            'x-hash: ' . $this->computeHash($merchantTxId),
            'Content-Type: application/json',
        ], $payload);

        if (($res['code'] ?? 0) !== 200 || empty($res['data']['RedirectURL'])) {
            return $this->responseFailure($res, 'charge');
        }

        return $this->success([
            'transaction_id' => $merchantTxId,
            'eps_transaction_id' => $res['data']['TransactionId'] ?? null,
            'order_id' => $orderId,
            'checkout_url' => $res['data']['RedirectURL'],
            'status' => 'Initiated',
            'raw' => $res['data'],
        ]);
    }

    public function verify(string $transactionId): array {
        if (is_callable($this->customVerifyLogic)) { return call_user_func($this->customVerifyLogic, $this, $transactionId); }
        if ($fake = $this->maybeFakeVerify($transactionId)) return $fake;
        if ($error = $this->requireKeys(3)) return $error;
        $transactionId = trim($transactionId);
        if ($transactionId === '') return $this->failure('invalid_transaction_id', 'EPS merchantTransactionId is required.');

        $base = $this->baseUrl();
        $auth = $this->getToken($base);
        if (empty($auth['ok'])) {
            return $this->responseFailure($auth['res'] ?? array(), 'authentication');
        }

        $url = $base . '/v1/EPSEngine/CheckMerchantTransactionStatus?' . http_build_query(['merchantTransactionId' => $transactionId]);
        $res = $this->request('GET', $url, [
            'Authorization: Bearer ' . $auth['token'],
            'x-hash: ' . $this->computeHash($transactionId),
        ]);
        if (($res['code'] ?? 0) !== 200) return $this->responseFailure($res, 'verify');

        $d = (array) ($res['data'] ?? array());
        $status = (string) ($d['Status'] ?? $d['status'] ?? '');
        $returnedOrderId = (string) ($d['CustomerOrderId'] ?? $d['customerOrderId'] ?? '');
        $returnedTxId = (string) ($d['MerchantTransactionId'] ?? $d['merchantTransactionId'] ?? $transactionId);
        $expectedOrder = (string) ($this->expectedPayment['order_id'] ?? '');
        $matchedId = $expectedOrder !== '' && $returnedOrderId === $expectedOrder
            ? $returnedOrderId
            : $returnedTxId;
        $matches = $this->paymentMatches($matchedId, $d['TotalAmount'] ?? $d['totalAmount'] ?? null, 'BDT');
        return strcasecmp($status, 'Success') === 0 && $matches
            ? $this->success([
                'transaction_id' => $returnedTxId,
                'status' => $status,
                'financial_entity' => $d['FinancialEntity'] ?? $d['financialEntity'] ?? null,
                'raw' => $d,
            ])
            : $this->failure('payment_not_completed', $matches ? 'EPS payment is not completed.' : 'EPS payment amount/currency mismatch.', ['status' => $status, 'raw' => $d]);
    }

    public function webhook(string $payload, array $headers = [], array $context = []): array {
        if (is_callable($this->customWebhookLogic)) return parent::webhook($payload, $headers, $context);
        if ($fake = $this->maybeFakeWebhook($payload, $headers, $context)) return $fake;
        $form = array();
        if (preg_match('/^\s*[\{\[]/', $payload)) {
            $decoded = json_decode($payload, true);
            if (is_array($decoded)) $form = $decoded;
        }
        if ($form === array()) {
            parse_str($payload, $form);
        }
        $txId = (string) ($context['merchant_transaction_id'] ?? $form['MerchantTransactionId'] ?? $form['merchantTransactionId'] ?? '');
        if ($txId === '') return $this->failure('invalid_payload', 'EPS MerchantTransactionId is missing.');
        $res = $this->verify($txId);
        if (!empty($res['success']) && !$this->acceptWebhookEvent($txId)) {
            return $this->success(['transaction_id' => $res['transaction_id'] ?? $txId, 'duplicate' => true, 'raw' => $res['raw'] ?? null]);
        }
        return $res;
    }

    public function refund(string $transactionId, ?float $amount = null): array { return parent::refund($transactionId, $amount); }
}

/**
 * DevTools interactive Payment & Courier Studio (debug-only via PHMO::devtools).
 */
final class PHPA_Studio {
    public static function handle(array $input): array {
        $hasDevtoolsSession = !empty($_SESSION['phmo_devtools_unlocked']);
        if (!$hasDevtoolsSession && is_array($_SESSION ?? null)) {
            foreach ($_SESSION as $sKey => $sVal) {
                if (is_string($sKey) && str_starts_with($sKey, 'phmo_devtools_auth_') && !empty($sVal)) {
                    $hasDevtoolsSession = true;
                    break;
                }
            }
        }
        if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg' && class_exists('PHDE', false) && !PHDE::isDebug() && !$hasDevtoolsSession) {
            return ['status' => false, 'error' => 'PHPA Studio is disabled when debug mode is off.'];
        }
        $action = strtolower(trim((string) ($input['action'] ?? '')));
        if ($action === 'phpa_catalog') {
            return [
                'status' => true,
                'gateways' => PHPA::gatewayProfiles(),
                'couriers' => PHPA::courierAvailable(),
                'ledger' => PHPA::sandboxHistory(40),
            ];
        }
        if ($action === 'phpa_ledger_clear') {
            PHPA::clearSandboxHistory();
            return ['status' => true, 'ledger' => array()];
        }
        if ($action === 'phpa_pay_test') {
            $gwName = strtolower(trim((string) ($input['gateway'] ?? 'stripe')));
            $op = strtolower(trim((string) ($input['operation'] ?? 'charge')));
            $mode = strtolower(trim((string) ($input['mode'] ?? 'fake')));
            if ($mode === 'live' && empty($input['confirm_live'])) {
                return ['status' => false, 'error' => 'Live mode confirmation is required before hitting production payment APIs.'];
            }
            try {
                $gw = PHPA::gateway($gwName);
            } catch (\Throwable $e) {
                return ['status' => false, 'error' => $e->getMessage()];
            }
            $gw->setKeys(
                (string) ($input['key1'] ?? ''),
                (string) ($input['key2'] ?? ''),
                (string) ($input['key3'] ?? ''),
                (string) ($input['key4'] ?? '')
            );
            if ($mode === 'fake') {
                $gw->fake(['outcome' => (string) ($input['fake_outcome'] ?? 'paid')]);
            } else {
                $gw->sandbox($mode === 'sandbox');
            }
            $amount = (float) ($input['amount'] ?? 100);
            $currency = strtoupper(trim((string) ($input['currency'] ?? 'USD')));
            $orderId = trim((string) ($input['order_id'] ?? 'ORD-' . strtoupper(bin2hex(random_bytes(3)))));
            $txId = trim((string) ($input['transaction_id'] ?? ''));
            $extra = array();
            if (!empty($input['options_json']) && is_string($input['options_json'])) {
                $decoded = json_decode($input['options_json'], true);
                if (is_array($decoded)) $extra = $decoded;
            }
            $started = microtime(true);
            if ($op === 'charge') {
                $res = $gw->charge($amount, $currency, $orderId, $extra);
            } elseif ($op === 'verify') {
                $res = $gw->verify($txId);
            } elseif ($op === 'refund') {
                $refAmt = isset($input['refund_amount']) && $input['refund_amount'] !== '' ? (float) $input['refund_amount'] : null;
                $res = $gw->refund($txId, $refAmt);
            } elseif ($op === 'webhook') {
                $payload = (string) ($input['webhook_payload'] ?? '');
                $headers = array();
                $context = array();
                if (!empty($input['webhook_auto_sign'])) {
                    $k1 = (string) ($input['key1'] ?? '');
                    $k2 = (string) ($input['key2'] ?? '');
                    $k3 = (string) ($input['key3'] ?? '');
                    $k4 = (string) ($input['key4'] ?? '');
                    $whSecret = match ($gwName) {
                        'btcpay' => ($k4 !== '' ? $k4 : ($k3 !== '' ? $k3 : ($k2 !== '' ? $k2 : ($k1 !== '' ? $k1 : 'whsec_test')))),
                        'flutterwave', 'nowpayments', 'paddle' => ($k2 !== '' ? $k2 : ($k3 !== '' ? $k3 : ($k1 !== '' ? $k1 : 'whsec_test'))),
                        default => ($k3 !== '' ? $k3 : ($k2 !== '' ? $k2 : ($k1 !== '' ? $k1 : 'whsec_test'))),
                    };
                    $signed = self::buildSignedWebhook($gwName, $whSecret, $payload, $mode === 'fake');
                    $payload = $signed['payload'];
                    $headers = $signed['headers'];
                    $context = $signed['context'];
                } elseif (!empty($input['webhook_headers_json']) && is_string($input['webhook_headers_json'])) {
                    $hdrDecoded = json_decode($input['webhook_headers_json'], true);
                    if (is_array($hdrDecoded)) $headers = $hdrDecoded;
                }
                $res = $gw->webhook($payload, $headers, $context);
            } else {
                return ['status' => false, 'error' => 'Unsupported test operation.'];
            }
            $elapsedMs = round((microtime(true) - $started) * 1000, 2);
            if ($mode !== 'live') {
                self::recordStudioPayRun($gwName, $op, $mode, $amount, $currency, $orderId, $txId, $res, $elapsedMs);
            }
            return [
                'status' => true,
                'elapsed_ms' => $elapsedMs,
                'mode' => $mode,
                'operation' => $op,
                'gateway' => $gwName,
                'result' => $res,
                'ledger' => PHPA::sandboxHistory(40),
            ];
        }
        if ($action === 'phpa_courier_test') {
            $slug = strtolower(trim((string) ($input['courier'] ?? 'steadfast')));
            $op = strtolower(trim((string) ($input['operation'] ?? 'create')));
            $mode = strtolower(trim((string) ($input['mode'] ?? 'fake')));
            if ($mode === 'live' && empty($input['confirm_live'])) {
                return ['status' => false, 'error' => 'Live mode confirmation is required before hitting live courier APIs.'];
            }
            try {
                $courier = PHPA::courier($slug);
            } catch (\Throwable $e) {
                return ['status' => false, 'error' => $e->getMessage()];
            }
            $courier->setKeys(
                (string) ($input['key1'] ?? ''),
                (string) ($input['key2'] ?? ''),
                (string) ($input['key3'] ?? ''),
                (string) ($input['key4'] ?? '')
            );
            if ($mode === 'fake') {
                $courier->fake(true);
            } else {
                $courier->sandbox($mode === 'sandbox');
            }
            $payload = array();
            if (!empty($input['payload_json']) && is_string($input['payload_json'])) {
                $decoded = json_decode($input['payload_json'], true);
                if (is_array($decoded)) $payload = $decoded;
            }
            $trackingId = trim((string) ($input['tracking_id'] ?? ($payload['tracking_id'] ?? '')));
            $started = microtime(true);
            if ($op === 'create') {
                $res = $courier->create($payload ?: ['recipient_name' => 'Demo Customer', 'recipient_phone' => '01700000000', 'recipient_address' => 'Dhaka', 'cod_amount' => 550]);
            } elseif ($op === 'track') {
                $opts = !empty($input['advance_status']) ? ['advance_status' => true] : array();
                $res = $courier->track($trackingId, $opts);
            } elseif ($op === 'rate') {
                $res = $courier->rate($payload ?: ['weight' => 1.5]);
            } elseif ($op === 'cancel') {
                $res = $courier->cancel($trackingId);
            } elseif ($op === 'label') {
                $res = $courier->label($trackingId);
            } elseif ($op === 'pickup') {
                $res = $courier->pickup($payload ?: ['pickup_date' => gmdate('Y-m-d')]);
            } else {
                $res = $courier->call($op, $payload);
            }
            $elapsedMs = round((microtime(true) - $started) * 1000, 2);
            if ($mode !== 'live') {
                self::recordStudioCourierRun($slug, $op, $mode, $trackingId, $payload, $res, $elapsedMs);
            }
            return [
                'status' => true,
                'elapsed_ms' => $elapsedMs,
                'mode' => $mode,
                'operation' => $op,
                'courier' => $slug,
                'result' => $res,
                'ledger' => PHPA::sandboxHistory(40),
            ];
        }
        return ['status' => false, 'error' => 'Unknown PHPA studio action.'];
    }

    private static function recordStudioPayRun(string $gwName, string $op, string $mode, float $amount, string $currency, string $orderId, string $txId, array $res, float $elapsedMs): void {
        $ok = !empty($res['success']);
        $resTx = trim((string) ($res['transaction_id'] ?? $res['refund_id'] ?? $res['event_id'] ?? $txId));
        if ($resTx !== '' && $mode === 'fake' && in_array($op, ['charge', 'verify', 'refund'], true)) {
            $existing = PHPA::findSandboxEntry('payment', $resTx);
            if (is_array($existing)) {
                $existing['mode'] = 'fake';
                $existing['operation'] = $op;
                $existing['ok'] = $ok;
                $existing['elapsed_ms'] = $elapsedMs;
                $existing['updated_at'] = gmdate('c');
                PHPA::recordSandboxEntry('payment', $resTx, $existing);
                return;
            }
        }
        $logId = ($resTx !== '' && $op === 'charge' && $ok)
            ? $resTx
            : ('PAY_' . strtoupper($mode) . '_' . strtoupper($op) . '_' . ($resTx !== '' ? $resTx : strtoupper(bin2hex(random_bytes(3)))));
        $status = (string) ($res['status'] ?? ($ok ? 'succeeded' : ($res['code'] ?? 'failed')));
        PHPA::recordSandboxEntry('payment', $logId, [
            'kind' => 'payment',
            'mode' => $mode,
            'operation' => $op,
            'gateway' => $gwName,
            'transaction_id' => $resTx !== '' ? $resTx : $logId,
            'order_id' => $orderId,
            'amount' => $amount,
            'currency' => $currency,
            'status' => $status,
            'ok' => $ok,
            'error' => $ok ? null : (string) ($res['message'] ?? $res['code'] ?? ''),
            'elapsed_ms' => $elapsedMs,
            'created_at' => gmdate('c'),
        ]);
    }

    private static function recordStudioCourierRun(string $slug, string $op, string $mode, string $trackingId, array $payload, array $res, float $elapsedMs): void {
        $ok = !empty($res['success']);
        $resTrk = trim((string) ($res['tracking_id'] ?? $trackingId));
        if ($resTrk !== '' && $mode === 'fake' && in_array($op, ['create', 'track', 'cancel', 'label'], true)) {
            $existing = PHPA::findSandboxEntry('courier', $resTrk);
            if (is_array($existing)) {
                $existing['mode'] = 'fake';
                $existing['operation'] = $op;
                $existing['ok'] = $ok;
                $existing['elapsed_ms'] = $elapsedMs;
                $existing['updated_at'] = gmdate('c');
                PHPA::recordSandboxEntry('courier', $resTrk, $existing);
                return;
            }
        }
        $logId = ($resTrk !== '' && $op === 'create' && $ok)
            ? $resTrk
            : ('CR_' . strtoupper($mode) . '_' . strtoupper($op) . '_' . ($resTrk !== '' ? $resTrk : strtoupper(bin2hex(random_bytes(3)))));
        PHPA::recordSandboxEntry('courier', $logId, [
            'kind' => 'courier',
            'mode' => $mode,
            'operation' => $op,
            'courier' => $slug,
            'tracking_id' => $resTrk !== '' ? $resTrk : $logId,
            'recipient' => (string) ($payload['recipient_name'] ?? $payload['consignee_name'] ?? $op),
            'city' => (string) ($payload['recipient_city'] ?? $payload['city'] ?? ''),
            'status' => (string) ($res['status'] ?? ($ok ? 'completed' : ($res['code'] ?? 'failed'))),
            'ok' => $ok,
            'error' => $ok ? null : (string) ($res['message'] ?? $res['code'] ?? ''),
            'elapsed_ms' => $elapsedMs,
            'created_at' => gmdate('c'),
        ]);
    }

    private static function buildSignedWebhook(string $gwName, string $secret, string $customPayload, bool $isFake): array {
        $ts = time();
        $idSuffix = strtoupper(bin2hex(random_bytes(4)));
        if ($customPayload === '') {
            $customPayload = json_encode([
                'id' => 'evt_test_' . $idSuffix,
                'type' => 'payment_intent.succeeded',
                'event' => 'charge.success',
                'event_type' => 'transaction.completed',
                'event_id' => 'evt_' . $idSuffix,
                'deliveryId' => 'dlv_' . $idSuffix,
                'payment_id' => 'PAY_' . $idSuffix,
                'payment_status' => 'finished',
                'val_id' => 'VAL_' . $idSuffix,
                'mer_txnid' => 'ORD-' . $idSuffix,
                'MerchantTransactionId' => 'EPS_' . $idSuffix,
                'data' => ['id' => 'tx_' . $idSuffix, 'reference' => 'ORD-' . $idSuffix, 'tx_ref' => 'ORD-' . $idSuffix, 'object' => ['id' => 'pi_' . $idSuffix]],
                'meta' => ['event_name' => 'order_created'],
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
        $headers = array();
        $context = ['secret' => $secret];
        if ($gwName === 'stripe') {
            $sig = hash_hmac('sha256', $ts . '.' . $customPayload, $secret);
            $headers['Stripe-Signature'] = "t={$ts},v1={$sig}";
        } elseif ($gwName === 'razorpay') {
            $headers['X-Razorpay-Signature'] = hash_hmac('sha256', $customPayload, $secret);
            $headers['X-Razorpay-Event-Id'] = 'evt_' . $idSuffix;
        } elseif ($gwName === 'paystack') {
            $headers['X-Paystack-Signature'] = hash_hmac('sha512', $customPayload, $secret);
        } elseif ($gwName === 'flutterwave') {
            $headers['Verif-Hash'] = $secret;
        } elseif ($gwName === 'paddle') {
            $sig = hash_hmac('sha256', $ts . ':' . $customPayload, $secret);
            $headers['Paddle-Signature'] = "ts={$ts};h1={$sig}";
        } elseif ($gwName === 'lemonsqueezy') {
            $headers['X-Signature'] = hash_hmac('sha256', $customPayload, $secret);
        } elseif ($gwName === 'coinbase') {
            $headers['X-CC-Webhook-Signature'] = hash_hmac('sha256', $customPayload, $secret);
        } elseif ($gwName === 'btcpay') {
            $headers['BTCPay-Sig'] = 'sha256=' . hash_hmac('sha256', $customPayload, $secret);
        } elseif ($gwName === 'nowpayments') {
            $decoded = json_decode($customPayload, true);
            if (is_array($decoded)) {
                ksort($decoded);
                $canon = json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $headers['X-Nowpayments-Sig'] = hash_hmac('sha512', (string) $canon, $secret);
            }
        } elseif ($isFake) {
            $context['fake_bypass_signature'] = true;
        }
        return ['payload' => $customPayload, 'headers' => $headers, 'context' => $context];
    }

    public static function css(): string {
        return <<<'CSS'
#phpa-studio{display:flex;flex-direction:column;gap:14px;color:var(--text)}
#phpa-studio button{margin:0!important;display:inline-flex!important;flex-direction:row!important;align-items:center!important;justify-content:center!important;gap:5px;width:auto!important;min-width:0!important;font-family:inherit;line-height:1.2!important;transform:none!important;white-space:nowrap!important}
#phpa-studio button span{display:inline!important;white-space:nowrap!important}
.phpa-head{display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:10px;background:var(--panel);border:1px solid var(--border);border-radius:12px;padding:12px 16px}
.phpa-head h3{margin:0;font-size:1.05rem;display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.phpa-subtabs{display:flex;flex-wrap:wrap;align-items:center;gap:6px}
.phpa-subtab{padding:7px 12px!important;border-radius:8px!important;border:1px solid var(--border)!important;background:var(--panel2)!important;color:var(--text)!important;cursor:pointer;font-size:.82rem!important;font-weight:600!important}
.phpa-subtab.active{background:var(--accent)!important;color:#020617!important;border-color:var(--accent)!important}
[data-theme="light"] .phpa-subtab.active{color:#fff!important}
.phpa-view{display:none;flex-direction:column;gap:12px}
.phpa-view.active{display:flex}
.phpa-grid{display:grid;grid-template-columns:minmax(320px,1.05fr) minmax(320px,1fr);gap:14px;align-items:start}
@media(max-width:960px){.phpa-grid{grid-template-columns:1fr}}
.phpa-card{background:var(--panel);border:1px solid var(--border);border-radius:12px;padding:14px;display:flex;flex-direction:column;gap:10px}
.phpa-card h4{margin:0;font-size:.94rem;color:var(--accent)}
.phpa-row{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px}
@media(max-width:600px){.phpa-row{grid-template-columns:1fr}}
.phpa-field{display:flex;flex-direction:column;gap:4px}
.phpa-field label{font-size:.76rem;color:var(--muted);font-weight:600}
.phpa-field input,.phpa-field select,.phpa-field textarea{width:100%;box-sizing:border-box;background:var(--bg);color:var(--text);border:1px solid var(--border);border-radius:8px;padding:7px 10px;font-size:.83rem;font-family:inherit}
.phpa-field textarea{font-family:ui-monospace,SFMono-Regular,Consolas,monospace;min-height:74px;resize:vertical}
.phpa-btns{display:flex;flex-wrap:wrap;gap:8px;margin-top:4px}
.phpa-btn{padding:7px 13px;border-radius:8px;border:1px solid var(--border);background:var(--panel2);color:var(--text);cursor:pointer;font-size:.82rem;font-weight:600}
.phpa-btn.primary{background:var(--accent);border-color:var(--accent);color:#020617}
[data-theme="light"] .phpa-btn.primary{color:#fff}
.phpa-btn.ok{border-color:var(--ok);color:var(--ok)}
.phpa-btn.warn{border-color:var(--warn);color:var(--warn)}
.phpa-btn.bad{border-color:var(--bad);color:var(--bad)}
.phpa-pre{margin:0;background:var(--bg);color:var(--text);border:1px solid var(--border);border-radius:8px;padding:10px;font-family:ui-monospace,SFMono-Regular,Consolas,monospace;font-size:.78rem;line-height:1.45;overflow:auto;max-height:330px;white-space:pre-wrap;word-break:break-word}
.phpa-pills{display:flex;flex-wrap:wrap;gap:5px}
.phpa-pill{display:inline-flex;align-items:center;padding:2px 8px;border-radius:999px;font-size:.72rem;font-weight:700;background:var(--panel2);color:var(--muted);border:1px solid var(--border)}
.phpa-pill.on{color:var(--ok);border-color:rgba(16,185,129,.45);background:rgba(16,185,129,.12)}
.phpa-banner{padding:8px 11px;border-radius:8px;font-size:.8rem;border:1px solid var(--border);background:var(--panel2)}
.phpa-banner.warn{border-color:rgba(245,158,11,.55);background:rgba(245,158,11,.12);color:var(--warn)}
.phpa-cat-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:10px}
.phpa-cat-item{background:var(--panel);border:1px solid var(--border);border-radius:10px;padding:11px;display:flex;flex-direction:column;gap:7px}
.phpa-ledger-wrap{overflow:auto;background:var(--panel);border:1px solid var(--border);border-radius:10px}
.phpa-table{width:100%;border-collapse:collapse;font-size:.81rem}
.phpa-table th,.phpa-table td{padding:8px 10px;border-bottom:1px solid var(--border);text-align:left;vertical-align:middle}
.phpa-table th{background:var(--panel2);font-size:.75rem;text-transform:uppercase;color:var(--muted)}
CSS;
    }

    public static function markup(string $dataUrl = ''): string {
        $profiles = PHPA::gatewayProfiles();
        $couriers = PHPA::courierAvailable();
        $gwCount = count($profiles);
        $crCount = count($couriers);
        ob_start();
        ?>
<div id="phpa-studio" data-url="<?= htmlspecialchars($dataUrl, ENT_QUOTES, 'UTF-8') ?>">
  <div class="phpa-head">
    <div>
      <h3>PHPA Payment &amp; Courier Studio <span class="phpa-pill on"><?= $gwCount ?> Gateways</span> <span class="phpa-pill on"><?= $crCount ?> Couriers</span></h3>
      <small style="color:var(--muted)">Default runs in safe Fake Simulator mode (no keys written to disk). Switch to Sandbox or Live only when testing real merchant keys.</small>
    </div>
    <div class="phpa-subtabs">
      <button type="button" class="phpa-subtab active" data-phpa-tab="pay" onclick="PHPAStudio.tab('pay',this)">Payment Tester</button>
      <button type="button" class="phpa-subtab" data-phpa-tab="courier" onclick="PHPAStudio.tab('courier',this)">Courier Tester</button>
      <button type="button" class="phpa-subtab" data-phpa-tab="catalog" onclick="PHPAStudio.tab('catalog',this)">Catalog &amp; Matrix</button>
      <button type="button" class="phpa-subtab" data-phpa-tab="ledger" onclick="PHPAStudio.tab('ledger',this)">Sandbox Ledger (<span id="phpa-ledger-cnt"><?= count(PHPA::sandboxHistory(40)) ?></span>)</button>
    </div>
  </div>

  <section id="phpa-view-pay" class="phpa-view active">
    <div class="phpa-grid">
      <div class="phpa-card">
        <h4>Gateway Request &amp; Credentials</h4>
        <div class="phpa-row">
          <div class="phpa-field">
            <label for="phpa-gw">Gateway</label>
            <select id="phpa-gw" onchange="PHPAStudio.onGatewayChange()">
              <?php foreach ($profiles as $slug => $p): ?>
                <option value="<?= htmlspecialchars($slug, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($p['name'] . ' (' . $p['region'] . ')', ENT_QUOTES, 'UTF-8') ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="phpa-field">
            <label for="phpa-mode">Execution Mode</label>
            <select id="phpa-mode" onchange="PHPAStudio.onModeChange('pay')">
              <option value="fake">Fake Simulator (Offline / Safe Default)</option>
              <option value="sandbox">Sandbox API (Merchant Test Keys)</option>
              <option value="live">Live Production API (Guarded)</option>
            </select>
          </div>
        </div>
        <div id="phpa-gw-caps" class="phpa-pills"></div>
        <div id="phpa-live-warn-pay" class="phpa-banner warn" style="display:none">
          <label style="display:flex;align-items:center;gap:8px;cursor:pointer"><input type="checkbox" id="phpa-confirm-live-pay"> I confirm I want to send a real LIVE gateway request.</label>
        </div>
        <div class="phpa-row">
          <div class="phpa-field"><label for="phpa-amount">Amount</label><input id="phpa-amount" type="number" step="0.01" value="150.00" oninput="PHPAStudio.updateSnippets()"></div>
          <div class="phpa-field"><label for="phpa-currency">Currency</label><input id="phpa-currency" type="text" value="USD" oninput="PHPAStudio.updateSnippets()"></div>
        </div>
        <div class="phpa-row">
          <div class="phpa-field"><label for="phpa-order">Order ID</label><input id="phpa-order" type="text" value="ORD-1001" oninput="PHPAStudio.updateSnippets()"></div>
          <div class="phpa-field"><label for="phpa-txid">Transaction / Payment ID (Verify / Refund)</label><input id="phpa-txid" type="text" placeholder="Auto-filled after charge"></div>
        </div>
        <div class="phpa-row">
          <div class="phpa-field"><label for="phpa-k1" id="phpa-l1">Key 1</label><input id="phpa-k1" type="password" autocomplete="off" placeholder="Optional in Fake mode"></div>
          <div class="phpa-field"><label for="phpa-k2" id="phpa-l2">Key 2</label><input id="phpa-k2" type="password" autocomplete="off" placeholder="Optional in Fake mode"></div>
        </div>
        <div class="phpa-row">
          <div class="phpa-field"><label for="phpa-k3" id="phpa-l3">Key 3 / Webhook Secret</label><input id="phpa-k3" type="password" autocomplete="off" placeholder="Optional"></div>
          <div class="phpa-field"><label for="phpa-k4" id="phpa-l4">Key 4 (Extra)</label><input id="phpa-k4" type="password" autocomplete="off" placeholder="Optional"></div>
        </div>
        <div style="display:flex;justify-content:flex-end;margin-top:-4px">
          <label style="display:inline-flex;align-items:center;gap:6px;font-size:.76rem;color:var(--muted);cursor:pointer"><input type="checkbox" onchange="PHPAStudio.toggleKeys(this.checked)"> Show entered keys</label>
        </div>
        <div class="phpa-row">
          <div class="phpa-field">
            <label for="phpa-fake-outcome">Simulator Outcome</label>
            <select id="phpa-fake-outcome">
              <option value="paid">Paid / Succeeded</option>
              <option value="pending">Pending Verification</option>
              <option value="failed">Declined / Failed</option>
            </select>
          </div>
          <div class="phpa-field"><label for="phpa-ref-amt">Refund Amount (blank = full)</label><input id="phpa-ref-amt" type="number" step="0.01" placeholder="Optional partial"></div>
        </div>
        <div class="phpa-field">
          <label for="phpa-opts">Options JSON (email, callback_url, source_id, etc.)</label>
          <textarea id="phpa-opts">{"email":"customer@example.com","callback_url":"https://example.com/callback"}</textarea>
        </div>
        <div class="phpa-btns">
          <button type="button" class="phpa-btn primary" onclick="PHPAStudio.runPay('charge')">Charge / Create</button>
          <button type="button" class="phpa-btn ok" onclick="PHPAStudio.runPay('verify')">Verify TX</button>
          <button type="button" class="phpa-btn warn" onclick="PHPAStudio.runPay('refund')">Refund</button>
        </div>
        <hr style="border:none;border-top:1px solid var(--border);margin:4px 0">
        <h4>Webhook Signature Tester</h4>
        <div class="phpa-field">
          <label style="display:flex;align-items:center;gap:6px"><input type="checkbox" id="phpa-wh-sign" checked> Auto-generate valid HMAC signature &amp; headers for selected gateway</label>
          <textarea id="phpa-wh-payload" placeholder="Leave empty to auto-generate realistic sample event JSON"></textarea>
        </div>
        <div class="phpa-btns">
          <button type="button" class="phpa-btn" onclick="PHPAStudio.runPay('webhook')">Dispatch Test Webhook</button>
        </div>
      </div>

      <div class="phpa-card">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px">
          <h4>Response &amp; PHP Code</h4>
          <span id="phpa-pay-meta" class="phpa-pill">Ready</span>
        </div>
        <pre id="phpa-pay-out" class="phpa-pre">Select a gateway and click Charge / Create to test.</pre>
        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px">
          <small style="color:var(--muted)">Ready-to-paste PHP snippet</small>
          <button type="button" class="phpa-btn" onclick="PHPAStudio.copy('phpa-pay-php')">Copy PHP</button>
        </div>
        <pre id="phpa-pay-php" class="phpa-pre"></pre>
      </div>
    </div>
  </section>

  <section id="phpa-view-courier" class="phpa-view">
    <div class="phpa-grid">
      <div class="phpa-card">
        <h4>Courier Shipment &amp; Tracking Tester</h4>
        <div class="phpa-row">
          <div class="phpa-field">
            <label for="phpa-cr">Courier</label>
            <select id="phpa-cr" onchange="PHPAStudio.onCourierChange()">
              <?php foreach ($couriers as $cSlug => $cInfo): ?>
                <option value="<?= htmlspecialchars((string) $cSlug, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($cInfo['name'] . ' (' . $cInfo['region'] . ')', ENT_QUOTES, 'UTF-8') ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="phpa-field">
            <label for="phpa-cr-mode">Mode</label>
            <select id="phpa-cr-mode" onchange="PHPAStudio.onModeChange('courier')">
              <option value="fake">Fake Simulator (Offline / Safe Default)</option>
              <option value="sandbox">Sandbox API</option>
              <option value="live">Live API (Guarded)</option>
            </select>
          </div>
        </div>
        <div id="phpa-cr-caps" class="phpa-pills"></div>
        <div id="phpa-live-warn-courier" class="phpa-banner warn" style="display:none">
          <label style="display:flex;align-items:center;gap:8px;cursor:pointer"><input type="checkbox" id="phpa-confirm-live-cr"> I confirm I want to send a real LIVE courier API request.</label>
        </div>
        <div class="phpa-row">
          <div class="phpa-field"><label for="phpa-cr-k1">Key 1 (API Key / Client ID)</label><input id="phpa-cr-k1" type="password" autocomplete="off"></div>
          <div class="phpa-field"><label for="phpa-cr-k2">Key 2 (Secret / Password)</label><input id="phpa-cr-k2" type="password" autocomplete="off"></div>
          <div class="phpa-field"><label for="phpa-cr-k3">Key 3 (User ID / Username)</label><input id="phpa-cr-k3" type="password" autocomplete="off" placeholder="Pathao / eCourier optional"></div>
          <div class="phpa-field"><label for="phpa-cr-k4">Key 4 (Password / Store ID)</label><input id="phpa-cr-k4" type="password" autocomplete="off" placeholder="Optional"></div>
        </div>
        <div class="phpa-row">
          <div class="phpa-field"><label for="phpa-cr-track">Tracking / Consignment ID</label><input id="phpa-cr-track" type="text" placeholder="Auto-filled on Create"></div>
          <div class="phpa-field" style="justify-content:end"><label style="display:flex;align-items:center;gap:6px"><input type="checkbox" id="phpa-cr-adv" checked> Advance simulated status on Track</label></div>
        </div>
        <div class="phpa-field">
          <label for="phpa-cr-payload">Shipment / Rate JSON Payload</label>
          <textarea id="phpa-cr-payload">{"recipient_name":"Rahim Ahmed","recipient_phone":"01700000000","recipient_address":"Dhanmondi, Dhaka","recipient_city":"Dhaka","weight":1.5,"cod_amount":850}</textarea>
        </div>
        <div class="phpa-btns">
          <button type="button" class="phpa-btn primary" onclick="PHPAStudio.runCourier('create')">Create Parcel</button>
          <button type="button" class="phpa-btn ok" onclick="PHPAStudio.runCourier('track')">Track</button>
          <button type="button" class="phpa-btn" onclick="PHPAStudio.runCourier('rate')">Rate Quote</button>
          <button type="button" class="phpa-btn" onclick="PHPAStudio.runCourier('label')">Label</button>
          <button type="button" class="phpa-btn bad" onclick="PHPAStudio.runCourier('cancel')">Cancel</button>
        </div>
      </div>

      <div class="phpa-card">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px">
          <h4>Courier Result &amp; Code</h4>
          <span id="phpa-cr-meta" class="phpa-pill">Ready</span>
        </div>
        <pre id="phpa-cr-out" class="phpa-pre">Choose a courier and click Create Parcel to test.</pre>
        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px">
          <small style="color:var(--muted)">Ready-to-paste PHP snippet</small>
          <button type="button" class="phpa-btn" onclick="PHPAStudio.copy('phpa-cr-php')">Copy PHP</button>
        </div>
        <pre id="phpa-cr-php" class="phpa-pre"></pre>
      </div>
    </div>
  </section>

  <section id="phpa-view-catalog" class="phpa-view">
    <div class="phpa-card">
      <div class="phpa-row">
        <div class="phpa-field"><label for="phpa-cat-q">Search Gateways &amp; Couriers</label><input id="phpa-cat-q" type="search" placeholder="Filter by name (stripe, bkash, redx, dhl...)" oninput="PHPAStudio.renderCatalog()"></div>
        <div class="phpa-field">
          <label for="phpa-cat-reg">Region / Group Filter</label>
          <select id="phpa-cat-reg" onchange="PHPAStudio.renderCatalog()">
            <option value="ALL">All Gateways &amp; Couriers</option>
            <option value="BD">Bangladesh (BD)</option>
            <option value="GLOBAL">Global / International</option>
            <option value="CRYPTO">Crypto Gateways</option>
          </select>
        </div>
      </div>
    </div>
    <h4 style="margin:2px 0">Payment Gateways (<span id="phpa-cat-gw-cnt"><?= $gwCount ?></span>)</h4>
    <div id="phpa-cat-gws" class="phpa-cat-grid"></div>
    <h4 style="margin:6px 0 2px">Couriers (<span id="phpa-cat-cr-cnt"><?= $crCount ?></span>)</h4>
    <div id="phpa-cat-crs" class="phpa-cat-grid"></div>
  </section>

  <section id="phpa-view-ledger" class="phpa-view">
    <div class="phpa-card" style="flex-direction:row;justify-content:space-between;align-items:center;flex-wrap:wrap">
      <div>
        <h4 style="margin:0">Local Sandbox Ledger (PHLS)</h4>
        <small style="color:var(--muted)">Records from Fake Simulator &amp; Sandbox API tests are persisted locally in PHLS (credentials &amp; live calls are never stored).</small>
      </div>
      <div class="phpa-btns" style="margin:0">
        <button type="button" class="phpa-btn" onclick="PHPAStudio.refreshCatalog()">Refresh</button>
        <button type="button" class="phpa-btn bad" onclick="PHPAStudio.clearLedger()">Clear Ledger</button>
      </div>
    </div>
    <div class="phpa-ledger-wrap">
      <table class="phpa-table">
        <thead><tr><th>Type / Mode</th><th>Provider</th><th>Reference / Tracking</th><th>Order / Recipient</th><th>Amount / Status</th><th>Actions</th></tr></thead>
        <tbody id="phpa-ledger-body"></tbody>
      </table>
    </div>
  </section>
</div>
        <?php
        return (string) ob_get_clean();
    }

    public static function script(string $dataUrl = ''): string {
        $gatewaysJson = json_encode(PHPA::gatewayProfiles(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
        $couriersJson = json_encode(PHPA::courierAvailable(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
        $ledgerJson = json_encode(PHPA::sandboxHistory(40), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
        return <<<JS
<script>
window.PHPAStudio = (function(){
  var DATA_URL = (document.getElementById('phpa-studio') || {}).getAttribute ? (document.getElementById('phpa-studio').getAttribute('data-url') || '') : '';
  var GATEWAYS = {$gatewaysJson};
  var COURIERS = {$couriersJson};
  var LEDGER = {$ledgerJson};
  function esc(s){ return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;'); }
  function csrfHdr(){ var c=document.querySelector('meta[name="csrf-token"]'); return c&&c.content ? {'X-CSRF-Token':c.content} : {}; }
  async function post(params){
    var body = new URLSearchParams(params);
    var res = await fetch(DATA_URL || window.location.pathname, {
      method: 'POST',
      headers: Object.assign({'Content-Type':'application/x-www-form-urlencoded'}, csrfHdr()),
      body: body.toString()
    });
    return await res.json();
  }
  function tab(name, btn){
    document.querySelectorAll('#phpa-studio .phpa-subtab').forEach(function(b){ b.classList.remove('active'); });
    document.querySelectorAll('#phpa-studio .phpa-view').forEach(function(v){ v.classList.remove('active'); });
    if(btn) btn.classList.add('active');
    else { var b=document.querySelector('#phpa-studio .phpa-subtab[data-phpa-tab="'+name+'"]'); if(b)b.classList.add('active'); }
    var v=document.getElementById('phpa-view-'+name); if(v) v.classList.add('active');
    if(name==='catalog') renderCatalog();
    if(name==='ledger') renderLedger();
  }
  function onModeChange(which){
    if(which==='pay'){
      var m=document.getElementById('phpa-mode').value;
      document.getElementById('phpa-live-warn-pay').style.display=(m==='live')?'block':'none';
    } else {
      var m2=document.getElementById('phpa-cr-mode').value;
      document.getElementById('phpa-live-warn-courier').style.display=(m2==='live')?'block':'none';
    }
    updateSnippets();
  }
  function onGatewayChange(){
    var slug=document.getElementById('phpa-gw').value;
    var p=GATEWAYS[slug]||{capabilities:{},keys:[]};
    var capsEl=document.getElementById('phpa-gw-caps');
    capsEl.innerHTML=['charge','verify','refund','webhook','sandbox','fake'].map(function(k){
      return '<span class="phpa-pill '+(p.capabilities&&p.capabilities[k]?'on':'')+'">'+esc(k.toUpperCase())+'</span>';
    }).join('');
    var labels=p.keys||[];
    for(var i=1;i<=4;i++){
      var el=document.getElementById('phpa-l'+i);
      var inp=document.getElementById('phpa-k'+i);
      if(el) el.textContent = labels[i-1] ? ('Key '+i+': '+labels[i-1]) : ('Key '+i+' (Optional)');
      if(inp){
        if(slug==='eps' && i===4) inp.placeholder='MerchantID|StoreID (e.g. merchant-uuid|store-uuid)';
        else inp.placeholder = labels[i-1] ? labels[i-1] : (i<=2 ? 'Optional in Fake mode' : 'Optional');
      }
    }
    var curEl=document.getElementById('phpa-currency');
    if(curEl && p.region==='BD') curEl.value='BDT';
    else if(curEl && curEl.value==='BDT' && p.region!=='BD') curEl.value='USD';
    updateSnippets();
  }
  function toggleKeys(show){
    ['phpa-k1','phpa-k2','phpa-k3','phpa-k4','phpa-cr-k1','phpa-cr-k2','phpa-cr-k3','phpa-cr-k4'].forEach(function(id){
      var el=document.getElementById(id);
      if(el) el.type = show ? 'text' : 'password';
    });
  }
  function onCourierChange(){
    var slug=document.getElementById('phpa-cr').value;
    var c=COURIERS[slug]||{capabilities:{}};
    var capsEl=document.getElementById('phpa-cr-caps');
    capsEl.innerHTML=Object.keys(c.capabilities||{}).map(function(k){
      return '<span class="phpa-pill '+(c.capabilities[k]?'on':'')+'">'+esc(k.toUpperCase())+'</span>';
    }).join('');
    updateSnippets();
  }
  function updateSnippets(){
    var gw=document.getElementById('phpa-gw').value;
    var p=GATEWAYS[gw]||{keys:[]};
    var mode=document.getElementById('phpa-mode').value;
    var amt=document.getElementById('phpa-amount').value||'150.00';
    var cur=document.getElementById('phpa-currency').value||'USD';
    var ord=document.getElementById('phpa-order').value||'ORD-1001';
    var modeCall = mode==='fake' ? '->fake()' : (mode==='sandbox' ? '->sandbox(true)' : '->sandbox(false)');
    var keyBlock = '';
    if(mode!=='fake'){
      if(gw==='eps'){
        keyBlock = "\$gateway->setKeys('USER_NAME', 'PASSWORD', 'HASH_KEY');\\n\$gateway->setIds('MERCHANT_ID', 'STORE_ID'); // or pass 'MERCHANT_ID|STORE_ID' as 4th arg\\n";
      } else {
        var ks = (p.keys&&p.keys.length) ? p.keys : ['KEY1', 'KEY2', 'WEBHOOK_SECRET'];
        var args = ks.map(function(lbl, idx){ return "'" + (lbl ? lbl.toUpperCase().replace(/[^A-Z0-9]+/g,'_').replace(/^_|_$/g,'') : ('KEY'+(idx+1))) + "'"; });
        keyBlock = "\$gateway->setKeys(" + args.join(', ') + ");\\n";
      }
    }
    var optsPhp = gw==='eps'
      ? "['email' => 'customer@example.com', 'callback_url' => 'https://example.com/callback']"
      : "['email' => 'customer@example.com']";
    document.getElementById('phpa-pay-php').textContent =
      "\$gateway = PHPA::"+gw+"()"+modeCall+";\\n"+
      keyBlock+
      "\$res = \$gateway->charge("+amt+", '"+cur+"', '"+ord+"', "+optsPhp+");\\n"+
      "if (\$res['success']) { \$verify = \$gateway->verify(\$res['transaction_id']); }";

    var cr=document.getElementById('phpa-cr').value;
    var crm=document.getElementById('phpa-cr-mode').value;
    var crmCall = crm==='fake' ? '->fake()' : (crm==='sandbox' ? '->sandbox(true)' : '->sandbox(false)');
    document.getElementById('phpa-cr-php').textContent =
      "\$courier = PHPA::courier('"+cr+"')"+crmCall+";\\n"+
      (crm!=='fake' ? "\$courier->setKeys('API_KEY', 'SECRET_KEY');\\n" : '')+
      "\$parcel = \$courier->create(['recipient_name' => 'Rahim', 'recipient_phone' => '01700000000', 'cod_amount' => 850]);\\n"+
      "\$track = \$courier->track(\$parcel['tracking_id']);";
  }
  async function runPay(op){
    var mode=document.getElementById('phpa-mode').value;
    var meta=document.getElementById('phpa-pay-meta');
    meta.textContent='Running...';
    try{
      var data=await post({
        action:'phpa_pay_test',
        gateway:document.getElementById('phpa-gw').value,
        operation:op,
        mode:mode,
        confirm_live:document.getElementById('phpa-confirm-live-pay').checked?'1':'',
        amount:document.getElementById('phpa-amount').value,
        currency:document.getElementById('phpa-currency').value,
        order_id:document.getElementById('phpa-order').value,
        transaction_id:document.getElementById('phpa-txid').value,
        refund_amount:document.getElementById('phpa-ref-amt').value,
        fake_outcome:document.getElementById('phpa-fake-outcome').value,
        key1:document.getElementById('phpa-k1').value,
        key2:document.getElementById('phpa-k2').value,
        key3:document.getElementById('phpa-k3').value,
        key4:document.getElementById('phpa-k4').value,
        options_json:document.getElementById('phpa-opts').value,
        webhook_auto_sign:document.getElementById('phpa-wh-sign').checked?'1':'',
        webhook_payload:document.getElementById('phpa-wh-payload').value
      });
      if(data.error){ meta.textContent='Error'; document.getElementById('phpa-pay-out').textContent=JSON.stringify(data,null,2); return; }
      meta.textContent=(data.result&&data.result.success?'PASS':'FAIL')+' · '+data.elapsed_ms+'ms';
      if(data.result&&data.result.transaction_id){ document.getElementById('phpa-txid').value=data.result.transaction_id; }
      if(Array.isArray(data.ledger)){ LEDGER=data.ledger; renderLedger(); }
      document.getElementById('phpa-pay-out').textContent=JSON.stringify(data.result,null,2);
    }catch(e){ meta.textContent='Failed'; document.getElementById('phpa-pay-out').textContent=String(e); }
  }
  async function runCourier(op){
    var mode=document.getElementById('phpa-cr-mode').value;
    var meta=document.getElementById('phpa-cr-meta');
    meta.textContent='Running...';
    try{
      var data=await post({
        action:'phpa_courier_test',
        courier:document.getElementById('phpa-cr').value,
        operation:op,
        mode:mode,
        confirm_live:document.getElementById('phpa-confirm-live-cr').checked?'1':'',
        key1:document.getElementById('phpa-cr-k1').value,
        key2:document.getElementById('phpa-cr-k2').value,
        key3:(document.getElementById('phpa-cr-k3')||{}).value||'',
        key4:(document.getElementById('phpa-cr-k4')||{}).value||'',
        tracking_id:document.getElementById('phpa-cr-track').value,
        advance_status:document.getElementById('phpa-cr-adv').checked?'1':'',
        payload_json:document.getElementById('phpa-cr-payload').value
      });
      if(data.error){ meta.textContent='Error'; document.getElementById('phpa-cr-out').textContent=JSON.stringify(data,null,2); return; }
      meta.textContent=(data.result&&data.result.success?'PASS':'FAIL')+' · '+data.elapsed_ms+'ms';
      if(data.result&&data.result.tracking_id){ document.getElementById('phpa-cr-track').value=data.result.tracking_id; }
      if(Array.isArray(data.ledger)){ LEDGER=data.ledger; renderLedger(); }
      document.getElementById('phpa-cr-out').textContent=JSON.stringify(data.result,null,2);
    }catch(e){ meta.textContent='Failed'; document.getElementById('phpa-cr-out').textContent=String(e); }
  }
  function renderCatalog(){
    var q=(document.getElementById('phpa-cat-q').value||'').trim().toLowerCase();
    var reg=document.getElementById('phpa-cat-reg').value||'ALL';
    var gwArr=Object.keys(GATEWAYS).map(function(k){ return GATEWAYS[k]; }).filter(function(g){
      var okReg=(reg==='ALL')||(g.region===reg);
      var okQ=!q||g.name.toLowerCase().indexOf(q)>=0||g.slug.indexOf(q)>=0;
      return okReg&&okQ;
    });
    document.getElementById('phpa-cat-gw-cnt').textContent=String(gwArr.length);
    document.getElementById('phpa-cat-gws').innerHTML=gwArr.map(function(g){
      var pills=['charge','verify','refund','webhook','sandbox'].map(function(k){
        return '<span class="phpa-pill '+(g.capabilities&&g.capabilities[k]?'on':'')+'">'+k+'</span>';
      }).join('');
      return '<div class="phpa-cat-item"><div style="display:flex;justify-content:space-between;align-items:center"><strong>'+esc(g.name)+'</strong><span class="phpa-pill">'+esc(g.region)+'</span></div><div class="phpa-pills">'+pills+'</div><button type="button" class="phpa-btn" onclick="PHPAStudio.pickGateway(\''+esc(g.slug)+'\')">Load in Tester</button></div>';
    }).join('');

    var crArr=Object.keys(COURIERS).map(function(k){ return Object.assign({slug:k}, COURIERS[k]); }).filter(function(c){
      var r=(c.region==='BD')?'BD':'GLOBAL';
      var okReg=(reg==='ALL')||(reg!=='CRYPTO'&&r===reg);
      var okQ=!q||c.name.toLowerCase().indexOf(q)>=0||c.slug.indexOf(q)>=0;
      return okReg&&okQ;
    });
    document.getElementById('phpa-cat-cr-cnt').textContent=String(crArr.length);
    document.getElementById('phpa-cat-crs').innerHTML=crArr.map(function(c){
      var pills=Object.keys(c.capabilities||{}).filter(function(k){return c.capabilities[k];}).map(function(k){
        return '<span class="phpa-pill on">'+esc(k)+'</span>';
      }).join('');
      var cfg=c.requires_endpoint_configuration?'<span class="phpa-pill">Contract Config</span>':'';
      return '<div class="phpa-cat-item"><div style="display:flex;justify-content:space-between;align-items:center"><strong>'+esc(c.name)+'</strong><span class="phpa-pill">'+esc(c.region)+'</span></div><div class="phpa-pills">'+pills+cfg+'</div><button type="button" class="phpa-btn" onclick="PHPAStudio.pickCourier(\''+esc(c.slug)+'\')">Load in Tester</button></div>';
    }).join('');
  }
  function renderLedger(){
    var tbody=document.getElementById('phpa-ledger-body');
    var cntEl=document.getElementById('phpa-ledger-cnt');
    if(cntEl) cntEl.textContent=String(Array.isArray(LEDGER)?LEDGER.length:0);
    if(!tbody) return;
    if(!LEDGER.length){ tbody.innerHTML='<tr><td colspan="6" style="color:var(--muted);text-align:center;padding:18px">No test entries yet. Run any Payment or Courier test in Fake or Sandbox mode.</td></tr>'; return; }
    tbody.innerHTML=LEDGER.map(function(r){
      var isPay=r.kind==='payment';
      var ref=isPay?(r.transaction_id||''):(r.tracking_id||'');
      var prov=isPay?(r.gateway||''):(r.courier||'');
      var mod=(r.mode||'fake').toUpperCase();
      var op=r.operation?(' · '+String(r.operation).toUpperCase()):'';
      var info=isPay?(r.order_id||''):(r.recipient||'');
      var st=r.status||'';
      var amt=isPay?((r.amount!=null?(r.amount+' '+(r.currency||'')):'')+(st?(' · '+st):'')):((r.city?r.city+' · ':'')+st);
      if(r.error) amt += ' — '+String(r.error).slice(0,80);
      var modePill = '<span class="phpa-pill '+(r.ok===false?'':'on')+'">'+esc(mod+op)+'</span>';
      var rm = r.mode==='sandbox'?'sandbox':'fake';
      var act=isPay
        ? '<button type="button" class="phpa-btn" onclick="PHPAStudio.quickVerify(\''+esc(prov)+'\',\''+esc(ref)+'\',\''+esc(rm)+'\')">Verify</button> <button type="button" class="phpa-btn warn" onclick="PHPAStudio.quickRefund(\''+esc(prov)+'\',\''+esc(ref)+'\',\''+esc(rm)+'\')">Refund</button>'
        : '<button type="button" class="phpa-btn" onclick="PHPAStudio.quickTrack(\''+esc(prov)+'\',\''+esc(ref)+'\',\''+esc(rm)+'\')">Track</button>';
      return '<tr><td><span class="phpa-pill">'+(isPay?'PAY':'COURIER')+'</span> '+modePill+'</td><td><strong>'+esc(prov)+'</strong></td><td><code>'+esc(ref)+'</code></td><td>'+esc(info)+'</td><td>'+esc(amt)+'</td><td>'+act+'</td></tr>';
    }).join('');
  }
  async function refreshCatalog(){
    var d=await post({action:'phpa_catalog'});
    if(d.ledger){ LEDGER=d.ledger; renderLedger(); }
  }
  async function clearLedger(){
    await post({action:'phpa_ledger_clear'});
    LEDGER=[]; renderLedger();
  }
  function pickGateway(slug){
    document.getElementById('phpa-gw').value=slug;
    onGatewayChange();
    tab('pay');
  }
  function pickCourier(slug){
    document.getElementById('phpa-cr').value=slug;
    onCourierChange();
    tab('courier');
  }
  function quickVerify(gw, tx, rm){ pickGateway(gw); document.getElementById('phpa-mode').value=rm||'fake'; document.getElementById('phpa-txid').value=tx; runPay('verify'); }
  function quickRefund(gw, tx, rm){ pickGateway(gw); document.getElementById('phpa-mode').value=rm||'fake'; document.getElementById('phpa-txid').value=tx; runPay('refund'); }
  function quickTrack(cr, trk, rm){ pickCourier(cr); document.getElementById('phpa-cr-mode').value=rm||'fake'; document.getElementById('phpa-cr-track').value=trk; runCourier('track'); }
  function copy(id){
    var el=document.getElementById(id);
    if(el&&navigator.clipboard) navigator.clipboard.writeText(el.textContent||'').catch(function(){});
  }
  onGatewayChange();
  onCourierChange();
  renderCatalog();
  renderLedger();
  window.addEventListener('phpa:open', function(){ refreshCatalog(); });
  return {tab:tab,onModeChange:onModeChange,onGatewayChange:onGatewayChange,onCourierChange:onCourierChange,toggleKeys:toggleKeys,updateSnippets:updateSnippets,runPay:runPay,runCourier:runCourier,renderCatalog:renderCatalog,refreshCatalog:refreshCatalog,clearLedger:clearLedger,pickGateway:pickGateway,pickCourier:pickCourier,quickVerify:quickVerify,quickRefund:quickRefund,quickTrack:quickTrack,copy:copy};
})();
</script>
JS;
    }
}

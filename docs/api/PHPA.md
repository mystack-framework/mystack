# PHPA API

Source: `library/PHPA.php`  
SHA-256: `23b147d856bbe41008add80888203a0ce3d6d38dd55531bac0ba4693794e8c17`

Classes: `PHPAGatewayInterface`, `PHPA_BaseGateway`, `PHPACourierInterface`, `PHPA_Courier`, `PHPA`, `PHPA_Stripe`, `PHPA_Paypal`, `PHPA_Razorpay`, `PHPA_Braintree`, `PHPA_Authorize`, `PHPA_Twocheckout`, `PHPA_Payoneer`, `PHPA_Square`, `PHPA_Adyen`, `PHPA_Mollie`, `PHPA_Paystack`, `PHPA_Flutterwave`, `PHPA_Paddle`, `PHPA_Lemonsqueezy`, `PHPA_Coinbase`, `PHPA_Binance`, `PHPA_Coinpayments`, `PHPA_Bitpay`, `PHPA_Nowpayments`, `PHPA_Cryptocom`, `PHPA_Coingate`, `PHPA_Trustwallet`, `PHPA_Btcpay`, `PHPA_Metamask`, `PHPA_Bkash`, `PHPA_Nagad`, `PHPA_Rocket`, `PHPA_Sslcommerz`, `PHPA_Aamarpay`, `PHPA_Surjopay`, `PHPA_Portwallet`, `PHPA_Upay`, `PHPA_Shurjomukhi`, `PHPA_Nexuspay`, `PHPA_Eps`, `PHPA_Studio`

## Public methods

### `setKeys(string $key1, string $key2 = '', string $key3 = '', string $key4 = ''): self`

See executable source and call sites for the behavioral contract.

### `setLogic(?callable $chargeCallback = null, ?callable $verifyCallback = null): self`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `setLogic(?callable $chargeCallback = null, ?callable $verifyCallback = null): self`

See executable source and call sites for the behavioral contract.

### `setRefundLogic(?callable $callback): self`

See executable source and call sites for the behavioral contract.

### `setWebhookLogic(?callable $callback): self`

See executable source and call sites for the behavioral contract.

### `setTransport(?callable $callback): self`

Injectable transport for deterministic tests and private gateway adapters.

### `timeout(int $seconds, ?int $connectSeconds = null): self`

See executable source and call sites for the behavioral contract.

### `expect(string $orderId, ?float $amount = null, ?string $currency = null): self`

See executable source and call sites for the behavioral contract.

### `setKeys(string $key1, string $key2 = '', string $key3 = '', string $key4 = ''): self`

See executable source and call sites for the behavioral contract.

### `sandbox(bool $status = true): self`

See executable source and call sites for the behavioral contract.

### `fake(bool|array $config = true): self`

Enables built-in local simulator mode for key-free offline/sandbox testing.

### `isFake(): bool`

See executable source and call sites for the behavioral contract.

### `capabilities(): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `webhook(string $payload, array $headers = [], array $context = []): array`

See executable source and call sites for the behavioral contract.

### `setKeys(string $key1, string $key2 = '', string $key3 = '', string $key4 = ''): self`

See executable source and call sites for the behavioral contract.

### `configure(array $options): self`

See executable source and call sites for the behavioral contract.

### `sandbox(bool $status = true): self`

See executable source and call sites for the behavioral contract.

### `setTransport(?callable $callback): self`

See executable source and call sites for the behavioral contract.

### `create(array $shipment): array`

See executable source and call sites for the behavioral contract.

### `track(string $trackingId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `rate(array $shipment): array`

See executable source and call sites for the behavioral contract.

### `cancel(string $trackingId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `label(string $trackingId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `pickup(array $pickup): array`

See executable source and call sites for the behavioral contract.

### `call(string $operation, array $payload = [], array $options = []): array`

See executable source and call sites for the behavioral contract.

### `capabilities(): array`

See executable source and call sites for the behavioral contract.

### `__construct(array $profile)`

See executable source and call sites for the behavioral contract.

### `fake(bool|array $config = true): self`

See executable source and call sites for the behavioral contract.

### `isFake(): bool`

See executable source and call sites for the behavioral contract.

### `setKeys(string $key1, string $key2 = '', string $key3 = '', string $key4 = ''): self`

See executable source and call sites for the behavioral contract.

### `configure(array $options): self`

See executable source and call sites for the behavioral contract.

### `sandbox(bool $status = true): self`

See executable source and call sites for the behavioral contract.

### `setTransport(?callable $callback): self`

See executable source and call sites for the behavioral contract.

### `profile(): array`

See executable source and call sites for the behavioral contract.

### `name(): string`

See executable source and call sites for the behavioral contract.

### `capabilities(): array`

See executable source and call sites for the behavioral contract.

### `create(array $shipment): array`

See executable source and call sites for the behavioral contract.

### `track(string $trackingId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `rate(array $shipment): array`

See executable source and call sites for the behavioral contract.

### `cancel(string $trackingId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `label(string $trackingId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `pickup(array $pickup): array`

See executable source and call sites for the behavioral contract.

### `call(string $operation, array $payload = [], array $options = []): array`

See executable source and call sites for the behavioral contract.

### `static fake(bool $enabled = true): void`

See executable source and call sites for the behavioral contract.

### `static isFake(): bool`

See executable source and call sites for the behavioral contract.

### `static recordSandboxEntry(string $kind, string $id, array $record): void`

See executable source and call sites for the behavioral contract.

### `static findSandboxEntry(string $kind, string $id): ?array`

See executable source and call sites for the behavioral contract.

### `static sandboxHistory(int $limit = 30): array`

See executable source and call sites for the behavioral contract.

### `static clearSandboxHistory(): bool`

See executable source and call sites for the behavioral contract.

### `static gateway(string $name): PHPAGatewayInterface`

See executable source and call sites for the behavioral contract.

### `static charge(float $amount, string $currency, string|PHPAGatewayInterface $gateway, string $orderId = '', array $options = []): array`

See executable source and call sites for the behavioral contract.

### `static verify(string|PHPAGatewayInterface $gateway, string $transactionId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `static refund(string|PHPAGatewayInterface $gateway, string $transactionId, ?float $amount = null, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `static handleWebhook(string|PHPAGatewayInterface $gateway, string $payload, array $headers = [], array $context = []): array`

See executable source and call sites for the behavioral contract.

### `static gatewayProfiles(): array`

See executable source and call sites for the behavioral contract.

### `static studioHandler(array $input = []): array`

See executable source and call sites for the behavioral contract.

### `static studioMarkup(string $dataUrl = ''): string`

See executable source and call sites for the behavioral contract.

### `static studioCss(): string`

See executable source and call sites for the behavioral contract.

### `static studioScript(string $dataUrl = ''): string`

See executable source and call sites for the behavioral contract.

### `static courier(string $name): PHPACourierInterface`

See executable source and call sites for the behavioral contract.

### `static extendCourier(string $name, callable $factory): void`

See executable source and call sites for the behavioral contract.

### `static courierAvailable(?string $region = null): array`

See executable source and call sites for the behavioral contract.

### `static courierProfile(string $name): array`

See executable source and call sites for the behavioral contract.

### `static extend(string $name, string $className): void`

See executable source and call sites for the behavioral contract.

### `static available(): array`

See executable source and call sites for the behavioral contract.

### `static gatewayCapabilities(string $name): array`

See executable source and call sites for the behavioral contract.

### `static __callStatic($name, $arguments): PHPAGatewayInterface`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `webhook(string $payload, array $headers = [], array $context = []): array`

See executable source and call sites for the behavioral contract.

### `capabilities(): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `capture(string $orderId): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `verifySignature(string $orderId, string $paymentId, string $signature): bool`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `webhook(string $payload, array $headers = [], array $context = []): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `webhook(string $payload, array $headers = [], array $context = []): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `webhook(string $payload, array $headers = [], array $context = []): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `webhook(string $payload, array $headers = [], array $context = []): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `webhook(string $payload, array $headers = [], array $context = []): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `webhook(string $payload, array $headers = [], array $context = []): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `webhook(string $payload, array $headers = [], array $context = []): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `webhook(string $payload, array $headers = [], array $context = []): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `webhook(string $payload, array $headers = [], array $context = []): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `webhook(string $payload, array $headers = [], array $context = []): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $paymentId): array`

See executable source and call sites for the behavioral contract.

### `execute(string $paymentId): array`

See executable source and call sites for the behavioral contract.

### `refundPayment(string $paymentId, string $trxId, float $amount, string $sku = 'refund', string $reason = 'Customer refund'): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $paymentRefId): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `webhook(string $payload, array $headers = [], array $context = []): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `webhook(string $payload, array $headers = [], array $context = []): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `setIds(string $merchantId, string $storeId): self`

See executable source and call sites for the behavioral contract.

### `setBaseUrl(string $baseUrl): self`

See executable source and call sites for the behavioral contract.

### `charge(float $amount, string $currency, string $orderId, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `verify(string $transactionId): array`

See executable source and call sites for the behavioral contract.

### `webhook(string $payload, array $headers = [], array $context = []): array`

See executable source and call sites for the behavioral contract.

### `refund(string $transactionId, ?float $amount = null): array`

See executable source and call sites for the behavioral contract.

### `static handle(array $input): array`

See executable source and call sites for the behavioral contract.

### `static css(): string`

See executable source and call sites for the behavioral contract.

### `static markup(string $dataUrl = ''): string`

See executable source and call sites for the behavioral contract.

### `static script(string $dataUrl = ''): string`

See executable source and call sites for the behavioral contract.


Generated by `mystack docs:build`; do not hand-edit.

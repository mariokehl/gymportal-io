<?php

namespace App\Services;

use App\Jobs\CreateMollieMandate;
use App\Models\FraudCheck;
use App\Models\Gym;
use App\Models\Member;
use App\Models\Payment;
use App\Models\PaymentMethod;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mollie\Api\Exceptions\ApiException;
use Mollie\Api\MollieApiClient;
use Mollie\Api\Resources\Chargeback as MollieChargeback;
use Mollie\Api\Resources\ChargebackCollection;
use Mollie\Api\Resources\Customer;
use Mollie\Api\Resources\Mandate;
use Mollie\Api\Resources\MethodCollection;
use Mollie\Api\Resources\Payment as MolliePayment;
use Mollie\Api\Resources\PaymentLink as MolliePaymentLink;
use Mollie\Api\Resources\Refund as MollieRefund;
use Mollie\Api\Resources\RefundCollection;
use Mollie\Api\Types\MandateMethod;

class MollieService
{
    private const MOLLIE_DESCRIPTION_MAX_LENGTH = 255;

    /** No fee when the chargeback cannot be classified (method or reason code unknown). */
    public const CHARGEBACK_FEE_UNKNOWN = 0.00;

    /** SEPA direct debit reversed by the account holder (reason code MD06). */
    public const CHARGEBACK_FEE_DIRECTDEBIT_REVERSAL = 10.00;

    /** Any other failed SEPA direct debit (e.g. AM04, AC01, MS03). */
    public const CHARGEBACK_FEE_DIRECTDEBIT_FAILED = 0.95;

    /** Disputed credit card payment. */
    public const CHARGEBACK_FEE_CREDITCARD = 25.00;

    /** SEPA reason code for a refund requested by the account holder. */
    public const SEPA_REASON_CODE_REVERSAL = 'MD06';

    protected $client;

    public function __construct()
    {
        $this->client = new MollieApiClient;
    }

    /**
     * Check if Mollie is configured for the gym
     */
    public function isConfigured(Gym $gym): bool
    {
        $config = $gym->mollie_config;

        return $config &&
               isset($config['api_key']) &&
               isset($config['enabled_methods']) &&
               count($config['enabled_methods']) > 0;
    }

    /**
     * Get the Mollie configuration for a gym
     */
    public function getConfig(Gym $gym): array
    {
        return $gym->mollie_config ?? [];
    }

    /**
     * Initialize Mollie client for a gym
     */
    public function initializeClient(Gym $gym): MollieApiClient
    {
        $config = $this->getConfig($gym);

        if (! isset($config['api_key'])) {
            throw new Exception('Mollie API-Schlüssel nicht konfiguriert');
        }

        $this->client->setApiKey($config['api_key']);

        return $this->client;
    }

    /**
     * Validate OAuth token and check required permissions
     */
    public function validateOAuthToken(string $oauthToken): array
    {
        $requiredPermissions = [
            'payment-links.read',
            'webhooks.read',
            'webhooks.write',
        ];

        try {
            // Initialize Mollie client with OAuth token
            $this->client->setAccessToken($oauthToken);

            // Get permissions for the current token
            $permissions = $this->client->permissions->list();
            $availablePermissions = [];

            foreach ($permissions as $permission) {
                if ($permission->granted) {
                    $availablePermissions[] = $permission->id;
                }
            }

            // Check if all required permissions are available
            $missingPermissions = array_diff($requiredPermissions, $availablePermissions);

            if (! empty($missingPermissions)) {
                return [
                    'valid' => false,
                    'message' => 'Fehlende Berechtigungen: '.implode(', ', $missingPermissions),
                    'missing_permissions' => $missingPermissions,
                    'available_permissions' => $availablePermissions,
                ];
            }

            return [
                'valid' => true,
                'message' => 'Token ist gültig und hat alle erforderlichen Berechtigungen',
                'permissions' => $availablePermissions,
            ];

        } catch (ApiException $e) {
            return [
                'valid' => false,
                'message' => 'API-Fehler bei Token-Validierung: '.$e->getMessage(),
            ];
        } catch (Exception $e) {
            return [
                'valid' => false,
                'message' => 'Unerwarteter Fehler bei Token-Validierung: '.$e->getMessage(),
            ];
        }
    }

    /**
     * Create a new customer
     */
    public function createCustomer(Gym $gym, string $name, string $email): Customer
    {
        $client = $this->initializeClient($gym);

        $customer = $client->customers->create([
            'name' => $name,
            'email' => $email,
        ]);

        return $customer;
    }

    /**
     * Get customer
     *
     * @return Customer
     */
    public function getCustomer(Gym $gym, string $customerId)
    {
        $client = $this->initializeClient($gym);

        return $client->customers->get($customerId);
    }

    /**
     * Create a new first payment
     */
    public function createFirstPayment(Gym $gym, string $customerId, array $paymentData): MolliePayment
    {
        // First and recurring payment is only possible for certain types.
        // see https://help.mollie.com/hc/en-us/articles/115000470109-What-is-Mollie-Recurring
        if ($gym->getMollieMandateType(str_replace('mollie_', '', $paymentData['method']))) {
            $paymentData['sequenceType'] = 'first';
        }
        $paymentData['customerId'] = $customerId;

        return $this->createPayment($gym, $paymentData);
    }

    /**
     * Create a new payment
     */
    public function createPayment(Gym $gym, array $paymentData): MolliePayment
    {
        $client = $this->initializeClient($gym);
        $config = $this->getConfig($gym);

        // Validate payment details
        $this->validatePaymentData($paymentData);

        $member = $this->resolveMemberFromPaymentData($paymentData);

        // Basis-Parameter für Mollie Payment
        $mollieParams = [
            'amount' => [
                'currency' => $paymentData['currency'] ?? 'EUR',
                'value' => number_format($paymentData['amount'], 2, '.', ''),
            ],
            'description' => $this->formatDescription($config, $paymentData['description'], $member),
            'redirectUrl' => $paymentData['redirectUrl'] ?? $config['redirect_url'],
            'webhookUrl' => $config['webhook_url'] ?? '',
            'method' => str_starts_with($paymentData['method'], 'mollie_')
                ? substr($paymentData['method'], 7)
                : $paymentData['method'],
            'metadata' => $paymentData['metadata'] ?? [],
        ];

        // Optionale Parameter hinzufügen (für wiederkehrende Zahlungen)
        if (isset($paymentData['customerId'])) {
            $mollieParams['customerId'] = $paymentData['customerId'];
        }

        if (isset($paymentData['sequenceType'])) {
            $mollieParams['sequenceType'] = $paymentData['sequenceType'];
        }

        // Create Mollie payment
        $molliePayment = $client->payments->create($mollieParams);

        // Save payment in local database
        $this->storePayment($gym, $molliePayment, $paymentData);

        return $molliePayment;
    }

    /**
     * Create a new payment without storing it in the database
     * Use this when you want to update an existing Payment model
     */
    public function createPaymentWithoutStoring(Member $member, Payment $payment, PaymentMethod $paymentMethod): MolliePayment
    {
        if ($interruptedPayment = $this->findInterruptedPayment($member, $payment, $paymentMethod)) {
            return $this->linkInterruptedPayment($interruptedPayment, $payment, $paymentMethod);
        }

        $client = $this->initializeClient($member->gym);
        $config = $this->getConfig($member->gym);

        // Setup payment details
        $paymentData = [
            'amount' => $payment->amount,
            'currency' => $payment->currency ?? 'EUR',
            'description' => $payment->description,
            'method' => $paymentMethod->type,
            'customerId' => $paymentMethod->mollie_customer_id,
            'sequenceType' => 'recurring', // (also for one-off payments with an existing mandate)
            'mandateId' => $paymentMethod->mollie_mandate_id,
            'member' => $member,
            'metadata' => [
                'payment_id' => $payment->id,
                'member_id' => $member->id,
                'membership_id' => $payment->membership_id,
                'gym_id' => $member->gym_id,
            ],
        ];

        // Validate payment details
        $this->validatePaymentData($paymentData);

        // Create Mollie payment
        $molliePayment = $client->payments->create($this->getMollieParamsBy($paymentData, $config));

        // Update payment in local database
        $this->updatePayment($molliePayment, $payment, $paymentMethod);

        return $molliePayment;
    }

    /**
     * Find the Mollie payment of a collection that was interrupted before its
     * result was stored, e.g. because the process ran out of memory.
     *
     * Mollie forgets idempotency keys after one hour, which does not cover the
     * next daily run, so the customer's payments are searched instead.
     */
    public function findInterruptedPayment(Member $member, Payment $payment, PaymentMethod $paymentMethod): ?MolliePayment
    {
        if (! $payment->hasInterruptedMollieCollection() || ! $paymentMethod->mollie_customer_id) {
            return null;
        }

        // Tolerate a small clock difference between the application and Mollie
        $startedAt = Carbon::parse($payment->metadata[Payment::MOLLIE_COLLECTION_STARTED_KEY])->subMinutes(5);

        $customerPayments = $this->initializeClient($member->gym)
            ->customerPayments
            ->iteratorForId($paymentMethod->mollie_customer_id);

        // Mollie returns the newest payments first
        foreach ($customerPayments as $molliePayment) {
            if (Carbon::parse($molliePayment->createdAt)->lt($startedAt)) {
                break;
            }

            if ((int) data_get($molliePayment->metadata, 'payment_id') === $payment->id) {
                return $molliePayment;
            }
        }

        return null;
    }

    /**
     * Link a payment found at Mollie instead of collecting it a second time.
     *
     * @throws Exception When the amounts differ and the case needs a manual review
     */
    private function linkInterruptedPayment(MolliePayment $molliePayment, Payment $payment, PaymentMethod $paymentMethod): MolliePayment
    {
        if ($molliePayment->amount->value !== number_format((float) $payment->amount, 2, '.', '')) {
            throw new Exception("Mollie payment {$molliePayment->id} already exists for payment #{$payment->id} with a different amount");
        }

        $this->updatePayment($molliePayment, $payment, $paymentMethod);

        // Its webhook found no local payment, so catch up on the status change
        $this->processPaymentStatusChange($payment, $molliePayment);

        Log::warning('Linked existing Mollie payment of an interrupted collection', [
            'payment_id' => $payment->id,
            'mollie_id' => $molliePayment->id,
        ]);

        return $molliePayment;
    }

    /**
     * Create a one-off Mollie checkout for an existing local payment, e.g. the
     * part of a guest purchase not covered by credit. The local payment keeps
     * its amount and is linked to the Mollie payment for the webhook.
     */
    public function createOneoffPaymentFor(Payment $payment, string $method, string $redirectUrl): MolliePayment
    {
        $gym = $payment->gym;
        $client = $this->initializeClient($gym);
        $config = $this->getConfig($gym);

        $molliePayment = $client->payments->create([
            'amount' => [
                'currency' => $payment->currency ?? 'EUR',
                'value' => number_format($payment->amount, 2, '.', ''),
            ],
            'description' => $this->formatDescription($config, $payment->description, $payment->member),
            'redirectUrl' => $redirectUrl,
            'webhookUrl' => $config['webhook_url'] ?? '',
            'method' => str_starts_with($method, 'mollie_') ? substr($method, 7) : $method,
            'metadata' => [
                'payment_id' => $payment->id,
                'member_id' => $payment->member_id,
                'gym_id' => $gym->id,
            ],
        ]);

        $payment->update([
            'mollie_payment_id' => $molliePayment->id,
            'mollie_status' => $molliePayment->status,
            'checkout_url' => $molliePayment->getCheckoutUrl(),
            'payment_method' => str_starts_with($method, 'mollie_') ? $method : 'mollie_'.$method,
        ]);

        return $molliePayment;
    }

    /**
     * Cancel payment: Depending on the payment method, you may be able to cancel a payment
     * for a certain amount of time — usually until the next business day or as long as the payment status is open.
     */
    public function cancelPayment(Member $member, Payment $payment): ?MolliePayment
    {
        $client = $this->initializeClient($member->gym);

        /** @var MolliePayment $molliePayment */
        $molliePayment = $client->payments->get($payment->mollie_payment_id);

        // Prüfen ob die Zahlung bei Mollie abgebrochen werden kann
        if ($molliePayment->isCancelable) {
            return $client->payments->delete($payment->mollie_payment_id);
        }

        return null;
    }

    private function getMollieParamsBy(array $paymentData, array $config): array
    {
        $member = $this->resolveMemberFromPaymentData($paymentData);

        $mollieParams = [
            'amount' => [
                'currency' => $paymentData['currency'] ?? 'EUR',
                'value' => number_format($paymentData['amount'], 2, '.', ''),
            ],
            'description' => $this->formatDescription($config, $paymentData['description'], $member),
            'redirectUrl' => $paymentData['redirectUrl'] ?? $config['redirect_url'],
            'webhookUrl' => $paymentData['webhookUrl'] ?? $config['webhook_url'],
            'method' => str_starts_with($paymentData['method'], 'mollie_')
                ? substr($paymentData['method'], 7)
                : $paymentData['method'],
            'metadata' => $paymentData['metadata'] ?? [],
        ];

        // Optionale Parameter hinzufügen (für wiederkehrende Zahlungen)
        if (isset($paymentData['customerId'])) {
            $mollieParams['customerId'] = $paymentData['customerId'];
        }

        if (isset($paymentData['sequenceType'])) {
            $mollieParams['sequenceType'] = $paymentData['sequenceType'];
        }

        if (isset($paymentData['mandateId'])) {
            $mollieParams['mandateId'] = $paymentData['mandateId'];
        }

        return $mollieParams;
    }

    /**
     * Create a Mollie payment link for an existing local payment.
     * This creates a oneoff Mollie payment and stores the checkout URL.
     */
    public function createPaymentLink(Payment $payment): MolliePaymentLink
    {
        $gym = $payment->gym;
        $client = $this->initializeClient($gym);
        $config = $this->getConfig($gym);

        $mollieParams = [
            'amount' => [
                'currency' => $payment->currency ?? 'EUR',
                'value' => number_format($payment->amount, 2, '.', ''),
            ],
            'description' => $this->formatDescription($config, $payment->description, $payment->member),
            'redirectUrl' => $config['redirect_url'] ?? url('/'),
            'webhookUrl' => $config['webhook_url'] ?? '',
            'metadata' => [
                'payment_id' => $payment->id,
                'member_id' => $payment->member_id,
                'membership_id' => $payment->membership_id,
                'gym_id' => $gym->id,
            ],
            // Per Mollie docs (https://docs.mollie.com/reference/create-payment-link):
            // If no expiresAt is provided, the payment link will not expire automatically.
            // This saves us from having to implement a process to mark links as expired
            // and a refresh flow for cases where a member wants to pay e.g. 30 days later.
            // 'expiresAt' => now()->addDays(14)->toIso8601String(),
        ];

        $molliePayment = $client->paymentLinks->create($mollieParams);

        $payment->update([
            'mollie_payment_id' => $molliePayment->id,
            'checkout_url' => $molliePayment->getCheckoutUrl(),
            'payment_method' => 'mollie_paymentlink',
        ]);

        return $molliePayment;
    }

    /**
     * Get a payment from Mollie
     */
    public function getPayment(Gym $gym, string $paymentId): MolliePayment
    {
        $client = $this->initializeClient($gym);

        return $client->payments->get($paymentId);
    }

    /**
     * Get the paid payment for a payment link from Mollie API
     */
    public function getPaidPaymentForLink(Gym $gym, string $paymentLinkId): ?MolliePayment
    {
        $config = $this->getConfig($gym);
        $apiKey = $config['api_key'] ?? null;

        if (! $apiKey) {
            throw new Exception('Mollie API-Schlüssel nicht konfiguriert');
        }

        $response = Http::withHeaders([
            'Authorization' => 'Bearer '.$apiKey,
        ])->get("https://api.mollie.com/v2/payment-links/{$paymentLinkId}/payments");

        if (! $response->successful()) {
            Log::error('Mollie: Failed to fetch payment link payments', [
                'payment_link_id' => $paymentLinkId,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return null;
        }

        $payments = $response->json('_embedded.payments', []);

        foreach ($payments as $paymentData) {
            if ($paymentData['status'] === 'paid') {
                $client = $this->initializeClient($gym);

                return $client->payments->get($paymentData['id']);
            }
        }

        return null;
    }

    /**
     * Get a mandate from Mollie
     */
    public function getMandate(Gym $gym, string $customerId): ?Mandate
    {
        $client = $this->initializeClient($gym);

        try {
            $mandates = $client->customers->get($customerId)->mandates();
            $mandate = collect($mandates)->firstWhere('status', 'valid');

            return $mandate;

        } catch (ApiException $e) {
            Log::error('Failed to retrieve Mollie mandate for customer', [
                'customer_id' => $customerId,
                'error' => $e->getMessage(),
                'error_code' => $e->getCode(),
            ]);
        }

        return null;
    }

    /**
     * Returns the IBAN Mollie stores on a direct debit mandate, masked.
     *
     * Used wherever the account data is only displayed, so the full number
     * does not leave the server. Returns null when the mandate carries no
     * account number (e.g. a card or PayPal mandate).
     *
     * @throws ApiException when Mollie cannot be reached or rejects the request
     * @throws Exception when Mollie is not configured for the gym
     */
    public function getMaskedMandateIban(Gym $gym, string $customerId, string $mandateId): ?string
    {
        return PaymentMethod::maskIban($this->getMandateIban($gym, $customerId, $mandateId));
    }

    /**
     * Returns the full IBAN Mollie stores on a direct debit mandate.
     *
     * Mollie holds the account data once a mandate is issued, so this is the
     * only reliable source of the IBAN being collected from. Only hand it on
     * where an operator explicitly asked to see or edit it. Returns null when
     * the mandate carries no account number (e.g. a card or PayPal mandate).
     *
     * @throws ApiException when Mollie cannot be reached or rejects the request
     * @throws Exception when Mollie is not configured for the gym
     */
    public function getMandateIban(Gym $gym, string $customerId, string $mandateId): ?string
    {
        $client = $this->initializeClient($gym);

        $mandate = $client->mandates->getForId($customerId, $mandateId);

        if ($mandate->method !== MandateMethod::DIRECTDEBIT) {
            return null;
        }

        $iban = strtoupper(preg_replace('/\s+/', '', (string) ($mandate->details->consumerAccount ?? '')));

        return $iban === '' ? null : $iban;
    }

    /**
     * Create a mandate for a specific customer
     *
     * @param  Customer  $customer  Provide the related customer.
     * @param  PaymentMethod  $paymentMethod  Payment method of the mandate. SEPA Direct Debit and PayPal mandates can be created directly. Possible values: creditcard directdebit paypal
     * @param  string  $consumerName  The customer's name.
     */
    public function createMandate(Gym $gym, Customer $customer, PaymentMethod $paymentMethod, string $consumerName): Mandate
    {
        $client = $this->initializeClient($gym);

        $mandate = $client->mandates->createFor($customer, [
            'method' => MandateMethod::getForFirstPaymentMethod(str_replace('mollie_', '', $paymentMethod->type)),
            'consumerName' => $paymentMethod->account_holder ?? $consumerName,
            'consumerAccount' => $paymentMethod->iban,
            'consumerBic' => '',
            'signatureDate' => $paymentMethod->sepa_mandate_signed_at?->toDateString() ?? Carbon::now()->toDateString(),
            'mandateReference' => $paymentMethod->sepa_mandate_reference,
        ]);

        return $mandate;
    }

    /**
     * Revoke a mandate
     */
    public function revokeMandate(Gym $gym, Customer $customer, string $mandateId): void
    {
        $client = $this->initializeClient($gym);
        $client->mandates->revokeFor($customer, $mandateId);
    }

    /**
     * Delete a customer at Mollie
     */
    public function deleteCustomer(Gym $gym, string $customerId): void
    {
        $client = $this->initializeClient($gym);
        $client->customers->delete($customerId);
    }

    /**
     * Process webhook callback
     *
     * @deprecated Diese Funktion wird aktuell nicht verwendet.
     */
    public function handleWebhook(Gym $gym, string $paymentId)
    {
        try {
            $molliePayment = $this->getPayment($gym, $paymentId);
            $localPayment = Payment::where('gym_id', $gym->id)
                ->where('mollie_payment_id', $paymentId)
                ->first();

            if (! $localPayment) {
                Log::warning("Lokale Zahlung nicht gefunden für Mollie Payment ID: {$paymentId}");

                return;
            }

            // Update local payment status
            $localPayment->update([
                'status' => $this->mapMollieStatus($molliePayment->status),
                'mollie_status' => $molliePayment->status,
                'paid_date' => $molliePayment->isPaid() ? now() : null,
                'failed_at' => $molliePayment->isFailed() ? now() : null,
                'canceled_at' => $molliePayment->isCanceled() ? now() : null,
                'expired_at' => $molliePayment->isExpired() ? now() : null,
                'webhook_processed_at' => now(),
            ]);

            // Perform additional actions based on status
            $this->processPaymentStatusChange($localPayment, $molliePayment);

            Log::info("Webhook erfolgreich verarbeitet für Payment ID: {$paymentId}");

        } catch (Exception $e) {
            Log::error('Fehler beim Verarbeiten des Webhooks: '.$e->getMessage());
            throw $e;
        }
    }

    /**
     * Query parameter that distinguishes the test webhook from the live one.
     * Mollie rejects a second webhook using the same URL, so test mode needs a
     * distinct URL even when both run on the same (live) host.
     */
    private const WEBHOOK_TEST_MODE_PARAM = 'mode';

    private const WEBHOOK_TEST_MODE_VALUE = 'test';

    /**
     * Resolve the webhook URL that is actually registered at Mollie.
     *
     * Locally the request host is used, because Mollie cannot reach a local host name.
     * In test mode a query parameter is appended: it makes the URL unique for Mollie
     * while still hitting the very same route and controller on our side, since
     * Laravel matches routes on the path only.
     */
    public static function resolveWebhookUrl(string $webhookUrl, bool $testMode = false): string
    {
        $url = ! app()->environment('local')
            ? $webhookUrl
            : request()->getSchemeAndHttpHost().'/api/v1/public/mollie/webhook';

        $marker = self::WEBHOOK_TEST_MODE_PARAM.'='.self::WEBHOOK_TEST_MODE_VALUE;

        if (! $testMode) {
            return $url;
        }

        // The client already displays and submits the marked URL, so never append it twice
        if (str_contains($url, $marker)) {
            return $url;
        }

        // Keep any query string that is already present on the configured URL
        $separator = str_contains($url, '?') ? '&' : '?';

        return $url.$separator.$marker;
    }

    /**
     * Build the name Mollie webhooks are registered under.
     * Mollie enforces uniqueness on this name, so it doubles as our lookup key.
     */
    public static function webhookName(bool $testMode): string
    {
        return 'Webhook #1 (autogenerated by gymportal.io)'.($testMode ? ' TEST' : null);
    }

    /**
     * Look up an already registered webhook by its URL, falling back to our webhook name.
     *
     * Matching the name matters because the registered URL can differ from the expected one
     * (e.g. a changing tunnel host in local development), while Mollie still rejects a second
     * webhook using the same name.
     *
     * @return array|null The matching webhook or null if none is registered
     *
     * @throws Exception If the webhooks could not be fetched
     */
    public static function findWebhookByUrl(string $oauthToken, string $webhookUrl, bool $testMode): ?array
    {
        $response = Http::withHeaders([
            'Authorization' => 'Bearer '.$oauthToken,
        ])->get('https://api.mollie.com/v2/webhooks', [
            'testmode' => $testMode ? 'true' : 'false',
            'limit' => 250,
        ]);

        if (! $response->successful()) {
            throw new Exception('Webhooks konnten nicht abgerufen werden: '.$response->body());
        }

        $expectedUrl = rtrim(self::resolveWebhookUrl($webhookUrl, $testMode), '/');
        $expectedName = self::webhookName($testMode);
        $webhooks = $response->json()['_embedded']['webhooks'] ?? [];

        // Prefer an exact URL match
        foreach ($webhooks as $webhook) {
            if (isset($webhook['url']) && rtrim($webhook['url'], '/') === $expectedUrl) {
                return $webhook;
            }
        }

        // Fall back to our generated name, which Mollie keeps unique
        foreach ($webhooks as $webhook) {
            if (isset($webhook['name']) && $webhook['name'] === $expectedName) {
                return $webhook;
            }
        }

        return null;
    }

    /**
     * Update the URL of an existing webhook
     *
     * @throws Exception If the webhook could not be updated
     */
    public static function updateWebhookUrl(string $oauthToken, string $webhookId, string $webhookUrl, bool $testMode): void
    {
        $response = Http::withHeaders([
            'Authorization' => 'Bearer '.$oauthToken,
            'Content-Type' => 'application/json',
        ])->patch("https://api.mollie.com/v2/webhooks/{$webhookId}", [
            'url' => self::resolveWebhookUrl($webhookUrl, $testMode),
            'testmode' => $testMode,
        ]);

        if (! $response->successful()) {
            throw new Exception('Webhook konnte nicht aktualisiert werden: '.$response->body());
        }
    }

    /**
     * Create webhook in Mollie
     *
     * @return string The webhooks idenitifier
     *
     * @throws Exception If webhook could not be created
     */
    public static function createWebhook(string $oauthToken, string $webhookUrl, bool $testMode): string
    {
        $response = Http::withHeaders([
            'Authorization' => 'Bearer '.$oauthToken,
            'Content-Type' => 'application/json',
        ])->post('https://api.mollie.com/v2/webhooks', [
            'url' => self::resolveWebhookUrl($webhookUrl, $testMode),
            'name' => self::webhookName($testMode),
            'eventTypes' => 'payment-link.paid',
            'testmode' => $testMode,
        ]);

        if ($response->successful()) {
            return $response->json()['id'];
        }

        throw new Exception('Webhook konnte nicht erstellt werden: '.$response->body());
    }

    /**
     * Reuse an already registered webhook for the given URL or create a new one.
     * A single Mollie account can only hold one webhook per URL and name, so a second gym
     * that is set up under the same account adopts the existing one.
     *
     * @return array{id: string, reused: bool}
     *
     * @throws Exception If the webhook could neither be found nor created
     */
    public static function findOrCreateWebhook(string $oauthToken, string $webhookUrl, bool $testMode): array
    {
        $existing = self::findWebhookByUrl($oauthToken, $webhookUrl, $testMode);

        if ($existing && isset($existing['id'])) {
            // The webhook was matched by name but points somewhere else, so re-point it
            $expectedUrl = rtrim(self::resolveWebhookUrl($webhookUrl, $testMode), '/');

            if (rtrim($existing['url'] ?? '', '/') !== $expectedUrl) {
                self::updateWebhookUrl($oauthToken, $existing['id'], $webhookUrl, $testMode);
            }

            return ['id' => $existing['id'], 'reused' => true];
        }

        return ['id' => self::createWebhook($oauthToken, $webhookUrl, $testMode), 'reused' => false];
    }

    /**
     * Check whether another gym still references the same webhook.
     * The Mollie config is stored encrypted, so this cannot be filtered in SQL
     * and has to be resolved in PHP.
     *
     * @param  int|null  $exceptGymId  Gym whose config is currently being replaced
     */
    public static function isWebhookSharedByOtherGyms(string $webhookId, ?int $exceptGymId = null): bool
    {
        return Gym::whereNotNull('mollie_config')
            ->when($exceptGymId, fn ($query) => $query->whereKeyNot($exceptGymId))
            ->get()
            ->contains(fn (Gym $gym) => ($gym->mollie_config['webhook_id'] ?? null) === $webhookId);
    }

    /**
     * Delete webhook in Mollie
     *
     * Skipped when another gym still uses the same webhook, otherwise removing the
     * configuration of one gym would silently break payments of another one.
     *
     * @param  int|null  $exceptGymId  Gym whose config is currently being removed or replaced
     */
    public static function deleteWebhookIfAny(array $config = [], ?int $exceptGymId = null): void
    {
        // Delete webhook in Mollie if present
        if ($config && isset($config['webhook_id'])) {
            if (self::isWebhookSharedByOtherGyms($config['webhook_id'], $exceptGymId)) {
                Log::info('Skipping Mollie webhook deletion, still in use by another gym', [
                    'webhook_id' => $config['webhook_id'],
                ]);

                return;
            }

            try {
                $httpRequest = Http::withHeaders([
                    'Authorization' => 'Bearer '.$config['oauth_token'],
                ]);

                // Add testmode to body if configured
                if (isset($config['test_mode']) && $config['test_mode']) {
                    $httpRequest = $httpRequest->withBody(
                        json_encode(['testmode' => true]),
                        'application/json'
                    );
                }

                $response = $httpRequest->delete("https://api.mollie.com/v2/webhooks/{$config['webhook_id']}");
            } catch (Exception $e) {
                // Webhook deletion failed, but we're continuing anyway
            }
        }
    }

    /**
     * List payment methods
     *
     * @param  string|null  $sequenceType  oneoff, first, or recurring
     */
    public function getAvailableMethods(Gym $gym, ?string $sequenceType = null): array
    {
        $client = $this->initializeClient($gym);
        $config = $this->getConfig($gym);

        $params = [
            'locale' => 'de_DE',
        ];
        if ($sequenceType) {
            $params['sequenceType'] = $sequenceType;
        }

        /** @var MethodCollection $methods */
        $methods = $client->methods->allEnabled($params);

        if ($sequenceType === 'recurring') {
            $enabledMethods = $config['enabled_methods'] ?? [];

            return $methods->filter(function ($method) use ($enabledMethods) {
                return in_array($method->id, $enabledMethods);
            })->getArrayCopy();
        }

        return $methods->getArrayCopy();
    }

    /**
     * Validate payment details
     */
    protected function validatePaymentData(array $paymentData): void
    {
        if (! isset($paymentData['description']) || empty($paymentData['description'])) {
            throw new \InvalidArgumentException('Zahlungsbeschreibung ist erforderlich');
        }

        // For credit card and PayPal payments, you can create a payment with a zero amount.
        // No money will then be debited from the card or account when doing the first payment.
        if (
            strpos($paymentData['method'], 'creditcard') &&
            isset($paymentData['sequenceType']) && $paymentData['sequenceType'] === 'first'
        ) {
            return;
        }

        if (! isset($paymentData['amount']) || $paymentData['amount'] <= 0) {
            throw new \InvalidArgumentException('Ungültiger Zahlungsbetrag');
        }

        // Minimum amount for Mollie (usually 0.01 EUR)
        if ($paymentData['amount'] < 0.01) {
            throw new \InvalidArgumentException('Betrag ist zu niedrig');
        }
    }

    /**
     * Format payment description with prefix and member suffix.
     *
     * The suffix (member number + first initial + last name) helps members
     * identify charges on their bank statements. Mollie limits descriptions
     * to 255 characters, so the base description is truncated if necessary
     * to keep the suffix intact.
     */
    protected function formatDescription(array $config, string $description, ?Member $member = null): string
    {
        $prefix = $config['description_prefix'] ?? '';

        if ($prefix && ! str_starts_with($description, $prefix)) {
            $description = $prefix.' - '.$description;
        }

        $suffix = $this->buildMemberSuffix($member);

        if ($suffix === '') {
            return mb_substr($description, 0, self::MOLLIE_DESCRIPTION_MAX_LENGTH);
        }

        $maxBaseLength = self::MOLLIE_DESCRIPTION_MAX_LENGTH - mb_strlen($suffix);

        if ($maxBaseLength <= 0) {
            return mb_substr($suffix, 0, self::MOLLIE_DESCRIPTION_MAX_LENGTH);
        }

        return mb_substr($description, 0, $maxBaseLength).$suffix;
    }

    /**
     * Resolve the Member from a payment data array.
     *
     * Prefers an already-loaded `member` instance to avoid an extra query;
     * falls back to looking up `metadata.member_id`.
     */
    protected function resolveMemberFromPaymentData(array $paymentData): ?Member
    {
        if (isset($paymentData['member']) && $paymentData['member'] instanceof Member) {
            return $paymentData['member'];
        }

        $memberId = $paymentData['metadata']['member_id'] ?? null;

        return $memberId ? Member::find($memberId) : null;
    }

    /**
     * Build the member identification suffix appended to payment descriptions.
     */
    protected function buildMemberSuffix(?Member $member): string
    {
        if (! $member) {
            return '';
        }

        $parts = array_filter([
            $member->member_number,
            mb_substr((string) $member->first_name, 0, 1),
            $member->last_name,
        ], fn ($value) => $value !== null && $value !== '');

        if (empty($parts)) {
            return '';
        }

        return ' - '.implode(' ', $parts);
    }

    /**
     * Save payment in local database
     */
    protected function storePayment(Gym $gym, MolliePayment $molliePayment, array $paymentData): Payment
    {
        return Payment::create([
            'gym_id' => $gym->id,
            'membership_id' => $paymentData['metadata']['membership_id'] ?? null,
            'mollie_payment_id' => $molliePayment->id,
            'amount' => $paymentData['amount'],
            'currency' => $paymentData['currency'] ?? 'EUR',
            'description' => $paymentData['description'],
            'status' => $this->mapMollieStatus($molliePayment->status),
            'mollie_status' => $molliePayment->status,
            'payment_method' => $paymentData['method'],
            'checkout_url' => $molliePayment->getCheckoutUrl(),
            'user_id' => $paymentData['metadata']['user_id'] ?? null,
            'member_id' => $paymentData['metadata']['member_id'] ?? null,
            'invoice_id' => $paymentData['metadata']['invoice_id'] ?? null,
            'metadata' => $paymentData['metadata'] ?? null,
            'execution_date' => Carbon::now()->format('Y-m-d'),
            'due_date' => Carbon::now()->format('Y-m-d'),
            'created_at' => now(),
        ]);
    }

    /**
     * Update existing payment
     */
    protected function updatePayment(MolliePayment $molliePayment, Payment $payment, PaymentMethod $paymentMethod): void
    {
        $payment->update([
            'mollie_payment_id' => $molliePayment->id,
            'status' => $this->mapMollieStatus($molliePayment->status),
            'mollie_status' => $molliePayment->status,
            'paid_date' => $molliePayment->isPaid() ? now() : null,
            'failed_at' => $molliePayment->isFailed() ? now() : null,
            'canceled_at' => $molliePayment->isCanceled() ? now() : null,
            'expired_at' => $molliePayment->isExpired() ? now() : null,
            'payment_method' => $paymentMethod->type,
            'metadata' => array_filter([
                ...($payment->metadata ?? []),
                'change_payment_state_url' => $molliePayment->_links->changePaymentState->href ?? null,
                // The result is stored now, null drops the mark
                Payment::MOLLIE_COLLECTION_STARTED_KEY => null,
            ]),
        ]);
    }

    /**
     * Store mollie payment method in local database as pending
     */
    public function storeMolliePaymentMethod(Member $member, string $type, string $customerId, ?Mandate $mollieMandate): PaymentMethod
    {
        return PaymentMethod::create([
            'member_id' => $member->id,
            'mollie_customer_id' => $customerId,
            'mollie_mandate_id' => $mollieMandate->id ?? null,
            'type' => 'mollie_'.str_replace('mollie_', '', $type),
            'status' => 'pending',
            'is_default' => true,
        ]);
    }

    /**
     * Takes care of manually adding or updating Mollie payment methods in the member file
     *
     * This method is fail-safe: after execution, there will be both a customer and (where applicable) a mandate.
     * For mandate types that require asynchronous creation, the mandate will be dispatched to a queue job.
     */
    public function handleMolliePaymentMethod(Member $member, PaymentMethod $paymentMethod): ?bool
    {
        $mandateType = $member->gym->getMollieMandateType(str_replace('mollie_', '', $paymentMethod->type));

        if (
            ! str_starts_with($paymentMethod->type, 'mollie_') ||
            ! $mandateType
        ) {
            return null;
        }

        // Ensure customer exists - create if not present
        if (! $paymentMethod->mollie_customer_id) {
            /** @var Customer $customer */
            $customer = $this->createCustomer($member->gym, $member->fullName(), $member->email);
            $customerId = $customer->id;
        } else {
            $customerId = $paymentMethod->mollie_customer_id;
        }

        // Verify customer exists with retry logic
        $customer = retry(5, function () use ($member, $customerId) {
            return $this->getCustomer($member->gym, $customerId);
        }, 2000);

        // Fail-safe check: customer must exist
        if (! $customer) {
            throw new Exception("Failed to create or retrieve Mollie customer for member {$member->id}");
        }

        /**
         * It is only possible to create mandates for IBANs and PayPal billing agreements with this endpoint.
         * To create mandates for cards, your customers need to perform a 'first payment' with their card.
         *
         * @var null|Mandate $mandate
         */
        $mandate = null;
        if (in_array($mandateType, [MandateMethod::DIRECTDEBIT, MandateMethod::PAYPAL])) {
            try {
                // Revoke any existing mandate before creating a new one
                if ($paymentMethod->mollie_mandate_id) {
                    $this->revokeMandate($member->gym, $customer, $paymentMethod->mollie_mandate_id);

                    Log::info('Existing Mollie mandate revoked', [
                        'customer_id' => $customer->id,
                        'member_id' => $member->id,
                        'mandate_id' => $paymentMethod->mollie_mandate_id,
                    ]);
                }

                // Create a mandate for a customer
                $mandate = $this->createMandate($member->gym, $customer, $paymentMethod, $member->fullName());

            } catch (ApiException $e) {
                if ($e->getCode() === 404) {
                    // Dispatch job to create mandate asynchronously with retry logic
                    // This handles race conditions where Mollie customer might not be immediately available
                    CreateMollieMandate::dispatch($member, $paymentMethod, $customer)
                        ->onQueue('mollie')
                        ->delay(now()->addSeconds(5)); // Initial delay to allow customer to be fully created

                    Log::info('Mollie mandate creation job dispatched', [
                        'customer_id' => $customer->id,
                        'member_id' => $member->id,
                        'payment_method_id' => $paymentMethod->id,
                    ]);
                } else {
                    // Non-retryable error (e.g. invalid IBAN, invalid account holder)
                    // Mark as failed immediately
                    Log::error('Mollie mandate creation failed with non-retryable error', [
                        'customer_id' => $customer->id,
                        'member_id' => $member->id,
                        'payment_method_id' => $paymentMethod->id,
                        'error' => $e->getMessage(),
                        'error_code' => $e->getCode(),
                    ]);

                    $paymentMethod->update(['status' => 'failed']);
                    $member->update(['status' => 'pending']);
                    $member->memberships()
                        ->whereIn('status', ['active', 'pending'])
                        ->update(['status' => 'pending']);

                    return false;
                }
            }
        }

        DB::beginTransaction();

        $paymentMethod->markSepaMandateAsSigned();

        try {
            // Authorise a first credit card payment for subscription payments.
            if ($mandateType === MandateMethod::CREDITCARD) {
                $paymentData = [
                    'method' => $paymentMethod->type,
                    'amount' => 0,
                    'description' => '1. Zahlung zur Authorisierung',
                    'metadata' => [
                        'membership_id' => $member->pendingPaidMembership()?->id,
                        'member_id' => $member->id,
                    ],
                ];
                $this->createFirstPayment($member->gym, $customer->id, $paymentData);
            }

            // Check if mandate already exists (not dispatched to queue)
            $mandateId = $mandate?->id ?? $this->getMandate($member->gym, $customer->id)?->id;
            $status = $mandateId ? 'active' : 'pending';
            if ($status === 'active') {
                // Nicht aktivieren wenn Fraud-Flag vorliegt — Admin muss manuell freigeben
                $hasFraudFlag = FraudCheck::where('member_id', $member->id)
                    ->where('action', 'flagged')
                    ->exists();

                // Only pending members may be activated
                if (! $hasFraudFlag && $member->status === 'pending') {
                    $member->update(['status' => 'active']);
                    app(MemberStatusService::class)->handleStatusChangeActions(
                        $member,
                        'pending',
                        'active',
                        null,
                        'system'
                    );
                }

                $paymentMethod->update([
                    'status' => $status,
                    'mollie_customer_id' => $customer->id,
                    'mollie_mandate_id' => $mandateId,
                    'iban' => '',
                ]);
                $paymentMethod->activateSepaMandate();
            } else {
                // Even if mandate is pending, ensure customer ID is stored
                $paymentMethod->update([
                    'status' => $status,
                    'mollie_customer_id' => $customer->id,
                ]);
            }

            DB::commit();

            // Fail-safe verification: ensure customer is stored in payment method
            $paymentMethod->refresh();
            if (! $paymentMethod->mollie_customer_id) {
                throw new Exception("Payment method customer ID not saved for member {$member->id}");
            }

            // For mandate types that require synchronous creation, verify mandate exists
            if (in_array($mandateType, [MandateMethod::DIRECTDEBIT, MandateMethod::PAYPAL]) && ! $mandateId && ! $mandate) {
                Log::warning('Mandate was dispatched to queue for asynchronous creation', [
                    'member_id' => $member->id,
                    'customer_id' => $customer->id,
                    'payment_method_id' => $paymentMethod->id,
                ]);
            }

            return true;

        } catch (Exception $e) {
            DB::rollback();

            // Log the error for debugging
            Log::error('Handling of mollie payment method failed: '.$e->getMessage(), [
                'member_id' => $member->id,
                'customer_id' => $customer->id ?? null,
                'payment_method_id' => $paymentMethod->id,
                'exception' => $e,
            ]);

            throw $e;
        }
    }

    /**
     * Start mollie payment method in local database
     */
    public function activateMolliePaymentMethod(Gym $gym, string $memberId, string $type): ?PaymentMethod
    {
        $paymentMethod = PaymentMethod::where('member_id', $memberId)
            ->where('type', 'mollie_'.str_replace('mollie_', '', $type))
            ->first();

        if (! $paymentMethod) {
            return null;
        }

        // Aktuelles Mandat von Mollie abrufen
        $mollieMandate = null;
        if ($paymentMethod->mollie_customer_id) {
            $mollieMandate = $this->getMandate($gym, $paymentMethod->mollie_customer_id);
        }

        $paymentMethod->update([
            'mollie_mandate_id' => $mollieMandate->id ?? null,
            'status' => 'active',
        ]);

        return $paymentMethod->fresh();
    }

    /**
     * Folder Mollie status on local status
     */
    public function mapMollieStatus(string $mollieStatus): string
    {
        return match ($mollieStatus) {
            'open' => 'pending',
            'canceled' => 'canceled',
            'pending' => 'pending',
            'expired' => 'expired',
            'failed' => 'failed',
            'paid' => 'paid',
            default => 'unknown'
        };
    }

    /**
     * Process status changes
     */
    protected function processPaymentStatusChange(Payment $payment, MolliePayment $molliePayment): void
    {
        switch ($molliePayment->status) {
            case 'paid':
                $this->handleSuccessfulPayment($payment);
                break;
            case 'failed':
            case 'canceled':
            case 'expired':
                $this->handleFailedPayment($payment);
                break;
        }
    }

    /**
     * Handle successful payment
     */
    protected function handleSuccessfulPayment(Payment $payment): void
    {
        // Further actions can be performed here:
        // - Mark invoice as paid
        // - Activate membership
        // - Send notifications

        // Mark invoice as paid
        if ($payment->invoice_id) {
            $invoice = $payment->invoice;
            if ($invoice && $invoice->status !== 'paid') {
                $invoice->update([
                    'status' => 'paid',
                    'paid_date' => now(),
                ]);
            }
        }

        Log::info("Zahlung erfolgreich abgeschlossen: {$payment->mollie_payment_id}");
    }

    /**
     * Handle failed payment
     */
    protected function handleFailedPayment(Payment $payment): void
    {
        // Further actions can be performed here:
        // - Send notifications
        // - Automatic retry logic

        Log::info("Zahlung fehlgeschlagen: {$payment->mollie_payment_id} - Status: {$payment->mollie_status}");
    }

    /**
     * Create refund
     */
    public function createRefund(Gym $gym, string $paymentId, ?float $amount = null, ?string $description = null): MollieRefund
    {
        $client = $this->initializeClient($gym);
        $molliePayment = $this->getPayment($gym, $paymentId);

        $refundData = [];

        if ($amount) {
            $refundData['amount'] = [
                'currency' => $molliePayment->amount->currency,
                'value' => number_format($amount, 2, '.', ''),
            ];
        }

        if ($description) {
            $refundData['description'] = $description;
        }

        return $client->paymentRefunds->createForId($paymentId, $refundData);
    }

    /**
     * Get all refunds for a payment
     */
    public function getRefunds(Gym $gym, string $paymentId): RefundCollection
    {
        $client = $this->initializeClient($gym);

        return $client->payments->get($paymentId)->refunds();
    }

    /**
     * Check if payment is refundable
     */
    #[\Deprecated(message: 'never called since it was introduced', since: 'v0.0.1')]
    public function isRefundable(Gym $gym, string $paymentId): bool
    {
        $molliePayment = $this->getPayment($gym, $paymentId);

        return $molliePayment->isPaid() && $molliePayment->amountRemaining->value > 0;
    }

    /**
     * Get payment statistics for Gym
     */
    #[\Deprecated(message: 'never called since it was introduced', since: 'v0.0.1')]
    public function getPaymentStatistics(Gym $gym, ?Carbon $from = null, ?Carbon $to = null): array
    {
        $query = Payment::where('gym_id', $gym->id);

        if ($from) {
            $query->where('created_at', '>=', $from);
        }

        if ($to) {
            $query->where('created_at', '<=', $to);
        }

        $payments = $query->get();

        return [
            'total_payments' => $payments->count(),
            'total_amount' => $payments->sum('amount'),
            'successful_payments' => $payments->where('status', 'paid')->count(),
            'failed_payments' => $payments->where('status', 'failed')->count(),
            'pending_payments' => $payments->where('status', 'pending')->count(),
            'success_rate' => $payments->count() > 0 ?
                round(($payments->where('status', 'paid')->count() / $payments->count()) * 100, 2) : 0,
        ];
    }

    /**
     * Get all chargebacks for a payment
     */
    public function getChargebacks(Gym $gym, string $paymentId): ChargebackCollection
    {
        $client = $this->initializeClient($gym);

        return $client->payments->get($paymentId)->chargebacks();
    }

    /**
     * Determine the Mollie chargeback fee based on the payment method and reason code.
     *
     * Mollie charges by reason code, not by webhook type: a failed direct debit
     * without MD06 can still arrive as a chargeback once it has been settled.
     */
    public function getChargebackFee(?string $method, ?string $reasonCode): float
    {
        $reasonCode = $reasonCode !== null ? strtoupper(trim($reasonCode)) : null;

        return match (true) {
            $method === 'creditcard' => self::CHARGEBACK_FEE_CREDITCARD,
            $method === 'directdebit' && $reasonCode === self::SEPA_REASON_CODE_REVERSAL => self::CHARGEBACK_FEE_DIRECTDEBIT_REVERSAL,
            $method === 'directdebit' && ! empty($reasonCode) => self::CHARGEBACK_FEE_DIRECTDEBIT_FAILED,
            default => self::CHARGEBACK_FEE_UNKNOWN,
        };
    }

    /**
     * Get a specific chargeback
     */
    public function getChargeback(Gym $gym, string $paymentId, string $chargebackId): MollieChargeback
    {
        $client = $this->initializeClient($gym);

        return $client->payments->get($paymentId)->getChargeback($chargebackId);
    }

    /**
     * Check if payment has chargebacks
     */
    #[\Deprecated(message: 'never called since it was introduced', since: 'v0.0.50')]
    public function hasChargebacks(Gym $gym, string $paymentId): bool
    {
        $chargebacks = $this->getChargebacks($gym, $paymentId);

        return $chargebacks->count > 0;
    }

    /**
     * Get a specific refund
     */
    public function getRefund(Gym $gym, string $paymentId, string $refundId): MollieRefund
    {
        $client = $this->initializeClient($gym);

        return $client->payments->get($paymentId)->getRefund($refundId);
    }
}

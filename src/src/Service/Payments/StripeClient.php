<?php

namespace App\Service\Payments;

use App\Repository\PaymentProviderConfigRepository;
use App\Service\Ecommerce\EcommerceRefused;
use App\Service\Security\SecretBox;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The few Stripe API calls the shop needs, made on the server with the secret key (form-encoded, idempotency keys on
 * every write). Card details never pass through here: the storefront confirms the payment intent with Stripe.js.
 * Tests answer with recorded responses (RecordedHttp); nothing calls Stripe from the test suite.
 */
final class StripeClient
{
    public const API = 'https://api.stripe.com';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly PaymentProviderConfigRepository $configs,
        private readonly SecretBox $secrets,
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->configs->findOneBy(['provider' => 'stripe']) !== null;
    }

    public function publishableKey(): ?string
    {
        return $this->configs->findOneBy(['provider' => 'stripe'])?->getPublishableKey();
    }

    public function webhookSecret(): ?string
    {
        $config = $this->configs->findOneBy(['provider' => 'stripe']);

        return $config === null ? null : $this->secrets->open($config->getSealedWebhookSecret());
    }

    /**
     * @param array<string, string> $metadata
     * @return array<string, mixed>
     */
    public function createPaymentIntent(int $amountMinor, string $currency, bool $manualCapture, array $metadata, string $idempotencyKey): array
    {
        $params = ['amount' => $amountMinor, 'currency' => strtolower($currency), 'capture_method' => $manualCapture ? 'manual' : 'automatic', 'automatic_payment_methods[enabled]' => 'true'];
        foreach ($metadata as $key => $value) {
            $params['metadata['.$key.']'] = $value;
        }

        return $this->call('POST', '/v1/payment_intents', $params, $idempotencyKey);
    }

    /** @return array<string, mixed> */
    public function capture(string $intentId, int $amountMinor, string $idempotencyKey): array
    {
        return $this->call('POST', '/v1/payment_intents/'.rawurlencode($intentId).'/capture', ['amount_to_capture' => $amountMinor], $idempotencyKey);
    }

    /** @return array<string, mixed> */
    public function cancel(string $intentId, string $idempotencyKey): array
    {
        return $this->call('POST', '/v1/payment_intents/'.rawurlencode($intentId).'/cancel', [], $idempotencyKey);
    }

    /** @return array<string, mixed> */
    public function refund(string $intentId, int $amountMinor, string $idempotencyKey): array
    {
        return $this->call('POST', '/v1/refunds', ['payment_intent' => $intentId, 'amount' => $amountMinor], $idempotencyKey);
    }

    /** @return array<string, mixed> */
    public function retrieveIntent(string $intentId): array
    {
        return $this->call('GET', '/v1/payment_intents/'.rawurlencode($intentId), []);
    }

    /**
     * Every balance transaction a payout covers, following Stripe's pagination.
     *
     * @return list<array<string, mixed>>
     */
    public function payoutTransactions(string $payoutId): array
    {
        $all = [];
        $after = null;
        for ($page = 0; $page < 100; ++$page) {
            $result = $this->call('GET', '/v1/balance_transactions', ['payout' => $payoutId, 'limit' => 100, 'expand[]' => 'data.source'] + ($after === null ? [] : ['starting_after' => $after]));
            $data = is_array($result['data'] ?? null) ? $result['data'] : [];
            array_push($all, ...$data);
            if (($result['has_more'] ?? false) !== true || $data === []) {
                break;
            }
            $after = (string) end($data)['id'];
        }

        return $all;
    }

    /**
     * @param array<string, scalar> $params
     * @return array<string, mixed>
     */
    private function call(string $method, string $path, array $params, ?string $idempotencyKey = null): array
    {
        $config = $this->configs->findOneBy(['provider' => 'stripe']) ?? throw new EcommerceRefused('Stripe is not set up; finance enters its keys under E-commerce → Payments.');
        $headers = ['Authorization' => 'Bearer '.$this->secrets->open($config->getSealedSecretKey()), 'Stripe-Version' => '2024-06-20'];
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }
        try {
            $response = $this->httpClient->request($method, self::API.$path, $method === 'GET' ? ['query' => $params, 'headers' => $headers, 'timeout' => 15] : ['body' => $params, 'headers' => $headers, 'timeout' => 15]);
            $status = $response->getStatusCode();
            $body = json_decode($response->getContent(false), true);
        } catch (ExceptionInterface $exception) {
            throw new EcommerceRefused('Stripe could not be reached; try again in a moment.', 502);
        }
        if (!is_array($body)) {
            throw new EcommerceRefused('Stripe sent an unreadable answer.', 502);
        }
        if ($status >= 400) {
            $message = is_string($body['error']['message'] ?? null) ? $body['error']['message'] : 'unknown error';
            throw new EcommerceRefused('Stripe refused: '.$message, $status >= 500 ? 502 : 409);
        }

        return $body;
    }

    /**
     * Verifies the Stripe-Signature header (t=<time>,v1=<HMAC-SHA256 of "time.payload">, several v1 allowed during a
     * secret roll) in constant time, at most five minutes old.
     */
    public static function verifySignature(string $secret, ?string $header, string $payload, int $now, int $tolerance = 300): bool
    {
        if ($header === null) {
            return false;
        }
        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($key === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($key === 'v1' && preg_match('/^[a-f0-9]{64}$/D', $value) === 1) {
                $signatures[] = $value;
            }
        }
        if ($timestamp === null || $signatures === [] || abs($now - $timestamp) > $tolerance) {
            return false;
        }
        $expected = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }
}

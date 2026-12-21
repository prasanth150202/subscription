<?php

declare(strict_types=1);

namespace App\Services;

use App\Config;

final class RazorpayError extends \RuntimeException
{
    public function __construct(string $message, public readonly int $statusCode, public readonly ?array $body = null)
    {
        parent::__construct($message);
    }
}

/** Razorpay REST API (https://api.razorpay.com/v1) and signature checks. */
final class Razorpay
{
    private const BASE_URL = 'https://api.razorpay.com/v1';

    /** Checks the signature Razorpay Checkout sends to the callback after a subscription is authorized. */
    public static function verifyCheckoutSignature(string $paymentId, string $subscriptionId, string $signature): bool
    {
        return hash_equals(hash_hmac('sha256', "$paymentId|$subscriptionId", Config::str('RAZORPAY_KEY_SECRET')), $signature);
    }

    /** Checks the signature Standard Checkout returns after a one-time order is paid. */
    public static function verifyOrderSignature(string $orderId, string $paymentId, string $signature): bool
    {
        return hash_equals(hash_hmac('sha256', "$orderId|$paymentId", Config::str('RAZORPAY_KEY_SECRET')), $signature);
    }

    /** Checks the X-Razorpay-Signature header against the exact raw request body. */
    public static function verifyWebhookSignature(string $rawBody, string $signature): bool
    {
        return hash_equals(hash_hmac('sha256', $rawBody, Config::str('RAZORPAY_WEBHOOK_SECRET')), $signature);
    }

    /** Creates a one-time order for Standard Checkout. `amountPaise` must be at least 100. */
    public static function createOrder(int $amountPaise, string $currency, string $receipt): array
    {
        return self::request('POST', '/orders', ['amount' => $amountPaise, 'currency' => $currency, 'receipt' => $receipt]);
    }

    public static function fetchPlan(string $planId): array
    {
        return self::request('GET', '/plans/' . rawurlencode($planId));
    }

    /**
     * Creates a monthly plan that charges `amountPaise` (at least 100) every month.
     * @param array<string, string> $notes
     */
    public static function createMonthlyPlan(int $amountPaise, string $name, string $description, array $notes = []): array
    {
        return self::request('POST', '/plans', [
            'period' => 'monthly',
            'interval' => 1,
            'item' => [
                'name' => mb_substr($name, 0, 100),
                'amount' => $amountPaise,
                'currency' => 'INR',
                'description' => mb_substr($description, 0, 255),
            ],
            'notes' => $notes,
        ]);
    }

    /**
     * `totalCount` is the number of monthly charges; null uses SUBSCRIPTION_TOTAL_COUNT.
     * @param array<string, string> $notes
     */
    public static function createSubscription(string $planId, array $notes, ?int $totalCount = null): array
    {
        return self::request('POST', '/subscriptions', [
            'plan_id' => $planId,
            'total_count' => $totalCount ?? Config::int('SUBSCRIPTION_TOTAL_COUNT'),
            'customer_notify' => 1,
            'notes' => $notes,
        ]);
    }

    public static function fetchSubscription(string $subscriptionId): array
    {
        return self::request('GET', '/subscriptions/' . rawurlencode($subscriptionId));
    }

    public static function cancelSubscription(string $subscriptionId, bool $atCycleEnd): array
    {
        return self::request('POST', '/subscriptions/' . rawurlencode($subscriptionId) . '/cancel', [
            'cancel_at_cycle_end' => $atCycleEnd ? 1 : 0,
        ]);
    }

    /** Refunds a captured payment in full (normal speed: 5–7 working days). */
    public static function refundPayment(string $paymentId, array $notes = []): array
    {
        return self::request('POST', '/payments/' . rawurlencode($paymentId) . '/refund', $notes ? ['notes' => $notes] : []);
    }

    /** One refund of a payment: status (pending / processed / failed) and acquirer_data (arn / rrn). */
    public static function fetchRefund(string $paymentId, string $refundId): array
    {
        return self::request('GET', '/payments/' . rawurlencode($paymentId) . '/refunds/' . rawurlencode($refundId));
    }

    /** The bank reference of a refund (ARN for cards, RRN for UPI), or null until the bank gives one. */
    public static function refundBankRef(array $refund): ?string
    {
        $d = is_array($refund['acquirer_data'] ?? null) ? $refund['acquirer_data'] : [];
        foreach (['arn', 'rrn', 'utr'] as $key) {
            if (!empty($d[$key])) {
                return (string) $d[$key];
            }
        }
        return null;
    }

    /**
     * The subscription a payment was made for, via its invoice (Razorpay creates one invoice per
     * charge, and the payment entity itself doesn't name the subscription). Null for other payments.
     */
    public static function subscriptionIdOfPayment(array $payment): ?string
    {
        $invoiceId = (string) ($payment['invoice_id'] ?? '');
        if ($invoiceId === '') {
            return null;
        }
        $invoice = self::request('GET', '/invoices/' . rawurlencode($invoiceId));
        return isset($invoice['subscription_id']) ? (string) $invoice['subscription_id'] : null;
    }

    /** A payment with its card details (network, last 4) expanded. */
    public static function fetchPayment(string $paymentId): array
    {
        return self::request('GET', '/payments/' . rawurlencode($paymentId) . '?expand[]=card');
    }

    /** Pauses an active subscription now; no charges until it is resumed. */
    public static function pauseSubscription(string $subscriptionId): array
    {
        return self::request('POST', '/subscriptions/' . rawurlencode($subscriptionId) . '/pause', ['pause_at' => 'now']);
    }

    public static function resumeSubscription(string $subscriptionId): array
    {
        return self::request('POST', '/subscriptions/' . rawurlencode($subscriptionId) . '/resume', ['resume_at' => 'now']);
    }

    /** Paid invoices of a subscription: one per successful charge, each with its payment id. */
    public static function listPaidInvoices(string $subscriptionId): array
    {
        $result = self::request('GET', '/invoices', null, ['subscription_id' => $subscriptionId, 'count' => 100]);
        return array_values(array_filter(
            $result['items'] ?? [],
            static fn (array $invoice): bool => ($invoice['status'] ?? null) === 'paid' && !empty($invoice['payment_id'])
        ));
    }

    private static function request(string $method, string $path, ?array $body = null, array $query = []): array
    {
        $url = self::BASE_URL . $path . ($query ? '?' . http_build_query($query) : '');
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERPWD => Config::str('RAZORPAY_KEY_ID') . ':' . Config::str('RAZORPAY_KEY_SECRET'),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
        ]);
        if ($body !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }

        $response = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $curlError = curl_error($curl);
        curl_close($curl);

        if ($response === false) {
            throw new RazorpayError("Razorpay request failed: $curlError", 0);
        }
        $data = json_decode((string) $response, true);
        if ($status >= 400) {
            $description = is_array($data) ? ($data['error']['description'] ?? null) : null;
            throw new RazorpayError('Razorpay API error: ' . ($description ?? "HTTP $status"), $status, is_array($data) ? $data : null);
        }
        if (!is_array($data)) {
            throw new RazorpayError('Razorpay returned a response that is not JSON', $status);
        }
        return $data;
    }
}

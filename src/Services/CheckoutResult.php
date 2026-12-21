<?php

declare(strict_types=1);

namespace App\Services;

use App\Config;

/**
 * Links to the storefront result page (CHECKOUT_RESULT_URL) after Razorpay Checkout.
 *
 * The link carries only non-personal fields: status, subscription id, payment id, Razorpay's error
 * fields, and a token. The page passes the token to GET /api/subscriptions/status to load the details,
 * and the token only works for that subscription, so nobody can look up other customers. It isn't tied
 * to the payment (the customer may retry with another one) and doesn't expire.
 */
final class CheckoutResult
{
    public const STATUSES = ['success', 'failed', 'cancelled', 'timeout'];

    public static function token(string $subscriptionId, string $paymentId = ''): string
    {
        // A key derived from the Razorpay secret, so the secret itself is never used as a token key.
        $key = hash_hmac('sha256', 'checkout-result-link', Config::str('RAZORPAY_KEY_SECRET'), true);
        return substr(hash_hmac('sha256', "$subscriptionId|$paymentId", $key), 0, 32);
    }

    /** Accepts the subscription-only token, and older links whose token also covered the payment id. */
    public static function verify(string $subscriptionId, string $paymentId, string $token): bool
    {
        if ($token === '') {
            return false;
        }
        return hash_equals(self::token($subscriptionId), $token)
            || ($paymentId !== '' && hash_equals(self::token($subscriptionId, $paymentId), $token));
    }

    /** The store's payment page for a subscription that isn't paid yet (same token as the result page). */
    public static function paymentPageUrl(string $subscriptionId): string
    {
        return Config::str('PAYMENT_PAGE_URL') . '?' . http_build_query(['subscription_id' => $subscriptionId, 'token' => self::token($subscriptionId)]);
    }

    /** @param array<string, string|null> $extra e.g. error_code, error_description */
    public static function url(string $status, string $subscriptionId, string $paymentId = '', array $extra = []): string
    {
        $params = ['status' => $status, 'subscription_id' => $subscriptionId, 'payment_id' => $paymentId] + $extra
            + ['token' => self::token($subscriptionId)];
        $params = array_filter($params, static fn ($v) => $v !== null && $v !== '');
        return Config::str('CHECKOUT_RESULT_URL') . '?' . http_build_query($params);
    }
}

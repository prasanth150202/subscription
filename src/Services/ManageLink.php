<?php

declare(strict_types=1);

namespace App\Services;

use App\Config;

/**
 * The customer's "Manage subscription" link (MANAGE_SUBSCRIPTION_URL?subscription_id=…&token=…).
 *
 * The token is an HMAC of the subscription id, so the link only opens that one subscription and
 * can't be guessed or edited to open another. It doesn't expire, because it is sent in emails.
 * Changing RAZORPAY_KEY_SECRET invalidates every link.
 */
final class ManageLink
{
    public static function token(string $subscriptionId): string
    {
        // A key derived from the Razorpay secret, separate from the result-page key.
        $key = hash_hmac('sha256', 'manage-subscription-link', Config::str('RAZORPAY_KEY_SECRET'), true);
        return substr(hash_hmac('sha256', $subscriptionId, $key), 0, 32);
    }

    public static function verify(string $subscriptionId, string $token): bool
    {
        return $token !== '' && hash_equals(self::token($subscriptionId), $token);
    }

    public static function url(string $subscriptionId): string
    {
        return Config::str('MANAGE_SUBSCRIPTION_URL') . '?' . http_build_query([
            'subscription_id' => $subscriptionId,
            'token' => self::token($subscriptionId),
        ]);
    }
}

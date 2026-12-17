<?php

declare(strict_types=1);

namespace App\Routes;

use App\Db;
use App\Http\Request;
use App\Http\Response;
use App\Logger;
use App\Services\CheckoutResult;
use App\Services\Razorpay;

/**
 * POST /api/subscriptions/callback: Razorpay Checkout posts here (form-encoded) when the payment
 * window finishes, then the customer is sent to the result page (CHECKOUT_RESULT_URL):
 *
 * - success: razorpay_payment_id + razorpay_subscription_id + a valid razorpay_signature
 *            → ?status=success&subscription_id=…&payment_id=…&token=…
 * - failure: Razorpay's error[code], error[description], error[reason], error[step], error[source]
 *            and error[metadata] (JSON with payment_id) → ?status=failed&…&error_code=…&error_description=…
 * - a bad signature → ?status=failed&error_code=SIGNATURE_MISMATCH
 *
 * Closing the window or a timeout never reaches the server; the storefront sends the customer to the
 * cancelledUrl / timeoutUrl it got from POST /api/subscriptions. Orders are created by the webhook.
 */
final class Callback
{
    public static function handle(Request $request): void
    {
        $body = $request->body() ?? [];
        $paymentId = self::str($body['razorpay_payment_id'] ?? null);
        $subscriptionId = self::str($body['razorpay_subscription_id'] ?? null);
        $signature = self::str($body['razorpay_signature'] ?? null);
        // POST /api/subscriptions puts the id in the callback URL too, for failures that don't include it.
        $fromUrl = self::safeId(self::str($_GET['subscription_id'] ?? null), 'sub_');

        // Razorpay reports a failed payment with error[...] fields instead of a signature.
        if (isset($body['error']) && is_array($body['error'])) {
            $error = $body['error'];
            $metadata = json_decode(self::str($error['metadata'] ?? null), true);
            $metadata = is_array($metadata) ? $metadata : [];
            $failedPayment = self::str($metadata['payment_id'] ?? null) ?: $paymentId;
            $subscriptionId = $subscriptionId ?: self::str($metadata['subscription_id'] ?? null) ?: $fromUrl;
            Logger::warn('Checkout reported a failed payment', [
                'subscriptionId' => $subscriptionId, 'paymentId' => $failedPayment,
                'code' => self::str($error['code'] ?? null), 'reason' => self::str($error['reason'] ?? null),
            ]);
            Response::redirect(CheckoutResult::url('failed', self::safeId($subscriptionId, 'sub_'), self::safeId($failedPayment, 'pay_'), [
                'error_code' => self::text($error['code'] ?? null, 60),
                'error_reason' => self::text($error['reason'] ?? null, 60),
                'error_step' => self::text($error['step'] ?? null, 60),
                'error_source' => self::text($error['source'] ?? null, 60),
                'error_description' => self::text($error['description'] ?? null, 200),
            ]));
            return;
        }

        $valid = $paymentId !== '' && $subscriptionId !== '' && $signature !== ''
            && Razorpay::verifyCheckoutSignature($paymentId, $subscriptionId, $signature);
        if (!$valid) {
            Logger::warn('Checkout callback had a missing or invalid signature', ['subscriptionId' => $subscriptionId]);
            Response::redirect(CheckoutResult::url('failed', self::safeId($subscriptionId, 'sub_') ?: $fromUrl, '', [
                'error_code' => 'SIGNATURE_MISMATCH',
                'error_description' => 'We could not confirm this payment. If money was deducted, contact us with your payment ID.',
            ]));
            return;
        }

        Db::run(
            'UPDATE "subscription" SET "status" = \'authenticated\', "updatedAt" = now()
             WHERE "razorpaySubscriptionId" = ? AND "status" = \'created\'',
            [$subscriptionId]
        );
        Response::redirect(CheckoutResult::url('success', $subscriptionId, $paymentId));
    }

    private static function str(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    /** Only well-formed Razorpay ids go into the link. */
    private static function safeId(string $id, string $prefix): string
    {
        return preg_match('/^' . $prefix . '[A-Za-z0-9]{6,40}$/', $id) ? $id : '';
    }

    private static function text(mixed $value, int $max): ?string
    {
        $text = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', self::str($value)));
        return $text === '' ? null : mb_substr($text, 0, $max);
    }
}

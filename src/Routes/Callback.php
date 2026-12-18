<?php

declare(strict_types=1);

namespace App\Routes;

use App\Http\Request;
use App\Http\Response;
use App\Logger;
use App\Repo;
use App\Services\CheckoutPayments;
use App\Services\CheckoutResult;
use App\Services\Orders;
use App\Services\Razorpay;

/**
 * POST /api/subscriptions/callback: Razorpay Checkout posts here (form or multipart) when the
 * payment window finishes, then the customer is sent to the result page (CHECKOUT_RESULT_URL).
 *
 * Success:
 * - A valid signature (HMAC_SHA256(payment_id|subscription_id, key secret)), OR
 * - no valid signature, or error[...] fields, BUT Razorpay itself says the payment is captured or
 *   authorized and was made for this subscription (checked via its invoice).
 * → the payment is saved at once, the Shopify order is created when the payment is captured
 *   (Razorpay's "processing" screen stays up meanwhile, at most ORDER_WAIT_SECONDS), then
 *   ?status=success&subscription_id=…&payment_id=…&token=…
 *
 * Failed, only when Razorpay confirms the payment didn't go through, or there's no payment id:
 * → ?status=failed&subscription_id=…&payment_id=…&token=…&error_code=…&error_reason=…&error_description=…
 * Every failed redirect is logged with its reason.
 *
 * Closing the window or a timeout never reaches the server; the storefront sends the customer to the
 * cancelledUrl / timeoutUrl it got from POST /api/subscriptions.
 *
 * The order is created once per payment whether this or the webhook gets there first (a per-payment
 * lock and the unique payment id); the webhook and the daily check cover anything left over.
 */
final class Callback
{
    /** Longest the customer waits here before going to the result page anyway (it keeps polling). */
    private const ORDER_WAIT_SECONDS = 20;

    public static function handle(Request $request): void
    {
        $body = $request->body() ?? [];
        $paymentId = self::safeId(self::str($body['razorpay_payment_id'] ?? null), 'pay_');
        $subscriptionId = self::safeId(self::str($body['razorpay_subscription_id'] ?? null), 'sub_');
        $signature = self::str($body['razorpay_signature'] ?? null);
        // POST /api/subscriptions puts the id in the callback URL too, for failures that don't include it.
        $fromUrl = self::safeId(self::str($_GET['subscription_id'] ?? null), 'sub_');

        // Razorpay reports a failed payment with error[...] fields instead of a signature.
        $error = isset($body['error']) && is_array($body['error']) ? $body['error'] : null;
        if ($error) {
            $metadata = json_decode(self::str($error['metadata'] ?? null), true);
            $metadata = is_array($metadata) ? $metadata : [];
            $paymentId = self::safeId(self::str($metadata['payment_id'] ?? null), 'pay_') ?: $paymentId;
            $subscriptionId = $subscriptionId ?: self::safeId(self::str($metadata['subscription_id'] ?? null), 'sub_');
        }
        $subscriptionId = $subscriptionId ?: $fromUrl;

        $signed = !$error && $paymentId !== '' && $subscriptionId !== '' && $signature !== ''
            && Razorpay::verifyCheckoutSignature($paymentId, $subscriptionId, $signature);

        // Without a valid signature, ask Razorpay before calling it a failure.
        $check = null;
        if ($paymentId !== '' && $subscriptionId !== '') {
            $check = CheckoutPayments::check($subscriptionId, $paymentId);
        }
        if (!$signed && $check && $check['paid']) {
            Logger::warn('Callback had no valid signature, but Razorpay confirms the payment', [
                'subscriptionId' => $subscriptionId, 'paymentId' => $paymentId, 'status' => $check['reason'],
                'signature' => $signature === '' ? 'missing' : 'invalid', 'errorFields' => $error !== null,
            ]);
        }

        if ($signed || ($check && $check['paid'])) {
            self::succeed($subscriptionId, $paymentId, $check['payment'] ?? null);
            return;
        }

        // Failed: Razorpay says it isn't paid, or there is no payment id to check.
        $reason = $paymentId === '' ? 'no payment id' : ($check['reason'] ?? 'no subscription id');
        Logger::warn('Checkout failed', [
            'subscriptionId' => $subscriptionId, 'paymentId' => $paymentId, 'reason' => $reason,
            'code' => $error ? self::str($error['code'] ?? null) : null,
        ]);
        $failureFromRazorpay = $check['payment']['error_description'] ?? null;
        Response::redirect(CheckoutResult::url('failed', $subscriptionId, $paymentId, $error ? [
            'error_code' => self::text($error['code'] ?? null, 60),
            'error_reason' => self::text($error['reason'] ?? null, 60),
            'error_step' => self::text($error['step'] ?? null, 60),
            'error_source' => self::text($error['source'] ?? null, 60),
            'error_description' => self::text($error['description'] ?? $failureFromRazorpay, 200),
        ] : [
            'error_code' => $paymentId === '' ? 'NO_PAYMENT' : 'PAYMENT_NOT_COMPLETED',
            'error_reason' => self::text($check['payment']['error_reason'] ?? null, 60),
            'error_description' => self::text($failureFromRazorpay, 200)
                ?? 'Your payment did not go through. If money was deducted, it is refunded automatically by your bank.',
        ]));
    }

    /** Saves the payment, creates the order if it can, then sends the customer to the success page. */
    private static function succeed(string $subscriptionId, string $paymentId, ?array $rz): void
    {
        $started = microtime(true);
        $timeLeft = static fn (): float => self::ORDER_WAIT_SECONDS - (microtime(true) - $started);
        ignore_user_abort(true);
        set_time_limit(self::ORDER_WAIT_SECONDS + 30);

        try {
            $sub = Repo::subscriptionByRazorpayId($subscriptionId);
            if ($sub) {
                $rz ??= Razorpay::fetchPayment($paymentId);
                // Saved straight away (captured or authorized), so the status page shows "processing".
                $payment = in_array($rz['status'] ?? '', CheckoutPayments::PAID, true) ? CheckoutPayments::record($sub, $rz) : null;

                // Razorpay captures subscription payments automatically; it can take a moment.
                while ($payment && $payment['status'] === 'authorized' && $timeLeft() > 3) {
                    usleep(1_500_000);
                    $rz = Razorpay::fetchPayment($paymentId);
                    if (($rz['status'] ?? '') === 'captured') {
                        $payment = CheckoutPayments::record($sub, $rz);
                    } elseif (($rz['status'] ?? '') !== 'authorized') {
                        break;
                    }
                }

                if ($payment && !$payment['shopifyOrderId'] && $payment['status'] === 'captured'
                    && Orders::fulfilPayment($payment['id']) === null) {
                    // The webhook is creating it right now: wait for it to finish.
                    while ($timeLeft() > 0 && !(Repo::paymentById($payment['id'])['shopifyOrderId'] ?? null)) {
                        usleep(1_000_000);
                    }
                }
            }
        } catch (\Throwable $error) {
            Logger::error('Callback could not record the payment or create the order; the webhook / daily check will', ['paymentId' => $paymentId, 'err' => $error]);
        }

        Response::redirect(CheckoutResult::url('success', $subscriptionId, $paymentId));
    }

    private static function str(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    /** Only well-formed Razorpay ids are used and go into the link. */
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

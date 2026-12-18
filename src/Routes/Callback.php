<?php

declare(strict_types=1);

namespace App\Routes;

use App\Db;
use App\Http\Request;
use App\Http\Response;
use App\Logger;
use App\Repo;
use App\Services\CheckoutResult;
use App\Services\Orders;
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
 * cancelledUrl / timeoutUrl it got from POST /api/subscriptions.
 *
 * On success the Shopify order is created here, before the redirect (the customer keeps seeing
 * Razorpay's "processing" screen meanwhile), so the result page opens with the order ready. The
 * webhook and the daily check still create it if this step fails or takes too long.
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
        self::createOrderNow($subscriptionId, $paymentId);
        Response::redirect(CheckoutResult::url('success', $subscriptionId, $paymentId));
    }

    /** Longest the customer waits here before going to the result page anyway (it keeps polling). */
    private const ORDER_WAIT_SECONDS = 20;

    /** Records the payment and creates its Shopify order now. Never throws: the redirect must happen. */
    private static function createOrderNow(string $subscriptionId, string $paymentId): void
    {
        $started = microtime(true);
        $timeLeft = static fn (): float => self::ORDER_WAIT_SECONDS - (microtime(true) - $started);
        ignore_user_abort(true);
        set_time_limit(self::ORDER_WAIT_SECONDS + 30);
        try {
            $sub = Repo::subscriptionByRazorpayId($subscriptionId);
            if (!$sub) {
                return;
            }
            $payment = Repo::paymentByRazorpayId($paymentId);
            if (!$payment) {
                // Razorpay captures subscription payments automatically; it can take a moment.
                do {
                    $rz = Razorpay::fetchPayment($paymentId);
                    if (($rz['status'] ?? '') === 'captured') {
                        break;
                    }
                    if (($rz['status'] ?? '') !== 'authorized' || $timeLeft() < 3) {
                        Logger::info('Callback left the order to the webhook', ['paymentId' => $paymentId, 'status' => $rz['status'] ?? null]);
                        return;
                    }
                    usleep(1_500_000);
                } while (true);
                Repo::insertPaymentIfNew($sub['id'], $paymentId, (int) $rz['amount'], 'captured', Db::fromUnix($rz['created_at'] ?? null));
                $payment = Repo::paymentByRazorpayId($paymentId);
            }
            if (!$payment || $payment['shopifyOrderId']) {
                return;
            }
            if (Orders::fulfilPayment($payment['id']) !== null) {
                return;
            }
            // The webhook is creating it right now: wait for it to finish.
            while ($timeLeft() > 0) {
                usleep(1_000_000);
                if (Repo::paymentById($payment['id'])['shopifyOrderId'] ?? null) {
                    return;
                }
            }
        } catch (\Throwable $error) {
            Logger::error('Callback could not create the order; the webhook / daily check will', ['paymentId' => $paymentId, 'err' => $error]);
        }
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

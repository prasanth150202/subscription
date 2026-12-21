<?php

declare(strict_types=1);

namespace App\Services;

use App\Db;
use App\Logger;
use App\Repo;

/**
 * Cancels a subscription for the customer (Manage subscription page) or the admin.
 *
 * Policy:
 * - The current month's order has NOT shipped yet: the subscription is cancelled now, that Shopify
 *   order is cancelled (items restocked) and its payment is refunded in full in Razorpay.
 * - It HAS shipped (or there's no paid order to undo): the subscription is cancelled at the end of
 *   the current cycle, so nothing more is charged. Razorpay keeps it "active" until then;
 *   cancelRequestedAt / cancelEffectiveAt record the request, and the subscription.cancelled webhook
 *   marks it cancelled when the cycle ends.
 * - Not active (never paid, paused, failed payments): cancelled now; nothing to refund.
 */
final class Cancellation
{
    /** Shopify fulfilment states that mean nothing has left the warehouse yet. */
    private const NOT_SHIPPED = ['UNFULFILLED', 'SCHEDULED', 'ON_HOLD', 'REQUEST_DECLINED', 'OPEN'];

    /**
     * What cancelling would do to the latest paid order, without changing anything.
     * Calls Shopify when the payment has an order.
     *
     * @return array{payment: array, orderName: ?string, amountPaise: int}|null null when there is nothing to refund
     */
    public static function refundableOrder(array $sub): ?array
    {
        $payments = Repo::paymentsForSubscription($sub['id']);
        $latest = $payments ? $payments[count($payments) - 1] : null;
        if (!$latest || $latest['status'] !== 'captured' || !empty($latest['razorpayRefundId'])) {
            return null;
        }
        if ($latest['shopifyOrderId']) {
            try {
                $order = Shopify::getOrder($latest['shopifyOrderId']);
            } catch (ShopifyError $error) {
                Logger::warn('Could not check the order before cancelling', ['orderId' => $latest['shopifyOrderId'], 'err' => $error->getMessage()]);
                return null; // Can't tell whether it shipped: don't refund.
            }
            if (!$order || $order['cancelledAt'] || !in_array($order['fulfillmentStatus'], self::NOT_SHIPPED, true)) {
                return null;
            }
        }
        return ['payment' => $latest, 'orderName' => $latest['shopifyOrderName'] ?: null, 'amountPaise' => $latest['amountPaise']];
    }

    /**
     * @return array{result: 'scheduled'|'cancelled'|'already_scheduled'|'already_ended', effectiveAt: ?string,
     *               refund: ?array{orderName: ?string, amountPaise: int, refunded: bool, orderCancelled: bool}}
     * @throws RazorpayError
     */
    public static function request(array $sub, string $by, ?string $reason = null, bool $refundUnshipped = true): array
    {
        if (in_array($sub['status'], Repo::FINAL_STATUSES, true)) {
            return ['result' => 'already_ended', 'effectiveAt' => null, 'refund' => null];
        }
        if ($sub['cancelRequestedAt'] && $sub['status'] === 'active') {
            return ['result' => 'already_scheduled', 'effectiveAt' => $sub['cancelEffectiveAt'], 'refund' => null];
        }

        // Razorpay is the source of truth: the stored status can be behind a webhook.
        $rz = Razorpay::fetchSubscription($sub['razorpaySubscriptionId']);
        $status = (string) $rz['status'];
        if (in_array($status, Repo::FINAL_STATUSES, true)) {
            Repo::updateSubscription($sub['id'], ['status' => $status, 'nextChargeAt' => null]);
            return ['result' => 'already_ended', 'effectiveAt' => null, 'refund' => null];
        }

        $refundable = $refundUnshipped ? self::refundableOrder($sub) : null;
        // Cycle end only when there is a delivered (or shipping) month to finish.
        $atCycleEnd = $status === 'active' && $refundable === null;
        // In the plan's final month Razorpay refuses a cycle-end cancel (400), but the plan completes by
        // itself at the end of that month, so recording the request is all that's needed.
        $finalCycle = $atCycleEnd && array_key_exists('remaining_count', $rz) && (int) $rz['remaining_count'] === 0;
        if (!$finalCycle) {
            $rz = Razorpay::cancelSubscription($sub['razorpaySubscriptionId'], $atCycleEnd);
        }
        $now = gmdate('Y-m-d\TH:i:s\Z');
        // End of the paid month. Razorpay's current_end, or the next charge date if that's missing.
        $effectiveAt = $atCycleEnd ? Db::fromUnix($rz['current_end'] ?? $rz['charge_at'] ?? null) : $now;

        Repo::updateSubscription($sub['id'], [
            // An immediate cancel is final even if Razorpay's reply still says "active".
            'status' => $atCycleEnd ? (string) ($rz['status'] ?? $status) : 'cancelled',
            'nextChargeAt' => null,
            'cancelRequestedAt' => $now,
            'cancelEffectiveAt' => $effectiveAt,
            'cancelledBy' => $by,
            'cancelReason' => $reason !== null && $reason !== '' ? mb_substr($reason, 0, 500) : null,
        ]);

        $refund = $refundable ? self::refundOrder($sub, $refundable['payment'], $by) : null;

        Logger::info('Subscription cancellation requested', [
            'razorpaySubscriptionId' => $sub['razorpaySubscriptionId'], 'by' => $by, 'atCycleEnd' => $atCycleEnd,
            'razorpayStatus' => $rz['status'] ?? null, 'refund' => $refund,
        ]);

        if ($by === 'customer') {
            if ($refund) {
                Email::sendCancelledWithRefund($sub['email'], $sub['name'], $refund['orderName'], $refund['amountPaise'], $refund['refunded']);
            } elseif ($atCycleEnd) {
                Email::sendCancellationScheduled($sub['email'], $sub['name'], $effectiveAt);
            }
            Email::sendAdminAlert(
                'Customer cancelled a subscription',
                "{$sub['name']} ({$sub['email']}) cancelled {$sub['razorpaySubscriptionId']}.\n"
                . match (true) {
                    $refund !== null => 'Cancelled now. Order ' . ($refund['orderName'] ?? '(not created yet)') . ' '
                        . ($refund['orderCancelled'] ? 'cancelled' : 'NOT cancelled, cancel it in Shopify') . ', '
                        . self::rupees($refund['amountPaise']) . ' ' . ($refund['refunded'] ? 'refunded' : 'NOT refunded, refund it in Razorpay') . '.',
                    $atCycleEnd => 'Ends after the current month' . ($effectiveAt ? " ($effectiveAt)" : '') . '.',
                    default => "Cancelled immediately (it was $status).",
                }
                . ($reason ? "\nReason: $reason" : '')
            );
        }

        return ['result' => $atCycleEnd ? 'scheduled' : 'cancelled', 'effectiveAt' => $effectiveAt, 'refund' => $refund];
    }

    /**
     * Refunds a payment in Razorpay and cancels its Shopify order. Each step is recorded on the
     * payment, so calling it again only retries what failed.
     *
     * @return array{orderName: ?string, amountPaise: int, refunded: bool, orderCancelled: bool}
     */
    public static function refundOrder(array $sub, array $payment, string $by): array
    {
        $refunded = !empty($payment['razorpayRefundId']);
        if (!$refunded) {
            try {
                $refund = Razorpay::refundPayment($payment['razorpayPaymentId'], [
                    'reason' => 'Subscription cancelled before the order shipped',
                    'subscription_id' => $sub['razorpaySubscriptionId'],
                    'cancelled_by' => $by,
                ]);
                Repo::updatePayment($payment['id'], [
                    'status' => 'refunded',
                    'razorpayRefundId' => (string) $refund['id'],
                    'refundedAt' => gmdate('Y-m-d\TH:i:s\Z'),
                    'refundStatus' => isset($refund['status']) ? (string) $refund['status'] : null,
                    'refundBankRef' => Razorpay::refundBankRef($refund),
                    'refundCheckedAt' => gmdate('Y-m-d\TH:i:s\Z'),
                ]);
                $refunded = true;
            } catch (RazorpayError $error) {
                Logger::error('Refund failed', ['paymentId' => $payment['razorpayPaymentId'], 'err' => $error->getMessage()]);
                if (!$payment['shopifyOrderId']) {
                    // Stop the webhook / daily check from creating an order for a cancelled month.
                    Repo::updatePayment($payment['id'], ['status' => 'refund_pending']);
                }
            }
        }

        $orderCancelled = !empty($payment['orderCancelledAt']);
        if ($payment['shopifyOrderId'] && !$orderCancelled) {
            try {
                Shopify::cancelOrder($payment['shopifyOrderId'], "Subscription {$sub['razorpaySubscriptionId']} cancelled by $by before shipping. "
                    . ($refunded ? "Refunded in Razorpay ({$payment['razorpayPaymentId']})." : 'Refund pending in Razorpay.'));
                Repo::updatePayment($payment['id'], ['orderCancelledAt' => gmdate('Y-m-d\TH:i:s\Z')]);
                $orderCancelled = true;
            } catch (ShopifyError $error) {
                Logger::error('Shopify order cancel failed', ['order' => $payment['shopifyOrderName'], 'err' => $error->getMessage()]);
            }
        }

        if (!$refunded || ($payment['shopifyOrderId'] && !$orderCancelled)) {
            Email::sendAdminAlert(
                'Refund or order cancel needs attention',
                "Subscription {$sub['razorpaySubscriptionId']} was cancelled before its order shipped.\n"
                . 'Razorpay refund of ' . self::rupees($payment['amountPaise']) . " for {$payment['razorpayPaymentId']}: " . ($refunded ? 'done' : 'FAILED, refund it in the Razorpay dashboard') . "\n"
                . 'Shopify order ' . ($payment['shopifyOrderName'] ?: '(none)') . ': ' . ($orderCancelled || !$payment['shopifyOrderId'] ? 'cancelled' : 'NOT cancelled, cancel it in Shopify')
            );
        }

        return ['orderName' => $payment['shopifyOrderName'] ?: null, 'amountPaise' => $payment['amountPaise'], 'refunded' => $refunded, 'orderCancelled' => $orderCancelled];
    }

    private static function rupees(int $paise): string
    {
        return '₹' . number_format($paise / 100, 2, '.', '');
    }
}

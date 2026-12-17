<?php

declare(strict_types=1);

namespace App\Services;

use App\Db;
use App\Logger;
use App\Repo;

/**
 * Cancels a subscription for the customer (Manage subscription page) or the admin.
 *
 * Policy: an active subscription is cancelled at the end of the current cycle. The month already
 * paid for keeps its order and nothing is charged after that. Razorpay keeps the subscription
 * "active" until then, so cancelRequestedAt / cancelEffectiveAt record the request, and the
 * subscription.cancelled webhook moves it to "cancelled" when the cycle ends.
 *
 * A subscription that isn't active (never paid, paused, or with failed payments) has no paid month
 * to finish, so it is cancelled at once.
 */
final class Cancellation
{
    /**
     * @return array{result: 'scheduled'|'cancelled'|'already_scheduled'|'already_ended', effectiveAt: ?string}
     * @throws RazorpayError
     */
    public static function request(array $sub, string $by, ?string $reason = null): array
    {
        if (in_array($sub['status'], Repo::FINAL_STATUSES, true)) {
            return ['result' => 'already_ended', 'effectiveAt' => null];
        }
        if ($sub['cancelRequestedAt'] && $sub['status'] === 'active') {
            return ['result' => 'already_scheduled', 'effectiveAt' => $sub['cancelEffectiveAt']];
        }

        // Razorpay is the source of truth: the stored status can be behind a webhook.
        $rz = Razorpay::fetchSubscription($sub['razorpaySubscriptionId']);
        $status = (string) $rz['status'];
        if (in_array($status, Repo::FINAL_STATUSES, true)) {
            Repo::updateSubscription($sub['id'], ['status' => $status, 'nextChargeAt' => null]);
            return ['result' => 'already_ended', 'effectiveAt' => null];
        }

        $atCycleEnd = $status === 'active';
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
            'status' => (string) ($rz['status'] ?? $status),
            // No more charges are coming, either way.
            'nextChargeAt' => null,
            'cancelRequestedAt' => $now,
            'cancelEffectiveAt' => $effectiveAt,
            'cancelledBy' => $by,
            'cancelReason' => $reason !== null && $reason !== '' ? mb_substr($reason, 0, 500) : null,
        ]);

        Logger::info('Subscription cancellation requested', [
            'razorpaySubscriptionId' => $sub['razorpaySubscriptionId'], 'by' => $by,
            'atCycleEnd' => $atCycleEnd, 'razorpayStatus' => $rz['status'] ?? null,
        ]);

        if ($by === 'customer') {
            if ($atCycleEnd) {
                Email::sendCancellationScheduled($sub['email'], $sub['name'], $effectiveAt);
            }
            // An immediate cancel is confirmed by the subscription.cancelled webhook email.
            Email::sendAdminAlert(
                'Customer cancelled a subscription',
                "{$sub['name']} ({$sub['email']}) cancelled {$sub['razorpaySubscriptionId']}.\n"
                . ($atCycleEnd ? 'Ends after the current month' . ($effectiveAt ? " ($effectiveAt)" : '') . '.' : 'Cancelled immediately (it was ' . $status . ').')
                . ($reason ? "\nReason: $reason" : '')
            );
        }

        return ['result' => $atCycleEnd ? 'scheduled' : 'cancelled', 'effectiveAt' => $effectiveAt];
    }
}

<?php

declare(strict_types=1);

namespace App\Services;

use App\Db;
use App\Logger;
use App\Repo;

/**
 * Checks a checkout payment with Razorpay and records it, for the checkout callback and the
 * status page. Razorpay is asked directly, so a missing or bad signature never turns a real
 * payment into a "failed" page, and a payment from another subscription is never accepted.
 */
final class CheckoutPayments
{
    /** Razorpay statuses that mean the customer has paid (captured) or is about to be (authorized). */
    public const PAID = ['captured', 'authorized'];

    /**
     * The Razorpay payment, if it is paid or authorized AND was made for this subscription.
     *
     * @return array{payment: ?array, paid: bool, reason: string}
     */
    public static function check(string $subscriptionId, string $paymentId): array
    {
        try {
            $rz = Razorpay::fetchPayment($paymentId);
        } catch (RazorpayError $error) {
            return ['payment' => null, 'paid' => false, 'reason' => 'Razorpay lookup failed: ' . $error->getMessage()];
        }
        // Ownership first: details of another subscription's payment are never used or shown.
        try {
            $owner = Razorpay::subscriptionIdOfPayment($rz);
        } catch (RazorpayError $error) {
            return ['payment' => null, 'paid' => false, 'reason' => 'Invoice lookup failed: ' . $error->getMessage()];
        }
        if ($owner !== $subscriptionId) {
            return ['payment' => null, 'paid' => false, 'reason' => 'payment belongs to ' . ($owner ?? 'no subscription')];
        }
        $status = (string) ($rz['status'] ?? '');
        if (!in_array($status, self::PAID, true)) {
            return ['payment' => $rz, 'paid' => false, 'reason' => "payment is $status"];
        }
        return ['payment' => $rz, 'paid' => true, 'reason' => $status];
    }

    /** Saves a checked payment (captured or authorized) and returns the database row. */
    public static function record(array $sub, array $rz): ?array
    {
        $status = (string) $rz['status'];
        if (Repo::insertPaymentIfNew($sub['id'], (string) $rz['id'], (int) $rz['amount'], $status, Db::fromUnix($rz['created_at'] ?? null))) {
            Logger::info('Recorded checkout payment', ['paymentId' => $rz['id'], 'status' => $status]);
        }
        if (in_array($sub['status'], ['created'], true)) {
            Repo::updateSubscription($sub['id'], ['status' => 'authenticated']);
        }
        return Repo::paymentByRazorpayId((string) $rz['id']);
    }
}

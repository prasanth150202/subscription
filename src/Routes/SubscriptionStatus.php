<?php

declare(strict_types=1);

namespace App\Routes;

use App\Http\Request;
use App\Http\Response;
use App\Logger;
use App\Repo;
use App\Services\CheckoutResult;
use App\Services\ManageLink;
use App\Services\Razorpay;
use App\Services\RazorpayError;

/**
 * GET /api/subscriptions/status?subscription_id=…&payment_id=…&token=…
 *
 * For the storefront result page. The token comes from the result-page link, so it only opens that
 * subscription. No email, phone or address is returned.
 *
 * `state` tells the page what to show:
 * - confirmed         paid and the Shopify order exists (order.name is set)
 * - processing        paid, the order is being created (webhook not processed yet): poll again
 * - awaiting_payment  not paid yet (window closed, timed out, or still open somewhere); paymentLink
 *                     is Razorpay's page to finish paying this same subscription
 * - payment_problem   Razorpay is retrying or has stopped after failed charges
 * - paused / ended    paused, or cancelled / completed / expired
 */
final class SubscriptionStatus
{
    public const LABELS = [
        'created' => 'Waiting for payment',
        'authenticated' => 'Authorised',
        'active' => 'Active',
        'pending' => 'Payment retrying',
        'halted' => 'Payments failed',
        'paused' => 'Paused',
        'cancelled' => 'Cancelled',
        'completed' => 'Completed',
        'expired' => 'Expired',
    ];

    public static function handle(Request $request): void
    {
        $subscriptionId = is_string($_GET['subscription_id'] ?? null) ? trim($_GET['subscription_id']) : '';
        $paymentId = is_string($_GET['payment_id'] ?? null) ? trim($_GET['payment_id']) : '';
        $token = is_string($_GET['token'] ?? null) ? trim($_GET['token']) : '';

        if (!preg_match('/^sub_[A-Za-z0-9]{6,40}$/', $subscriptionId) || ($paymentId !== '' && !preg_match('/^pay_[A-Za-z0-9]{6,40}$/', $paymentId))) {
            Response::json(['error' => 'Invalid link'], 400);
            return;
        }
        if (!CheckoutResult::verify($subscriptionId, $paymentId, $token)) {
            Response::json(['error' => 'Invalid or expired link'], 403);
            return;
        }
        $s = Repo::subscriptionByRazorpayId($subscriptionId);
        if (!$s) {
            Response::json(['error' => 'Subscription not found'], 404);
            return;
        }

        $items = Repo::subscriptionItems($s['id']);
        $payments = Repo::paymentsForSubscription($s['id']);

        // The payment to show: the one in the link if it belongs here, otherwise the latest one.
        $payment = null;
        foreach ($payments as $p) {
            if ($paymentId === '' || $p['razorpayPaymentId'] === $paymentId) {
                $payment = $p;
            }
        }

        // Method details (UPI, card ••••1234, ...) and, before the webhook arrives, the amount.
        $rzPayment = null;
        $lookup = $payment['razorpayPaymentId'] ?? $paymentId;
        if ($lookup !== '' && ($payment === null || $payment['shopifyOrderName'])) {
            try {
                $rzPayment = Razorpay::fetchPayment($lookup);
            } catch (RazorpayError $error) {
                Logger::warn('Status page could not load the payment from Razorpay', ['paymentId' => $lookup, 'err' => $error->getMessage()]);
            }
        }

        $status = (string) $s['status'];
        $paidInRazorpay = $rzPayment && in_array($rzPayment['status'] ?? '', ['authorized', 'captured'], true);
        $state = match (true) {
            $payment !== null && (bool) $payment['shopifyOrderName'] => 'confirmed',
            $payment !== null || $paidInRazorpay || in_array($status, ['authenticated', 'active'], true) && $paymentId !== '' => 'processing',
            in_array($status, ['pending', 'halted'], true) => 'payment_problem',
            $status === 'paused' => 'paused',
            in_array($status, Repo::FINAL_STATUSES, true) => 'ended',
            default => 'awaiting_payment',
        };

        $paymentOut = null;
        if ($payment !== null || $rzPayment !== null) {
            $paymentOut = [
                'id' => $payment['razorpayPaymentId'] ?? (string) ($rzPayment['id'] ?? $paymentId),
                'amountPaise' => $payment['amountPaise'] ?? (int) ($rzPayment['amount'] ?? 0),
                'status' => $payment['status'] ?? (string) ($rzPayment['status'] ?? ''),
                'method' => $rzPayment['method'] ?? null,
                'methodLabel' => $rzPayment ? self::methodLabel($rzPayment) : null,
                'paidAt' => $payment['paidAt'] ?? (isset($rzPayment['created_at']) ? gmdate('Y-m-d\TH:i:s\Z', (int) $rzPayment['created_at']) : null),
                'failureReason' => $rzPayment['error_description'] ?? null,
            ];
        }

        // Not paid yet: the same subscription's Razorpay page, so "Try again" doesn't create a second one.
        $paymentLink = null;
        if ($state === 'awaiting_payment' && $status === 'created') {
            try {
                $paymentLink = Razorpay::fetchSubscription($subscriptionId)['short_url'] ?? null;
            } catch (RazorpayError $error) {
                Logger::warn('Status page could not load the payment link', ['subscriptionId' => $subscriptionId, 'err' => $error->getMessage()]);
            }
        }

        $firstName = explode(' ', trim((string) $s['name']))[0] ?? '';
        Response::json([
            'state' => $state,
            'subscription' => [
                'id' => $s['razorpaySubscriptionId'],
                'status' => $status,
                'statusLabel' => self::LABELS[$status] ?? $status,
                'planMonths' => $s['planMonths'],
                'discountPercent' => $s['discountPercent'],
                'basketTotalPaise' => $s['basketTotalPaise'],
                'monthlyAmountPaise' => $s['monthlyAmountPaise'],
                'chargesPaid' => count($payments),
                'chargesTotal' => $s['planMonths'],
                'nextChargeAt' => $s['nextChargeAt'],
                'createdAt' => $s['createdAt'],
            ],
            'customer' => ['firstName' => $firstName],
            'items' => array_map(static fn (array $l): array => [
                'title' => $l['title'],
                'quantity' => $l['quantity'],
                'unitPricePaise' => $l['unitPricePaise'],
                'lineTotalPaise' => $l['unitPricePaise'] * $l['quantity'],
            ], $items),
            'payment' => $paymentOut,
            'order' => $payment && $payment['shopifyOrderName'] ? ['name' => $payment['shopifyOrderName']] : null,
            'paymentLink' => $paymentLink,
            // The customer's Manage subscription page (view or cancel), once it has been paid.
            'manageUrl' => in_array($state, ['confirmed', 'processing', 'payment_problem', 'paused'], true) ? ManageLink::url($s['razorpaySubscriptionId']) : null,
            'checkedAt' => gmdate('Y-m-d\TH:i:s\Z'),
        ]);
    }

    /** "UPI · s•••@razorpay", "Visa card •••• 1111", "Netbanking · HDFC", ... without full card or UPI details. */
    private static function methodLabel(array $p): string
    {
        $method = (string) ($p['method'] ?? '');
        switch ($method) {
            case 'upi':
                $vpa = (string) ($p['vpa'] ?? ($p['upi']['vpa'] ?? ''));
                $at = strpos($vpa, '@');
                return 'UPI' . ($at ? ' · ' . mb_substr($vpa, 0, 1) . '•••' . substr($vpa, $at) : '');
            case 'card':
                $card = is_array($p['card'] ?? null) ? $p['card'] : [];
                $network = trim((string) ($card['network'] ?? ''));
                $last4 = (string) ($card['last4'] ?? '');
                return trim(($network !== '' ? "$network " : '') . 'card' . ($last4 !== '' ? " •••• $last4" : ''));
            case 'netbanking':
                return 'Netbanking' . (!empty($p['bank']) ? ' · ' . $p['bank'] : '');
            case 'wallet':
                return 'Wallet' . (!empty($p['wallet']) ? ' · ' . $p['wallet'] : '');
            case 'emandate':
                return 'Bank mandate' . (!empty($p['bank']) ? ' · ' . $p['bank'] : '');
            default:
                return $method !== '' ? ucfirst($method) : 'Online payment';
        }
    }
}

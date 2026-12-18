<?php

declare(strict_types=1);

namespace App\Routes;

use App\Http\Request;
use App\Http\Response;
use App\Logger;
use App\Repo;
use App\Services\Cancellation;
use App\Services\ManageLink;
use App\Services\RazorpayError;

/**
 * The customer's "Manage subscription" page (MANAGE_SUBSCRIPTION_URL), opened from the link in
 * their emails or on the result page. The token in the link only opens that one subscription.
 *
 * GET  /api/subscriptions/manage?subscription_id=…&token=…
 * POST /api/subscriptions/cancel   {"subscription_id": "…", "token": "…", "reason": "optional text"}
 * POST /api/subscriptions/lookup   {"order": "HE5413" (or #1031), "contact": "email or phone"}
 *      For customers without the link: the order number plus the email or phone used at checkout.
 *      Returns subscription_id + token (then use the calls above) and the same details as GET.
 *
 * No email, phone or address is returned.
 */
final class ManageSubscription
{
    /** GET /api/subscriptions/manage */
    public static function show(Request $request): void
    {
        $sub = self::authorised($_GET['subscription_id'] ?? null, $_GET['token'] ?? null);
        if ($sub) {
            Response::json(self::view($sub));
        }
    }

    /** POST /api/subscriptions/lookup */
    public static function lookup(Request $request): void
    {
        $body = $request->body() ?? [];
        $order = is_string($body['order'] ?? null) ? trim($body['order']) : '';
        $contact = is_string($body['contact'] ?? null) ? trim($body['contact']) : '';

        $fields = [];
        // Order names depend on the store's settings: #1031, HE5413, #HE-5413… Ignore #, spaces and capitals.
        $orderKey = Repo::orderNameKey($order);
        if (!preg_match('/^[A-Z0-9][A-Z0-9-]{0,29}$/', $orderKey) || !preg_match('/\d/', $orderKey)) {
            $fields['order'] = 'Enter the order number from your confirmation email, e.g. HE5413';
        }
        $isEmail = str_contains($contact, '@');
        $digits = preg_replace('/\D+/', '', $contact);
        if ($isEmail ? filter_var($contact, FILTER_VALIDATE_EMAIL) === false : strlen((string) $digits) < 10) {
            $fields['contact'] = 'Enter the email address or 10-digit phone number you used when subscribing';
        }
        if ($fields) {
            Response::json(['error' => 'Please check the highlighted fields', 'fields' => $fields], 400);
            return;
        }

        // One answer for every mismatch, so the form can't be used to find out which orders or emails exist.
        $notFound = static fn () => Response::json(['error' => "We couldn't find a subscription with that order number and email or phone. Check both and try again."], 404);
        $payment = Repo::paymentByOrderName($orderKey);
        $sub = $payment ? Repo::subscriptionById($payment['subscriptionId']) : null;
        if (!$sub) {
            $notFound();
            return;
        }
        $matches = $isEmail
            ? strcasecmp(trim((string) $sub['email']), $contact) === 0
            : substr((string) preg_replace('/\D+/', '', (string) $sub['phone']), -10) === substr((string) $digits, -10);
        if (!$matches) {
            Logger::info('Subscription lookup did not match', ['order' => $orderKey, 'by' => $isEmail ? 'email' : 'phone']);
            $notFound();
            return;
        }

        Response::json([
            'subscription_id' => $sub['razorpaySubscriptionId'],
            'token' => ManageLink::token($sub['razorpaySubscriptionId']),
            'manageUrl' => ManageLink::url($sub['razorpaySubscriptionId']),
        ] + self::view($sub));
    }

    /** POST /api/subscriptions/cancel */
    public static function cancel(Request $request): void
    {
        $body = $request->body() ?? [];
        $sub = self::authorised($body['subscription_id'] ?? null, $body['token'] ?? null);
        if (!$sub) {
            return;
        }
        $reason = is_string($body['reason'] ?? null) ? trim(strip_tags($body['reason'])) : null;

        try {
            $outcome = Cancellation::request($sub, 'customer', $reason);
        } catch (RazorpayError $error) {
            Logger::error('Customer cancellation failed in Razorpay', ['razorpaySubscriptionId' => $sub['razorpaySubscriptionId'], 'err' => $error->getMessage()]);
            Response::json(['error' => 'We could not cancel your subscription right now. Please try again in a few minutes, or contact us.'], 502);
            return;
        }

        $refund = $outcome['refund'];
        $messages = [
            'scheduled' => 'Your subscription is cancelled. It ends after the month you have already paid for, and you will not be charged again.',
            'cancelled' => $refund
                ? 'Your subscription is cancelled. ' . ($refund['orderName'] ? "Order {$refund['orderName']} is cancelled and " : '')
                    . self::money($refund['amountPaise']) . ($refund['refunded']
                        ? ' has been refunded to your original payment method (usually 5–7 working days).'
                        : ' will be refunded to your original payment method shortly.')
                : 'Your subscription is cancelled. You will not be charged again.',
            'already_scheduled' => 'Your subscription is already set to end after the current month.',
            'already_ended' => 'This subscription has already ended.',
        ];
        Response::json([
            'result' => $outcome['result'],
            'effectiveAt' => $outcome['effectiveAt'],
            'refund' => $refund,
            'message' => $messages[$outcome['result']],
        ] + self::view(Repo::subscriptionById($sub['id']) ?? $sub));
    }

    /** Checks the id and token; sends the error response and returns null when they don't match. */
    private static function authorised(mixed $subscriptionId, mixed $token): ?array
    {
        $subscriptionId = is_string($subscriptionId) ? trim($subscriptionId) : '';
        $token = is_string($token) ? trim($token) : '';
        if (!preg_match('/^sub_[A-Za-z0-9]{6,40}$/', $subscriptionId)) {
            Response::json(['error' => 'Invalid link'], 400);
            return null;
        }
        if (!ManageLink::verify($subscriptionId, $token)) {
            Response::json(['error' => 'Invalid or expired link'], 403);
            return null;
        }
        $sub = Repo::subscriptionByRazorpayId($subscriptionId);
        if (!$sub) {
            Response::json(['error' => 'Subscription not found'], 404);
            return null;
        }
        return $sub;
    }

    /** What the page shows, including whether (and how) the customer can cancel. */
    private static function view(array $s): array
    {
        $status = (string) $s['status'];
        $payments = Repo::paymentsForSubscription($s['id']);
        $items = Repo::subscriptionItems($s['id']);
        $ended = in_array($status, Repo::FINAL_STATUSES, true);
        $scheduled = !$ended && $s['cancelRequestedAt'] !== null;

        // state: what the page should show.
        $state = match (true) {
            $ended => 'ended',
            $scheduled => 'cancel_scheduled',
            $status === 'active' => 'active',
            $status === 'created' => 'awaiting_payment',
            default => 'other', // authenticated, pending, halted, paused
        };
        $canCancel = !$ended && !$scheduled;
        // An order that hasn't shipped is cancelled and refunded; otherwise the paid month finishes.
        $refundable = $canCancel && $status === 'active' ? Cancellation::refundableOrder($s) : null;
        $cancelMode = $canCancel ? ($status === 'active' && !$refundable ? 'cycle_end' : 'now') : null;
        $cancelNotice = $refundable ? 'Your subscription will be cancelled straight away. '
            . ($refundable['orderName'] ? "Order {$refundable['orderName']} hasn't shipped yet, so it will be cancelled and " : 'Your latest payment of ')
            . self::money($refundable['amountPaise']) . ' refunded to your original payment method (usually 5–7 working days).'
            : match ($cancelMode) {
            'cycle_end' => 'Your subscription will end after the month you have already paid for'
                . ($s['nextChargeAt'] ? ' (' . self::date($s['nextChargeAt']) . ')' : '')
                . '. That order is still delivered, and you will not be charged again.',
            'now' => 'Your subscription will be cancelled straight away. You will not be charged again.',
            default => null,
        };

        $chargesPaid = count($payments);
        $firstName = explode(' ', trim((string) $s['name']))[0] ?? '';
        return [
            'state' => $state,
            'subscription' => [
                'id' => $s['razorpaySubscriptionId'],
                'status' => $status,
                'statusLabel' => $scheduled ? 'Ends after this month' : (SubscriptionStatus::LABELS[$status] ?? $status),
                'planMonths' => $s['planMonths'],
                'discountPercent' => $s['discountPercent'],
                'basketTotalPaise' => $s['basketTotalPaise'],
                'monthlyAmountPaise' => $s['monthlyAmountPaise'],
                'chargesPaid' => $chargesPaid,
                'chargesTotal' => $s['planMonths'],
                'chargesRemaining' => $s['planMonths'] !== null && !$ended && !$scheduled ? max(0, $s['planMonths'] - $chargesPaid) : 0,
                'nextChargeAt' => $ended || $scheduled ? null : $s['nextChargeAt'],
                'createdAt' => $s['createdAt'],
            ],
            'customer' => ['firstName' => $firstName],
            'items' => array_map(static fn (array $l): array => [
                'title' => $l['title'],
                'quantity' => $l['quantity'],
                'unitPricePaise' => $l['unitPricePaise'],
                'lineTotalPaise' => $l['unitPricePaise'] * $l['quantity'],
            ], $items),
            'orders' => array_values(array_map(static fn (array $p): array => [
                'name' => $p['shopifyOrderName'] ?: null,
                'amountPaise' => $p['amountPaise'],
                'paidAt' => $p['paidAt'],
                'cancelled' => !empty($p['orderCancelledAt']),
                'refunded' => !empty($p['razorpayRefundId']),
            ], $payments)),
            'cancellation' => [
                'requested' => $s['cancelRequestedAt'] !== null,
                'requestedAt' => $s['cancelRequestedAt'],
                'effectiveAt' => $s['cancelEffectiveAt'],
                'by' => $s['cancelledBy'] ?? null,
            ],
            'canCancel' => $canCancel,
            'cancelMode' => $cancelMode,
            'cancelNotice' => $cancelNotice,
            // Set when cancelling now would cancel the current order and refund it.
            'refundOnCancel' => $refundable ? ['orderName' => $refundable['orderName'], 'amountPaise' => $refundable['amountPaise']] : null,
        ];
    }

    private static function money(int $paise): string
    {
        return '₹' . number_format($paise / 100, 2, '.', ',');
    }

    private static function date(string $iso): string
    {
        return (new \DateTimeImmutable($iso))->setTimezone(new \DateTimeZone('Asia/Kolkata'))->format('j F Y');
    }
}

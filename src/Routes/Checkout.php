<?php

declare(strict_types=1);

namespace App\Routes;

use App\Http\Request;
use App\Http\Response;
use App\Logger;
use App\Repo;
use App\Services\CheckoutResult;
use App\Services\SavedCustomer;

/**
 * The two storefront steps around paying:
 *
 * - POST /api/customers/lookup {email} or {phone}: finds a returning customer and answers with a masked
 *   preview and a token (see SavedCustomer). The real details never reach the browser.
 * - GET /api/subscriptions/checkout?subscription_id=…&token=…: what the payment page needs to open
 *   Razorpay Checkout for a subscription the basket page just created.
 */
final class Checkout
{
    public static function customerLookup(Request $request): void
    {
        header('Cache-Control: no-store');
        $body = $request->body();
        $email = is_array($body) && is_string($body['email'] ?? null) ? strtolower(trim($body['email'])) : '';
        $digits = is_array($body) && is_string($body['phone'] ?? null) ? (string) preg_replace('/\D/', '', $body['phone']) : '';
        $phone10 = (string) preg_replace('/^(91|0)(?=\d{10}$)/', '', $digits);
        $email = $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) && strlen($email) <= 120 ? $email : null;
        $phone10 = preg_match('/^[6-9]\d{9}$/', $phone10) ? $phone10 : null;
        if ($email === null && $phone10 === null) {
            Response::json(['error' => 'Enter your email or 10-digit mobile number'], 400);
            return;
        }

        $found = SavedCustomer::find($email, $phone10);
        if (!$found) {
            Response::json(['found' => false]);
            return;
        }
        Logger::info('Returning customer found', ['source' => $found['source']]);
        Response::json(['found' => true, 'savedDetailsToken' => SavedCustomer::token($found)] + SavedCustomer::preview($found));
    }

    public static function paymentDetails(Request $request): void
    {
        header('Cache-Control: no-store');
        $id = is_string($_GET['subscription_id'] ?? null) ? trim($_GET['subscription_id']) : '';
        $token = is_string($_GET['token'] ?? null) ? trim($_GET['token']) : '';
        if (!preg_match('/^sub_[A-Za-z0-9]{6,40}$/', $id)) {
            Response::json(['error' => 'Invalid link'], 400);
            return;
        }
        if (!CheckoutResult::verify($id, '', $token)) {
            Response::json(['error' => 'Invalid or expired link'], 403);
            return;
        }
        $details = Repo::subscriptionWithDetails($id);
        if (!$details) {
            Response::json(['error' => 'Subscription not found'], 404);
            return;
        }
        [$s, $items, $payments] = $details;

        $paid = array_filter($payments, static fn (array $p): bool => in_array($p['status'], ['captured', 'authorized', 'refunded', 'refund_pending'], true));
        if ($s['status'] !== 'created' || $paid) {
            // Paid already (or ended): the result page shows the order, or why it can't be paid.
            Response::json(['state' => $paid || in_array($s['status'], ['authenticated', 'active'], true) ? 'paid' : 'closed',
                'resultUrl' => CheckoutResult::url($paid ? 'success' : 'cancelled', $id)]);
            return;
        }

        $months = $s['planMonths'];
        $monthly = $s['monthlyAmountPaise'];
        $quantity = array_sum(array_column($items, 'quantity'));
        $itemsText = $quantity === 1 && $items ? $items[0]['title'] : "$quantity items";
        $response = CreateSubscription::checkoutResponse(
            ['id' => $id],
            ['name' => $s['name'], 'email' => $s['email'], 'phone' => $s['phone']],
            $months ? "$months-month subscription" : 'Subscription',
            $months && $monthly !== null ? "$itemsText · ₹" . number_format($monthly / 100, 2) . "/month for $months months" : $itemsText
        );
        unset($response['shortUrl'], $response['paymentPageUrl']);
        Response::json(['state' => 'ready'] + $response + ['plan' => [
            'months' => $months,
            'discountPercent' => $s['discountPercent'],
            'basketTotalPaise' => $s['basketTotalPaise'],
            'monthlyAmountPaise' => $monthly,
            'items' => array_map(static fn (array $i): array => ['title' => $i['title'], 'quantity' => $i['quantity'], 'unitPricePaise' => $i['unitPricePaise']], $items),
        ]]);
    }
}

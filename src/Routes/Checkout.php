<?php

declare(strict_types=1);

namespace App\Routes;

use App\Http\Request;
use App\Http\Response;
use App\Logger;
use App\Repo;
use App\Services\CheckoutResult;

/**
 * The two storefront steps around paying:
 *
 * - POST /api/customers/lookup {email, phone}: a returning customer's name and delivery address, so the
 *   basket form fills itself. Both must match the same earlier subscription or store customer;
 *   otherwise the answer is just {found: false}, the same as for a new customer.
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
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 120 || !preg_match('/^[6-9]\d{9}$/', $phone10)) {
            Response::json(['error' => 'Enter a valid email and 10-digit mobile number'], 400);
            return;
        }

        $found = Repo::savedCustomerDetails($email, '+91' . $phone10);
        $source = 'subscription';
        if (!$found || empty($found['address']['address1'])) {
            try {
                $shop = \App\Services\Shopify::savedCustomerDetails($email, $phone10);
                if ($shop && (!$found || !empty($shop['address']['address1']))) {
                    [$found, $source] = [$shop, 'store'];
                }
            } catch (\Throwable $error) {
                // A Shopify hiccup only means the customer types their address.
                Logger::warn('Customer lookup in Shopify failed', ['err' => $error->getMessage()]);
            }
        }
        if (!$found) {
            Response::json(['found' => false]);
            return;
        }
        $a = $found['address'];
        $clean = static fn ($v, int $max): string => mb_substr(trim((string) ($v ?? '')), 0, $max);
        Logger::info('Returning customer details filled', ['source' => $source]);
        Response::json([
            'found' => true,
            'name' => $clean($found['name'], 80),
            'shippingAddress' => [
                'address1' => $clean($a['address1'] ?? '', 120),
                'address2' => $clean($a['address2'] ?? '', 120),
                'city' => $clean($a['city'] ?? '', 60),
                'provinceCode' => strtoupper($clean($a['provinceCode'] ?? '', 3)),
                'zip' => (string) preg_replace('/\D/', '', $clean($a['zip'] ?? '', 10)),
            ],
        ]);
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

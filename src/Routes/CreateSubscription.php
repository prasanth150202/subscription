<?php

declare(strict_types=1);

namespace App\Routes;

use App\Config;
use App\Http\Fields;
use App\Http\Request;
use App\Http\Response;
use App\Logger;
use App\Repo;
use App\Services\BasketError;
use App\Services\BasketSubscriptions;
use App\Services\CheckoutResult;
use App\Services\Razorpay;
use App\Services\RazorpayError;
use App\Services\SavedCustomer;
use App\Services\Shopify;

/**
 * POST /api/subscriptions: the storefront starts a subscription.
 *
 * Two request shapes:
 * - Basket (has `items`): several products with quantities and a plan length (`planMonths`). The server
 *   prices the basket from Shopify, applies the discount from SUBSCRIPTION_PLANS and creates the Razorpay
 *   plan itself. Every monthly charge creates one Shopify order with all the products.
 * - Single product (has `planId` + `shopifyVariantId`, no `items`): an existing Razorpay plan whose amount
 *   must equal the variant price. This is the original API and still works.
 */
final class CreateSubscription
{
    private const MAX_LINES = 20;
    private const MAX_QUANTITY = 99;
    private const MAX_TOTAL_QUANTITY = 100;

    public static function handle(Request $request): void
    {
        $body = $request->body();
        if (is_array($body) && array_key_exists('items', $body)) {
            self::handleBasket($body);
            return;
        }

        $fields = new Fields();
        $input = is_array($body) ? self::validateSingle($body, $fields) : null;
        if ($input === null || !$fields->ok()) {
            Response::json(['error' => 'Invalid request', 'fields' => $fields->errors()], 400);
            return;
        }

        try {
            $plan = Razorpay::fetchPlan($input['planId']);
        } catch (RazorpayError $error) {
            if ($error->statusCode !== 400 && $error->statusCode !== 404) {
                throw $error;
            }
            $plan = null;
        }
        $variant = Shopify::getVariant($input['shopifyVariantId']);

        if (!$plan) {
            Response::json(['error' => 'Unknown plan'], 400);
            return;
        }
        if (!$variant || !$variant['availableForSale']) {
            Response::json(['error' => 'This product is not available'], 400);
            return;
        }
        // The client picks both ids, so make sure the plan charges exactly the product's price.
        $variantPaise = self::paise($variant['price']);
        if (($plan['item']['currency'] ?? null) !== 'INR' || (int) ($plan['item']['amount'] ?? -1) !== $variantPaise) {
            Logger::warn('Plan amount does not match variant price', ['planId' => $input['planId'], 'variantId' => $variant['id']]);
            Response::json(['error' => 'This plan does not match the selected product'], 400);
            return;
        }

        $rzSubscription = Razorpay::createSubscription($input['planId'], [
            'email' => $input['email'],
            'shopify_variant_id' => $variant['id'],
        ]);

        $id = Repo::insertSubscription([
            'razorpaySubscriptionId' => $rzSubscription['id'],
            'planId' => $input['planId'],
            'shopifyVariantId' => Shopify::toVariantGid($input['shopifyVariantId']),
            'name' => $input['name'],
            'email' => $input['email'],
            'phone' => $input['phone'],
            'shippingAddress' => $input['shippingAddress'],
            'status' => $rzSubscription['status'],
        ]);
        Logger::info('Created subscription', ['id' => $id, 'razorpaySubscriptionId' => $rzSubscription['id']]);

        $description = $variant['title'] === 'Default Title' ? $variant['productTitle'] : $variant['title'];
        Response::json(self::checkoutResponse($rzSubscription, $input, $variant['productTitle'], $description), 201);
    }

    private static function handleBasket(array $body): void
    {
        // A returning customer: fill in from their saved details whatever they didn't type.
        if (array_key_exists('savedDetailsToken', $body) && $body['savedDetailsToken'] !== null && $body['savedDetailsToken'] !== '') {
            $saved = is_string($body['savedDetailsToken']) ? SavedCustomer::resolve($body['savedDetailsToken']) : null;
            if (!$saved) {
                Response::json(['error' => 'Your saved details have expired. Please enter your details.', 'fields' => ['savedDetailsToken' => ['expired']]], 400);
                return;
            }
            $blank = static fn ($v): bool => !is_string($v) || trim($v) === '';
            foreach (['name', 'email', 'phone'] as $key) {
                if ($blank($body[$key] ?? null) && !empty($saved[$key])) {
                    $body[$key] = (string) $saved[$key];
                }
            }
            $a = $body['shippingAddress'] ?? null;
            if ((!is_array($a) || $blank($a['address1'] ?? null)) && !empty($saved['address']['address1'])) {
                $sa = $saved['address'];
                $body['shippingAddress'] = array_filter([
                    'address1' => $sa['address1'] ?? null, 'address2' => $sa['address2'] ?? null, 'city' => $sa['city'] ?? null,
                    'provinceCode' => isset($sa['provinceCode']) ? strtoupper((string) $sa['provinceCode']) : null,
                    'zip' => isset($sa['zip']) ? (string) preg_replace('/\D/', '', (string) $sa['zip']) : null,
                ], static fn ($v) => $v !== null && $v !== '');
            }
        }

        $fields = new Fields();
        $input = self::validateBasket($body, $fields);
        if ($input === null || !$fields->ok()) {
            Response::json(['error' => 'Invalid request', 'fields' => $fields->errors()], 400);
            return;
        }

        // The service prices every line from Shopify; the storefront's numbers are only a cross-check.
        try {
            $result = BasketSubscriptions::create($input);
        } catch (BasketError $error) {
            Response::json(['error' => $error->getMessage()] + $error->extra, $error->status);
            return;
        }
        [
            'rzSubscription' => $rzSubscription, 'months' => $months, 'discount' => $discount,
            'basketTotal' => $basketTotal, 'monthly' => $monthly, 'lines' => $lines,
        ] = $result;
        $quantity = array_sum(array_column($lines, 'quantity'));

        $itemsText = $quantity === 1 ? $lines[0]['title'] : "$quantity items";
        $response = self::checkoutResponse(
            $rzSubscription,
            $input,
            "$months-month subscription",
            "$itemsText · ₹" . number_format($monthly / 100, 2) . '/month for ' . $months . ' months'
        );
        $response['plan'] = [
            'months' => $months,
            'discountPercent' => $discount,
            'basketTotalPaise' => $basketTotal,
            'monthlyAmountPaise' => $monthly,
            'items' => array_map(static fn (array $l): array => [
                'shopifyVariantId' => $l['shopifyVariantId'],
                'title' => $l['title'],
                'quantity' => $l['quantity'],
                'unitPricePaise' => $l['unitPricePaise'],
            ], $lines),
        ];
        Response::json($response, 201);
    }

    /**
     * `checkout` can be passed straight to `new Razorpay(options).open()` on the storefront (with
     * redirect: true). `result` has the result-page links for what Razorpay doesn't report back:
     * the customer closing the window (cancelledUrl) or the window timing out (timeoutUrl).
     */
    public static function checkoutResponse(array $rzSubscription, array $input, string $name, string $description): array
    {
        $id = (string) $rzSubscription['id'];
        $timeout = Config::int('CHECKOUT_TIMEOUT_SECONDS');
        $checkout = [
            'key' => Config::str('RAZORPAY_KEY_ID'),
            'subscription_id' => $id,
            'name' => $name,
            'description' => $description,
            'callback_url' => Config::str('APP_URL') . '/api/subscriptions/callback?subscription_id=' . rawurlencode($id),
            'prefill' => ['name' => $input['name'], 'email' => $input['email'], 'contact' => $input['phone']],
        ];
        if ($timeout > 0) {
            $checkout['timeout'] = $timeout;
        }
        return [
            'subscriptionId' => $id,
            'shortUrl' => $rzSubscription['short_url'] ?? null,
            // The store page that opens Razorpay: the basket page sends the customer here.
            'paymentPageUrl' => CheckoutResult::paymentPageUrl($id),
            'checkout' => $checkout,
            'result' => [
                'pageUrl' => Config::str('CHECKOUT_RESULT_URL'),
                'cancelledUrl' => CheckoutResult::url('cancelled', $id),
                'timeoutUrl' => CheckoutResult::url('timeout', $id),
                'timeoutSeconds' => $timeout,
                'statusUrl' => Config::str('APP_URL') . '/api/subscriptions/status',
            ],
        ];
    }

    /** "199.00" => 19900 */
    private static function paise(string $price): int
    {
        return (int) round((float) $price * 100);
    }

    /** Accepts 98765 43210, 09876543210, +91 98765-43210, ... and returns +919876543210. */
    private static function normaliseIndianPhone(string $raw): string
    {
        $digits = (string) preg_replace('/[\s()-]/', '', $raw);
        $local = (string) preg_replace('/^(\+91|91|0)(?=\d{10}$)/', '', $digits);
        return '+91' . $local;
    }

    private static function validateSingle(array $body, Fields $f): array
    {
        $planId = $f->pattern($f->string($body, 'planId', 'planId'), 'planId', '/^plan_[A-Za-z0-9]+$/', 'must be a Razorpay plan id (plan_...)');
        $variantId = $f->pattern(
            $f->string($body, 'shopifyVariantId', 'shopifyVariantId'),
            'shopifyVariantId',
            '#^(gid://shopify/ProductVariant/)?\d+$#',
            'must be a Shopify variant id'
        );
        return self::validateCustomer($body, $f) + ['planId' => $planId, 'shopifyVariantId' => $variantId];
    }

    /** @return array{items: array<string, int>, planMonths: int, expectedMonthlyAmount: ?int, name: ?string, email: ?string, phone: ?string, shippingAddress: ?array}|null */
    private static function validateBasket(array $body, Fields $f): ?array
    {
        $customer = self::validateCustomer($body, $f);

        // Lines for the same variant are merged into one.
        $items = [];
        $list = $body['items'];
        if (!is_array($list) || !array_is_list($list) || $list === []) {
            $f->fail('items', 'Add at least one product to your basket');
        } elseif (count($list) > self::MAX_LINES) {
            $f->fail('items', 'Too many products: at most ' . self::MAX_LINES);
        } else {
            foreach ($list as $i => $item) {
                $variantId = is_array($item) ? ($item['shopifyVariantId'] ?? null) : null;
                if (is_int($variantId)) {
                    $variantId = (string) $variantId;
                }
                $quantity = is_array($item) ? ($item['quantity'] ?? 1) : null;
                if (!is_string($variantId) || !preg_match('#^(gid://shopify/ProductVariant/)?\d+$#', trim($variantId))) {
                    $f->fail("items.$i.shopifyVariantId", 'must be a Shopify variant id');
                    continue;
                }
                if (!is_int($quantity) || $quantity < 1 || $quantity > self::MAX_QUANTITY) {
                    $f->fail("items.$i.quantity", 'must be a whole number from 1 to ' . self::MAX_QUANTITY);
                    continue;
                }
                $gid = Shopify::toVariantGid(trim($variantId));
                $items[$gid] = ($items[$gid] ?? 0) + $quantity;
            }
            if (array_sum($items) > self::MAX_TOTAL_QUANTITY) {
                $f->fail('items', 'Too many packs: at most ' . self::MAX_TOTAL_QUANTITY);
            }
        }

        $plans = Config::subscriptionPlans();
        $months = $body['planMonths'] ?? null;
        if (!is_int($months) || !isset($plans[$months])) {
            $f->fail('planMonths', 'must be one of: ' . implode(', ', array_keys($plans)) . ' months');
            $months = null;
        } elseif (array_key_exists('discountPercent', $body) && $body['discountPercent'] !== $plans[$months]) {
            // The storefront shows a different discount than the server would charge.
            $f->fail('discountPercent', "The $months-month plan is {$plans[$months]}% off. Please refresh the page.");
        }

        $expected = $body['expectedMonthlyAmount'] ?? null;
        if ($expected !== null && (!is_int($expected) || $expected < 0)) {
            $f->fail('expectedMonthlyAmount', 'must be a whole number of paise');
            $expected = null;
        }

        if ($months === null) {
            return null;
        }
        return $customer + ['items' => $items, 'planMonths' => $months, 'expectedMonthlyAmount' => $expected];
    }

    /** Name, email, phone and shipping address; address errors are keyed like shippingAddress.zip. Also used by the admin forms. */
    public static function validateCustomer(array $body, Fields $f): array
    {
        $name = $f->length($f->string($body, 'name', 'name'), 'name', 2, 100);

        $email = $f->string($body, 'email', 'email');
        if ($email !== null) {
            $email = strtolower($email);
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $f->fail('email', 'Invalid email address');
            }
        }

        $phone = null;
        if (!isset($body['phone'])) {
            $f->fail('phone', 'Required');
        } elseif (!is_string($body['phone'])) {
            $f->fail('phone', 'Invalid input: expected string');
        } else {
            $phone = $f->pattern(self::normaliseIndianPhone($body['phone']), 'phone', '/^\+91[6-9]\d{9}$/', 'must be a 10-digit Indian mobile number');
        }

        $address = null;
        $a = $body['shippingAddress'] ?? null;
        if (!is_array($a) || array_is_list($a) && $a !== []) {
            $f->fail('shippingAddress', $a === null ? 'Required' : 'Invalid input: expected object');
        } else {
            $k = 'shippingAddress';
            $address = [
                'address1' => $f->length($f->string($a, 'address1', "$k.address1"), "$k.address1", 3, 200),
                'city' => $f->length($f->string($a, 'city', "$k.city"), "$k.city", 2, 100),
                'provinceCode' => $f->pattern(
                    ($p = $f->string($a, 'provinceCode', "$k.provinceCode")) === null ? null : strtoupper($p),
                    "$k.provinceCode",
                    '/^[A-Z]{2,3}$/',
                    'must be the state code, e.g. MH or KA'
                ),
                'zip' => $f->pattern($f->string($a, 'zip', "$k.zip"), "$k.zip", '/^\d{6}$/', 'must be a 6-digit PIN code'),
                'countryCode' => 'IN',
            ];
            $address2 = $f->length($f->string($a, 'address2', "$k.address2", true), "$k.address2", 0, 200);
            if ($address2 !== null && $address2 !== '') {
                $address = ['address1' => $address['address1'], 'address2' => $address2] + $address;
            }
            if (isset($a['countryCode']) && $a['countryCode'] !== 'IN') {
                $f->fail("$k.countryCode", 'Invalid input: expected "IN"');
            }
        }

        return ['name' => $name, 'email' => $email, 'phone' => $phone, 'shippingAddress' => $address];
    }
}

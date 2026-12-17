<?php

declare(strict_types=1);

namespace App\Services;

use App\Config;
use App\Db;
use App\Logger;
use App\Repo;

/**
 * Starts a basket subscription: prices the products from Shopify, applies the plan discount from
 * SUBSCRIPTION_PLANS, creates (or reuses) the Razorpay plan and subscription, and saves it all.
 * Used by the storefront (POST /api/subscriptions) and the admin "new subscription" form.
 */
final class BasketSubscriptions
{
    /**
     * @param array{items: array<string, int>, planMonths: int, expectedMonthlyAmount: ?int, name: string,
     *              email: string, phone: string, shippingAddress: array} $input items: variant gid => quantity
     * @return array{id: int, rzSubscription: array, months: int, discount: int, basketTotal: int, monthly: int,
     *               lines: list<array{shopifyVariantId: string, title: string, quantity: int, unitPricePaise: int}>}
     * @throws BasketError when the basket can't be subscribed as it is
     */
    public static function create(array $input): array
    {
        $variants = Shopify::getVariants(array_keys($input['items']));
        $lines = [];
        $basketTotal = 0;
        foreach ($input['items'] as $gid => $quantity) {
            $variant = $variants[$gid] ?? null;
            if ($variant === null) {
                throw new BasketError('A product in your basket is no longer available. Please refresh the page.');
            }
            $title = $variant['title'] === 'Default Title'
                ? $variant['productTitle']
                : $variant['productTitle'] . ' – ' . $variant['title'];
            if (!$variant['availableForSale'] || $variant['stock'] === 0) {
                throw new BasketError("$title is sold out. Remove it from your basket and try again.");
            }
            // The first order is created right after payment, so the basket must fit today's stock.
            if ($variant['stock'] !== null && $quantity > $variant['stock']) {
                throw new BasketError(
                    "Only {$variant['stock']} left of $title. Lower the quantity to {$variant['stock']} or less and try again.",
                    400,
                    ['stock' => ['shopifyVariantId' => $gid, 'available' => $variant['stock']]]
                );
            }
            $unit = (int) round((float) $variant['price'] * 100);
            $basketTotal += $unit * $quantity;
            $lines[] = ['shopifyVariantId' => $gid, 'title' => $title, 'quantity' => $quantity, 'unitPricePaise' => $unit];
        }

        $months = $input['planMonths'];
        $discount = Config::subscriptionPlans()[$months] ?? null;
        if ($discount === null) {
            throw new BasketError("There is no $months-month plan.");
        }
        // Same formula and rounding as the storefront: Math.round(total * (100 - discount) / 100).
        $monthly = (int) round($basketTotal * (100 - $discount) / 100);
        if ($monthly < 100) {
            throw new BasketError('The monthly amount must be at least ₹1.');
        }
        if ($input['expectedMonthlyAmount'] !== null && $input['expectedMonthlyAmount'] !== $monthly) {
            Logger::warn('Basket price differs from the storefront', ['expected' => $input['expectedMonthlyAmount'], 'actual' => $monthly]);
            throw new BasketError(
                'Prices have changed since this page loaded. Please refresh the page and try again.',
                409,
                ['monthlyAmount' => $monthly]
            );
        }

        $planId = Plans::monthlyPlanId($monthly, $months);
        $quantity = array_sum(array_column($lines, 'quantity'));
        $rzSubscription = Razorpay::createSubscription($planId, [
            'email' => $input['email'],
            'plan_months' => (string) $months,
            'discount_percent' => (string) $discount,
            'items' => (string) $quantity,
            'shopify_variant_id' => $lines[0]['shopifyVariantId'],
        ], $months);

        $id = Db::transaction(static function () use ($rzSubscription, $planId, $lines, $input, $months, $discount, $basketTotal, $monthly): int {
            $id = Repo::insertSubscription([
                'razorpaySubscriptionId' => $rzSubscription['id'],
                'planId' => $planId,
                'shopifyVariantId' => $lines[0]['shopifyVariantId'],
                'name' => $input['name'],
                'email' => $input['email'],
                'phone' => $input['phone'],
                'shippingAddress' => $input['shippingAddress'],
                'status' => $rzSubscription['status'],
                'planMonths' => $months,
                'discountPercent' => $discount,
                'basketTotalPaise' => $basketTotal,
                'monthlyAmountPaise' => $monthly,
            ]);
            Repo::insertSubscriptionItems($id, $lines);
            return $id;
        });
        Logger::info('Created basket subscription', [
            'id' => $id, 'razorpaySubscriptionId' => $rzSubscription['id'], 'months' => $months, 'monthlyAmountPaise' => $monthly,
        ]);

        return [
            'id' => $id,
            'rzSubscription' => $rzSubscription,
            'months' => $months,
            'discount' => $discount,
            'basketTotal' => $basketTotal,
            'monthly' => $monthly,
            'lines' => $lines,
        ];
    }
}

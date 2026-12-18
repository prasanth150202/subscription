<?php

declare(strict_types=1);

namespace App\Services;

use App\Db;
use App\Logger;
use App\Repo;

final class Orders
{
    /**
     * Creates the Shopify order for a captured payment, if it doesn't have one yet.
     * Safe to call again (the webhook and the daily job both use it for retries), and a per-payment
     * Postgres lock stops two callers from creating the same order at once.
     * Returns the order name, or null if another caller holds the lock or the order already exists.
     */
    public static function fulfilPayment(int $paymentId): ?string
    {
        $result = Db::transaction(static function () use ($paymentId): ?array {
            $lock = Db::one('SELECT pg_try_advisory_xact_lock(CAST(? AS bigint)) AS "locked"', [$paymentId]);
            if (!$lock || !in_array($lock['locked'], [true, 't', 1, '1'], true)) {
                return null;
            }

            $payment = Repo::paymentById($paymentId);
            // Only captured payments get an order: "authorized" ones (saved at checkout) wait for the capture.
            if (!$payment || $payment['shopifyOrderId'] || $payment['status'] !== 'captured') {
                return null;
            }

            $sub = Repo::subscriptionById($payment['subscriptionId']);
            if (!$sub['shopifyCustomerId']) {
                $sub['shopifyCustomerId'] = Shopify::findOrCreateCustomer($sub['email'], $sub['name'], $sub['phone']);
                Repo::updateSubscription($sub['id'], ['shopifyCustomerId' => $sub['shopifyCustomerId']]);
            }

            $orderInput = [
                'customerId' => $sub['shopifyCustomerId'],
                'email' => $sub['email'],
                'name' => $sub['name'],
                'phone' => $sub['phone'],
                'variantId' => $sub['shopifyVariantId'],
                'shippingAddress' => $sub['shippingAddress'],
                'amountPaise' => $payment['amountPaise'],
                'razorpayPaymentId' => $payment['razorpayPaymentId'],
                'razorpaySubscriptionId' => $sub['razorpaySubscriptionId'],
            ] + self::basketOrderFields($sub, $payment);

            try {
                $order = Shopify::createPaidOrder($orderInput);
            } catch (ShopifyError $error) {
                // The customer has paid, so the order must exist even if Shopify refuses it for stock
                // (products set to "stop selling when out of stock"). Retry ignoring the stock policy,
                // which can take stock below zero, and tell the admin.
                if (!str_starts_with($error->getMessage(), 'orderCreate failed')) {
                    throw $error;
                }
                Logger::warn('Order refused, retrying without the stock check', ['paymentId' => $payment['razorpayPaymentId'], 'err' => $error->getMessage()]);
                $order = Shopify::createPaidOrder(['inventoryBehaviour' => 'DECREMENT_IGNORING_POLICY'] + $orderInput);
                $stockAlert = "Order {$order['name']} for paid subscription {$sub['razorpaySubscriptionId']} was first refused by Shopify:\n"
                    . $error->getMessage() . "\n\nIt was created anyway because the customer has paid. Check stock for its products; some may now be below zero.";
            }

            Db::run(
                'UPDATE "payment" SET "shopifyOrderId" = ?, "shopifyOrderName" = ? WHERE "id" = ?',
                [$order['id'], $order['name'], $payment['id']]
            );
            Logger::info('Created Shopify order', ['paymentId' => $payment['razorpayPaymentId'], 'order' => $order['name']]);
            return ['order' => $order, 'payment' => $payment, 'sub' => $sub, 'stockAlert' => $stockAlert ?? null];
        });

        if (!$result) {
            return null;
        }
        if ($result['stockAlert']) {
            Email::sendAdminAlert("Order {$result['order']['name']} created beyond stock", $result['stockAlert']);
        }
        Email::sendPaymentReceipt($result['sub']['email'], $result['sub']['name'], $result['payment']['amountPaise'], $result['order']['name'], ManageLink::url($result['sub']['razorpaySubscriptionId']));
        return $result['order']['name'];
    }

    /**
     * For a basket subscription: every product at the price locked in at signup, and the plan discount
     * as the difference between that total and the amount actually charged, so the order total equals
     * the payment to the paisa. Empty for single-product subscriptions.
     */
    private static function basketOrderFields(array $sub, array $payment): array
    {
        $items = Repo::subscriptionItems($sub['id']);
        if ($items === []) {
            return [];
        }

        $subtotal = 0;
        $lineItems = [];
        foreach ($items as $item) {
            $subtotal += $item['unitPricePaise'] * $item['quantity'];
            $lineItems[] = ['variantId' => $item['shopifyVariantId'], 'quantity' => $item['quantity'], 'unitPricePaise' => $item['unitPricePaise']];
        }

        $discount = $subtotal - $payment['amountPaise'];
        if ($discount < 0) {
            Logger::warn('Payment is more than the basket total', ['paymentId' => $payment['razorpayPaymentId'], 'subtotal' => $subtotal]);
            $discount = 0;
        }

        $months = $sub['planMonths'];
        $percent = $sub['discountPercent'];
        $note = $months ? "Plan: $months months, $percent% off. Charge " . Repo::countPayments($sub['id']) . " of $months." : '';
        return [
            'lineItems' => $lineItems,
            'discountPaise' => $discount,
            'discountCode' => $months ? "SUBSCRIPTION-{$months}M-{$percent}OFF" : 'SUBSCRIPTION',
            'noteExtra' => $note,
        ];
    }
}

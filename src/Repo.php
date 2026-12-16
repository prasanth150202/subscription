<?php

declare(strict_types=1);

namespace App;

/** All SQL for the subscription and payment tables. Rows come back with camelCase keys. */
final class Repo
{
    /** Razorpay statuses after which a subscription never charges again. */
    public const FINAL_STATUSES = ['cancelled', 'completed', 'expired'];

    private const SUBSCRIPTION_COLUMNS = ['razorpayCustomerId', 'shopifyCustomerId', 'status', 'nextChargeAt'];

    public static function subscriptionById(int $id): ?array
    {
        return self::subscription(Db::one('SELECT * FROM "subscription" WHERE "id" = ?', [$id]));
    }

    public static function subscriptionByRazorpayId(string $razorpaySubscriptionId): ?array
    {
        return self::subscription(
            Db::one('SELECT * FROM "subscription" WHERE "razorpaySubscriptionId" = ?', [$razorpaySubscriptionId])
        );
    }

    /** @return list<array<string, mixed>> */
    public static function latestSubscriptions(int $limit): array
    {
        $rows = Db::all('SELECT * FROM "subscription" ORDER BY "createdAt" DESC LIMIT ' . $limit);
        return array_map(self::subscription(...), $rows);
    }

    /** @return list<array<string, mixed>> */
    public static function openSubscriptions(): array
    {
        $placeholders = implode(', ', array_fill(0, count(self::FINAL_STATUSES), '?'));
        $rows = Db::all("SELECT * FROM \"subscription\" WHERE \"status\" NOT IN ($placeholders)", self::FINAL_STATUSES);
        return array_map(self::subscription(...), $rows);
    }

    /** The basket columns (planMonths, discountPercent, basketTotalPaise, monthlyAmountPaise) are optional. */
    public static function insertSubscription(array $s): int
    {
        $row = Db::one(
            'INSERT INTO "subscription" ("razorpaySubscriptionId", "planId", "shopifyVariantId", "name", "email",
                "phone", "shippingAddress", "status", "planMonths", "discountPercent", "basketTotalPaise", "monthlyAmountPaise")
             VALUES (?, ?, ?, ?, ?, ?, CAST(? AS jsonb), ?, ?, ?, ?, ?) RETURNING "id"',
            [
                $s['razorpaySubscriptionId'], $s['planId'], $s['shopifyVariantId'], $s['name'], $s['email'],
                $s['phone'], json_encode($s['shippingAddress'], JSON_UNESCAPED_UNICODE), $s['status'],
                $s['planMonths'] ?? null, $s['discountPercent'] ?? null, $s['basketTotalPaise'] ?? null, $s['monthlyAmountPaise'] ?? null,
            ]
        );
        return (int) $row['id'];
    }

    /** @param list<array{shopifyVariantId: string, title: string, quantity: int, unitPricePaise: int}> $items */
    public static function insertSubscriptionItems(int $subscriptionId, array $items): void
    {
        foreach ($items as $item) {
            Db::run(
                'INSERT INTO "subscription_item" ("subscriptionId", "shopifyVariantId", "title", "quantity", "unitPricePaise")
                 VALUES (?, ?, ?, ?, ?)',
                [$subscriptionId, $item['shopifyVariantId'], $item['title'], $item['quantity'], $item['unitPricePaise']]
            );
        }
    }

    /** @return list<array{shopifyVariantId: string, title: string, quantity: int, unitPricePaise: int}> empty for single-product subscriptions */
    public static function subscriptionItems(int $subscriptionId): array
    {
        $rows = Db::all(
            'SELECT "shopifyVariantId", "title", "quantity", "unitPricePaise" FROM "subscription_item"
             WHERE "subscriptionId" = ? ORDER BY "id"',
            [$subscriptionId]
        );
        return array_map(static fn (array $r): array => [
            'shopifyVariantId' => (string) $r['shopifyVariantId'],
            'title' => (string) $r['title'],
            'quantity' => (int) $r['quantity'],
            'unitPricePaise' => (int) $r['unitPricePaise'],
        ], $rows);
    }

    public static function cachedPlanId(string $razorpayKeyId, int $amountPaise, int $months): ?string
    {
        $row = Db::one(
            'SELECT "planId" FROM "razorpay_plan" WHERE "razorpayKeyId" = ? AND "amountPaise" = ? AND "months" = ?',
            [$razorpayKeyId, $amountPaise, $months]
        );
        return $row ? (string) $row['planId'] : null;
    }

    /** Keeps the first plan saved for this amount if two requests raced; returns the plan id to use. */
    public static function cachePlanId(string $razorpayKeyId, int $amountPaise, int $months, string $planId): string
    {
        Db::run(
            'INSERT INTO "razorpay_plan" ("razorpayKeyId", "amountPaise", "months", "planId") VALUES (?, ?, ?, ?)
             ON CONFLICT ("razorpayKeyId", "amountPaise", "months") DO NOTHING',
            [$razorpayKeyId, $amountPaise, $months, $planId]
        );
        return self::cachedPlanId($razorpayKeyId, $amountPaise, $months) ?? $planId;
    }

    /** Updates the given columns and bumps "updatedAt". */
    public static function updateSubscription(int $id, array $fields): void
    {
        $sets = ['"updatedAt" = now()'];
        $params = [];
        foreach ($fields as $column => $value) {
            if (!in_array($column, self::SUBSCRIPTION_COLUMNS, true)) {
                throw new \InvalidArgumentException("Unknown subscription column $column");
            }
            $sets[] = "\"$column\" = ?";
            $params[] = $value;
        }
        $params[] = $id;
        Db::run('UPDATE "subscription" SET ' . implode(', ', $sets) . ' WHERE "id" = ?', $params);
    }

    /** Records a payment unless it is already there. Returns true when a row was inserted. */
    public static function insertPaymentIfNew(int $subscriptionId, string $razorpayPaymentId, int $amountPaise, string $status, ?string $paidAt): bool
    {
        $statement = Db::run(
            'INSERT INTO "payment" ("subscriptionId", "razorpayPaymentId", "amountPaise", "status", "paidAt")
             VALUES (?, ?, ?, ?, ?) ON CONFLICT ("razorpayPaymentId") DO NOTHING',
            [$subscriptionId, $razorpayPaymentId, $amountPaise, $status, $paidAt]
        );
        return $statement->rowCount() > 0;
    }

    public static function paymentByRazorpayId(string $razorpayPaymentId): ?array
    {
        return self::payment(Db::one('SELECT * FROM "payment" WHERE "razorpayPaymentId" = ?', [$razorpayPaymentId]));
    }

    public static function paymentById(int $id): ?array
    {
        return self::payment(Db::one('SELECT * FROM "payment" WHERE "id" = ?', [$id]));
    }

    public static function countPayments(int $subscriptionId): int
    {
        return (int) Db::one('SELECT COUNT(*) AS "n" FROM "payment" WHERE "subscriptionId" = ?', [$subscriptionId])['n'];
    }

    /** @return list<array<string, mixed>> */
    public static function unfulfilledPayments(): array
    {
        $rows = Db::all('SELECT * FROM "payment" WHERE "shopifyOrderId" IS NULL AND "status" = \'captured\'');
        return array_map(self::payment(...), $rows);
    }

    /** @return list<array<string, mixed>> */
    public static function allPayments(): array
    {
        return array_map(self::payment(...), Db::all('SELECT * FROM "payment" ORDER BY "createdAt" DESC'));
    }

    /** @return array<int, array{paid: int, missing: int}> keyed by subscription id */
    public static function paymentCounts(): array
    {
        $rows = Db::all(
            'SELECT "subscriptionId", COUNT(*) AS "paid", COUNT(*) FILTER (WHERE "shopifyOrderId" IS NULL) AS "missing"
             FROM "payment" GROUP BY "subscriptionId"'
        );
        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['subscriptionId']] = ['paid' => (int) $row['paid'], 'missing' => (int) $row['missing']];
        }
        return $counts;
    }

    private static function subscription(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }
        $row['id'] = (int) $row['id'];
        foreach (['planMonths', 'discountPercent', 'basketTotalPaise', 'monthlyAmountPaise'] as $column) {
            $row[$column] = isset($row[$column]) ? (int) $row[$column] : null;
        }
        $row['shippingAddress'] = json_decode((string) $row['shippingAddress'], true);
        foreach (['nextChargeAt', 'createdAt', 'updatedAt'] as $column) {
            $row[$column] = Db::iso($row[$column]);
        }
        return $row;
    }

    private static function payment(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }
        foreach (['id', 'subscriptionId', 'amountPaise'] as $column) {
            $row[$column] = (int) $row[$column];
        }
        foreach (['paidAt', 'createdAt'] as $column) {
            $row[$column] = Db::iso($row[$column]);
        }
        return $row;
    }
}

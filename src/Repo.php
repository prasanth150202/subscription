<?php

declare(strict_types=1);

namespace App;

/** All SQL for the subscription and payment tables. Rows come back with camelCase keys. */
final class Repo
{
    /** Razorpay statuses after which a subscription never charges again. */
    public const FINAL_STATUSES = ['cancelled', 'completed', 'expired'];

    private const SUBSCRIPTION_COLUMNS = ['razorpayCustomerId', 'shopifyCustomerId', 'status', 'nextChargeAt',
        'cancelRequestedAt', 'cancelEffectiveAt', 'cancelledBy', 'cancelReason'];

    /** Admin store filter: only subscriptions of this Shopify store (null = all stores). */
    public static ?string $shop = null;

    /** SQL condition for the store filter on subscription alias $a ("" when showing all stores). */
    private static function shopWhere(string $a, array &$params): string
    {
        if (self::$shop === null) {
            return '';
        }
        $params[] = self::$shop;
        return ($a !== '' ? "$a." : '') . '"shopDomain" = ?';
    }

    /** @return array<string, int> store domain => number of subscriptions */
    public static function shops(): array
    {
        $out = [];
        foreach (Db::all('SELECT "shopDomain", COUNT(*) AS "n" FROM "subscription" WHERE "shopDomain" IS NOT NULL GROUP BY 1 ORDER BY 2 DESC') as $r) {
            $out[(string) $r['shopDomain']] = (int) $r['n'];
        }
        return $out;
    }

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

    /**
     * Admin list: newest first, optionally only some statuses and/or matching a search
     * (name, email, phone, Razorpay subscription id).
     *
     * @param list<string>|null $statuses
     * @return list<array<string, mixed>>
     */
    public static function searchSubscriptions(?array $statuses, ?string $search, int $limit): array
    {
        $where = [];
        $params = [];
        if ($w = self::shopWhere('', $params)) {
            $where[] = $w;
        }
        if ($statuses) {
            $where[] = '"status" IN (' . implode(', ', array_fill(0, count($statuses), '?')) . ')';
            array_push($params, ...$statuses);
        }
        if ($search !== null && $search !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
            $where[] = '("name" ILIKE ? OR "email" ILIKE ? OR "phone" ILIKE ? OR "razorpaySubscriptionId" ILIKE ?)';
            array_push($params, $like, $like, $like, $like);
        }
        $sql = 'SELECT * FROM "subscription"' . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY "createdAt" DESC LIMIT ' . $limit;
        return array_map(self::subscription(...), Db::all($sql, $params));
    }

    /** @return array<string, int> status => number of subscriptions */
    public static function statusCounts(): array
    {
        $counts = [];
        $params = [];
        $w = self::shopWhere('', $params);
        foreach (Db::all('SELECT "status", COUNT(*) AS "n" FROM "subscription"' . ($w ? " WHERE $w" : '') . ' GROUP BY "status"', $params) as $row) {
            $counts[(string) $row['status']] = (int) $row['n'];
        }
        return $counts;
    }

    /** @return list<array<string, mixed>> oldest first */
    public static function paymentsForSubscription(int $subscriptionId): array
    {
        $rows = Db::all('SELECT * FROM "payment" WHERE "subscriptionId" = ? ORDER BY "paidAt" NULLS LAST, "id"', [$subscriptionId]);
        return array_map(self::payment(...), $rows);
    }

    /**
     * @param list<int> $subscriptionIds
     * @return array<int, list<array{shopifyVariantId: string, title: string, quantity: int, unitPricePaise: int}>>
     */
    public static function itemsForSubscriptions(array $subscriptionIds): array
    {
        if ($subscriptionIds === []) {
            return [];
        }
        $rows = Db::all(
            'SELECT "subscriptionId", "shopifyVariantId", "title", "quantity", "unitPricePaise" FROM "subscription_item"
             WHERE "subscriptionId" IN (' . implode(', ', array_fill(0, count($subscriptionIds), '?')) . ') ORDER BY "id"',
            array_values($subscriptionIds)
        );
        $items = [];
        foreach ($rows as $r) {
            $items[(int) $r['subscriptionId']][] = [
                'shopifyVariantId' => (string) $r['shopifyVariantId'],
                'title' => (string) $r['title'],
                'quantity' => (int) $r['quantity'],
                'unitPricePaise' => (int) $r['unitPricePaise'],
            ];
        }
        return $items;
    }

    /** Changes who and where future orders go to. A new email means the Shopify customer is looked up again. */
    public static function updateCustomer(int $id, string $name, string $email, string $phone, array $shippingAddress, bool $resetShopifyCustomer): void
    {
        Db::run(
            'UPDATE "subscription" SET "name" = ?, "email" = ?, "phone" = ?, "shippingAddress" = CAST(? AS jsonb), "updatedAt" = now()'
            . ($resetShopifyCustomer ? ', "shopifyCustomerId" = NULL' : '') . ' WHERE "id" = ?',
            [$name, $email, $phone, json_encode($shippingAddress, JSON_UNESCAPED_UNICODE), $id]
        );
    }

    /** Removes a subscription with its items and payments (only used for drafts that were never paid). */
    public static function deleteSubscription(int $id): void
    {
        Db::run('DELETE FROM "subscription" WHERE "id" = ?', [$id]);
    }

    /** @return list<array{planId: string, razorpayKeyId: string, amountPaise: int, months: int, createdAt: ?string, total: int, running: int}> */
    public static function plansWithUsage(): array
    {
        $placeholders = implode(', ', array_fill(0, count(self::FINAL_STATUSES), '?'));
        $rows = Db::all(
            "SELECT p.\"id\", p.\"planId\", p.\"razorpayKeyId\", p.\"amountPaise\", p.\"months\", p.\"createdAt\",
                    p.\"name\", p.\"createdBy\", p.\"retiredAt\",
                    COUNT(s.\"id\") AS \"total\",
                    COUNT(s.\"id\") FILTER (WHERE s.\"status\" NOT IN ($placeholders) AND s.\"status\" <> 'created') AS \"running\"
             FROM \"razorpay_plan\" p LEFT JOIN \"subscription\" s ON s.\"planId\" = p.\"planId\"
             GROUP BY p.\"id\" ORDER BY (p.\"retiredAt\" IS NOT NULL), p.\"months\", p.\"amountPaise\", p.\"createdAt\" DESC",
            self::FINAL_STATUSES
        );
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'name' => $r['name'],
            'createdBy' => (string) $r['createdBy'],
            'retiredAt' => Db::iso($r['retiredAt']),
            'planId' => (string) $r['planId'],
            'razorpayKeyId' => (string) $r['razorpayKeyId'],
            'amountPaise' => (int) $r['amountPaise'],
            'months' => (int) $r['months'],
            'createdAt' => Db::iso($r['createdAt']),
            'total' => (int) $r['total'],
            'running' => (int) $r['running'],
        ], $rows);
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
                "phone", "shippingAddress", "status", "planMonths", "discountPercent", "basketTotalPaise", "monthlyAmountPaise", "shopDomain")
             VALUES (?, ?, ?, ?, ?, ?, CAST(? AS jsonb), ?, ?, ?, ?, ?, ?) RETURNING "id"',
            [
                $s['razorpaySubscriptionId'], $s['planId'], $s['shopifyVariantId'], $s['name'], $s['email'],
                $s['phone'], json_encode($s['shippingAddress'], JSON_UNESCAPED_UNICODE), $s['status'],
                $s['planMonths'] ?? null, $s['discountPercent'] ?? null, $s['basketTotalPaise'] ?? null, $s['monthlyAmountPaise'] ?? null,
                $s['shopDomain'] ?? Config::str('SHOPIFY_STORE_DOMAIN'),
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
            'SELECT "planId" FROM "razorpay_plan" WHERE "razorpayKeyId" = ? AND "amountPaise" = ? AND "months" = ? AND "retiredAt" IS NULL',
            [$razorpayKeyId, $amountPaise, $months]
        );
        return $row ? (string) $row['planId'] : null;
    }

    /** Keeps the first plan saved for this amount if two requests raced; returns the plan id to use. */
    public static function cachePlanId(string $razorpayKeyId, int $amountPaise, int $months, string $planId, ?string $name = null, string $createdBy = 'auto'): string
    {
        Db::run(
            'INSERT INTO "razorpay_plan" ("razorpayKeyId", "amountPaise", "months", "planId", "name", "createdBy") VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT ("razorpayKeyId", "amountPaise", "months") WHERE "retiredAt" IS NULL DO NOTHING',
            [$razorpayKeyId, $amountPaise, $months, $planId, $name, $createdBy]
        );
        return self::cachedPlanId($razorpayKeyId, $amountPaise, $months) ?? $planId;
    }

    /** @return array<string, mixed>|null */
    public static function planById(int $id): ?array
    {
        $r = Db::one('SELECT * FROM "razorpay_plan" WHERE "id" = ?', [$id]);
        return $r ? $r + ['amountPaise' => (int) $r['amountPaise'], 'months' => (int) $r['months']] : null;
    }

    /** Stops new subscriptions using a plan. */
    public static function retirePlan(int $id): void
    {
        Db::run('UPDATE "razorpay_plan" SET "retiredAt" = now() WHERE "id" = ? AND "retiredAt" IS NULL', [$id]);
    }

    /** Puts a retired plan back in use; false when another plan is in use for the same price and length. */
    public static function restorePlan(int $id): bool
    {
        $row = Db::one(
            'UPDATE "razorpay_plan" p SET "retiredAt" = NULL WHERE p."id" = ? AND p."retiredAt" IS NOT NULL
               AND NOT EXISTS (SELECT 1 FROM "razorpay_plan" o WHERE o."retiredAt" IS NULL AND o."razorpayKeyId" = p."razorpayKeyId"
                               AND o."amountPaise" = p."amountPaise" AND o."months" = p."months")
             RETURNING "id"',
            [$id]
        );
        return $row !== null;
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

    /**
     * Every cancellation request, newest first, with the refunded / cancelled order if any.
     * @return list<array<string, mixed>>
     */
    public static function cancellations(int $limit = 500): array
    {
        $params = [];
        $w = self::shopWhere('s', $params);
        $rows = Db::all(
            'SELECT s.*,
                (SELECT COUNT(*) FROM "payment" p WHERE p."subscriptionId" = s."id") AS "paymentCount",
                r."shopifyOrderName" AS "refundOrderName", r."amountPaise" AS "refundAmountPaise",
                r."razorpayRefundId" AS "refundId", r."refundedAt" AS "refundedAt", r."orderCancelledAt" AS "orderCancelledAt"
             FROM "subscription" s
             LEFT JOIN LATERAL (
                SELECT * FROM "payment" p WHERE p."subscriptionId" = s."id" AND (p."razorpayRefundId" IS NOT NULL OR p."orderCancelledAt" IS NOT NULL)
                ORDER BY p."id" DESC LIMIT 1
             ) r ON TRUE
             WHERE s."cancelRequestedAt" IS NOT NULL' . ($w ? " AND $w" : '') . '
             ORDER BY s."cancelRequestedAt" DESC
             LIMIT ' . max(1, $limit),
            $params
        );
        return array_map(static function (array $row): array {
            $extra = [
                'paymentCount' => (int) $row['paymentCount'],
                'refundOrderName' => $row['refundOrderName'],
                'refundAmountPaise' => $row['refundAmountPaise'] !== null ? (int) $row['refundAmountPaise'] : null,
                'refundId' => $row['refundId'],
                'refundedAt' => Db::iso($row['refundedAt']),
                'orderCancelledAt' => Db::iso($row['orderCancelledAt']),
            ];
            foreach (array_keys($extra) as $k) {
                unset($row[$k]);
            }
            return self::subscription($row) + $extra;
        }, $rows);
    }

    /**
     * Payment tracker: every payment with its customer and which charge of the plan it was (1 of 6, 2 of 6…).
     * @return list<array<string, mixed>>
     */
    public static function paymentTracker(int $limit = 1000): array
    {
        $params = [];
        $w = self::shopWhere('s', $params);
        $rows = Db::all(
            'SELECT p."id", p."subscriptionId", p."razorpayPaymentId", p."amountPaise", p."status", p."shopifyOrderName",
                    p."paidAt", p."createdAt", p."razorpayRefundId", p."refundedAt", p."orderCancelledAt",
                    p."refundStatus", p."refundBankRef", p."refundCheckedAt",
                    s."name", s."email", s."planMonths", s."razorpaySubscriptionId", s."status" AS "subscriptionStatus",
                    ROW_NUMBER() OVER (PARTITION BY p."subscriptionId" ORDER BY p."paidAt" NULLS LAST, p."id") AS "chargeNo"
             FROM "payment" p JOIN "subscription" s ON s."id" = p."subscriptionId"' . ($w ? " WHERE $w" : '') . '
             ORDER BY COALESCE(p."paidAt", p."createdAt") DESC, p."id" DESC
             LIMIT ' . max(1, $limit),
            $params
        );
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'subscriptionId' => (int) $r['subscriptionId'],
            'razorpayPaymentId' => (string) $r['razorpayPaymentId'],
            'amountPaise' => (int) $r['amountPaise'],
            'status' => (string) $r['status'],
            'shopifyOrderName' => $r['shopifyOrderName'],
            'paidAt' => Db::iso($r['paidAt'] ?? $r['createdAt']),
            'razorpayRefundId' => $r['razorpayRefundId'],
            'refundedAt' => Db::iso($r['refundedAt']),
            'orderCancelledAt' => Db::iso($r['orderCancelledAt']),
            'refundStatus' => $r['refundStatus'],
            'refundBankRef' => $r['refundBankRef'],
            'refundCheckedAt' => Db::iso($r['refundCheckedAt']),
            'name' => (string) $r['name'],
            'email' => (string) $r['email'],
            'planMonths' => $r['planMonths'] !== null ? (int) $r['planMonths'] : null,
            'razorpaySubscriptionId' => (string) $r['razorpaySubscriptionId'],
            'subscriptionStatus' => (string) $r['subscriptionStatus'],
            'chargeNo' => (int) $r['chargeNo'],
        ], $rows);
    }

    /** Money totals for the payment tracker (months in India time). */
    public static function paymentTotals(): array
    {
        $params = [];
        $w = self::shopWhere('s', $params);
        $r = Db::one(
            "SELECT
                COALESCE(SUM(\"amountPaise\") FILTER (WHERE \"status\" IN ('captured','refunded','refund_pending')), 0) AS \"collected\",
                COALESCE(SUM(\"amountPaise\") FILTER (WHERE \"status\" IN ('captured','refunded','refund_pending')
                    AND COALESCE(\"paidAt\",\"createdAt\") >= date_trunc('month', now() AT TIME ZONE 'Asia/Kolkata') AT TIME ZONE 'Asia/Kolkata'), 0) AS \"thisMonth\",
                COUNT(*) FILTER (WHERE \"status\" IN ('captured','refunded','refund_pending')
                    AND COALESCE(\"paidAt\",\"createdAt\") >= date_trunc('month', now() AT TIME ZONE 'Asia/Kolkata') AT TIME ZONE 'Asia/Kolkata') AS \"thisMonthCount\",
                COALESCE(SUM(\"amountPaise\") FILTER (WHERE \"razorpayRefundId\" IS NOT NULL), 0) AS \"refunded\",
                COUNT(*) FILTER (WHERE \"razorpayRefundId\" IS NOT NULL) AS \"refundedCount\"
             FROM \"payment\"" . ($w ? " WHERE \"subscriptionId\" IN (SELECT s.\"id\" FROM \"subscription\" s WHERE $w)" : ''),
            $params
        ) ?? [];
        return array_map('intval', $r);
    }

    /**
     * Charges Razorpay is due to take in the next $days days, with how many of the plan are already paid.
     * @return list<array<string, mixed>>
     */
    public static function upcomingCharges(int $days = 30): array
    {
        $rows = Db::all(
            "SELECT s.\"id\", s.\"name\", s.\"email\", s.\"planMonths\", s.\"monthlyAmountPaise\", s.\"nextChargeAt\", s.\"status\",
                    s.\"razorpaySubscriptionId\", s.\"cancelEffectiveAt\",
                    (SELECT COUNT(*) FROM \"payment\" p WHERE p.\"subscriptionId\" = s.\"id\" AND p.\"status\" IN ('captured','authorized','refunded','refund_pending')) AS \"paid\"
             FROM \"subscription\" s
             WHERE s.\"status\" IN ('active','authenticated') AND s.\"nextChargeAt\" IS NOT NULL
               AND s.\"nextChargeAt\" < now() + make_interval(days => ?)" . (self::$shop !== null ? ' AND s."shopDomain" = ?' : '') . "
             ORDER BY s.\"nextChargeAt\"",
            self::$shop !== null ? [max(1, $days), self::$shop] : [max(1, $days)]
        );
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'name' => (string) $r['name'], 'email' => (string) $r['email'],
            'planMonths' => $r['planMonths'] !== null ? (int) $r['planMonths'] : null,
            'monthlyAmountPaise' => $r['monthlyAmountPaise'] !== null ? (int) $r['monthlyAmountPaise'] : null,
            'nextChargeAt' => Db::iso($r['nextChargeAt']), 'status' => (string) $r['status'],
            'razorpaySubscriptionId' => (string) $r['razorpaySubscriptionId'],
            'cancelEffectiveAt' => Db::iso($r['cancelEffectiveAt']), 'paid' => (int) $r['paid'],
        ], $rows);
    }

    /** Subscriptions whose last monthly payment failed (Razorpay retrying, or stopped). */
    public static function failingSubscriptions(): array
    {
        $rows = Db::all(
            "SELECT s.\"id\", s.\"name\", s.\"email\", s.\"status\", s.\"monthlyAmountPaise\", s.\"planMonths\", s.\"updatedAt\", s.\"razorpaySubscriptionId\",
                    (SELECT COUNT(*) FROM \"payment\" p WHERE p.\"subscriptionId\" = s.\"id\" AND p.\"status\" IN ('captured','refunded','refund_pending')) AS \"paid\"
             FROM \"subscription\" s WHERE s.\"status\" IN ('pending','halted')" . (self::$shop !== null ? ' AND s."shopDomain" = ?' : '') . " ORDER BY s.\"updatedAt\" DESC",
            self::$shop !== null ? [self::$shop] : []
        );
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'name' => (string) $r['name'], 'email' => (string) $r['email'], 'status' => (string) $r['status'],
            'monthlyAmountPaise' => $r['monthlyAmountPaise'] !== null ? (int) $r['monthlyAmountPaise'] : null,
            'planMonths' => $r['planMonths'] !== null ? (int) $r['planMonths'] : null,
            'updatedAt' => Db::iso($r['updatedAt']), 'razorpaySubscriptionId' => (string) $r['razorpaySubscriptionId'], 'paid' => (int) $r['paid'],
        ], $rows);
    }

    /**
     * The latest subscription with this email or this phone (either may be null). When both are given,
     * a subscription matching both comes first.
     */
    public static function latestSubscriptionByContact(?string $email, ?string $phoneE164): ?array
    {
        if ($email === null && $phoneE164 === null) {
            return null;
        }
        return self::subscription(Db::one(
            'SELECT * FROM "subscription" WHERE lower("email") = lower(?) OR "phone" = ?
             ORDER BY (lower("email") = lower(?) AND "phone" = ?) DESC, "id" DESC LIMIT 1',
            [$email ?? '', $phoneE164 ?? '', $email ?? '', $phoneE164 ?? '']
        ));
    }

    /** Updates refund / order-cancel fields of a payment. */
    public static function updatePayment(int $id, array $fields): void
    {
        $allowed = ['status', 'razorpayRefundId', 'refundedAt', 'orderCancelledAt', 'refundStatus', 'refundBankRef', 'refundCheckedAt'];
        $sets = [];
        $params = [];
        foreach ($fields as $column => $value) {
            if (!in_array($column, $allowed, true)) {
                throw new \InvalidArgumentException("Unknown payment column $column");
            }
            $sets[] = "\"$column\" = ?";
            $params[] = $value;
        }
        $params[] = $id;
        Db::run('UPDATE "payment" SET ' . implode(', ', $sets) . ' WHERE "id" = ?', $params);
    }

    /** Records a payment unless it is already there. Returns true when a row was inserted. */
    public static function insertPaymentIfNew(int $subscriptionId, string $razorpayPaymentId, int $amountPaise, string $status, ?string $paidAt): bool
    {
        // A payment saved as "authorized" (at checkout) moves to "captured" when Razorpay captures it.
        $row = Db::one(
            'INSERT INTO "payment" ("subscriptionId", "razorpayPaymentId", "amountPaise", "status", "paidAt")
             VALUES (?, ?, ?, ?, ?)
             ON CONFLICT ("razorpayPaymentId") DO UPDATE SET "status" = EXCLUDED."status"
               WHERE "payment"."status" = \'authorized\' AND EXCLUDED."status" = \'captured\'
             RETURNING (xmax = 0) AS "inserted"',
            [$subscriptionId, $razorpayPaymentId, $amountPaise, $status, $paidAt]
        );
        return $row !== null && in_array($row['inserted'], [true, 't', 1, '1'], true);
    }

    /**
     * A subscription with its items and payments in ONE round trip (the result page polls this, and
     * every query to the hosted database costs a network round trip).
     *
     * @return array{0: array, 1: list<array>, 2: list<array>}|null [subscription, items, payments]
     */
    public static function subscriptionWithDetails(string $razorpaySubscriptionId): ?array
    {
        $row = Db::one(
            'SELECT s.*,
               COALESCE((SELECT json_agg(json_build_object(
                   \'shopifyVariantId\', i."shopifyVariantId", \'title\', i."title", \'quantity\', i."quantity", \'unitPricePaise\', i."unitPricePaise"
                 ) ORDER BY i."id") FROM "subscription_item" i WHERE i."subscriptionId" = s."id"), \'[]\') AS "_items",
               COALESCE((SELECT json_agg(row_to_json(p) ORDER BY p."paidAt" NULLS LAST, p."id")
                 FROM "payment" p WHERE p."subscriptionId" = s."id"), \'[]\') AS "_payments"
             FROM "subscription" s WHERE s."razorpaySubscriptionId" = ?',
            [$razorpaySubscriptionId]
        );
        if ($row === null) {
            return null;
        }
        $items = array_map(static fn (array $i): array => [
            'shopifyVariantId' => (string) $i['shopifyVariantId'], 'title' => (string) $i['title'],
            'quantity' => (int) $i['quantity'], 'unitPricePaise' => (int) $i['unitPricePaise'],
        ], json_decode((string) $row['_items'], true) ?: []);
        $payments = array_map(self::payment(...), json_decode((string) $row['_payments'], true) ?: []);
        unset($row['_items'], $row['_payments']);
        return [self::subscription($row), $items, $payments];
    }

    /** "#he 5413" → "HE5413": how a customer types an order name vs how Shopify stores it. */
    public static function orderNameKey(string $name): string
    {
        return strtoupper((string) preg_replace('/[\s#]+/', '', $name));
    }

    /** Payment for a Shopify order name, ignoring #, spaces and capitals ("#1031", "1031", "he5413"). */
    /** The payment whose Shopify order is "HE5413" / "#1031", however the customer typed it. */
    public static function paymentByOrderName(string $orderName): ?array
    {
        return self::payment(Db::one(
            "SELECT * FROM \"payment\" WHERE upper(regexp_replace(\"shopifyOrderName\", '[[:space:]#]+', '', 'g')) = ? ORDER BY \"id\" DESC LIMIT 1",
            [self::orderNameKey($orderName)]
        ));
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
        foreach (['nextChargeAt', 'createdAt', 'updatedAt', 'cancelRequestedAt', 'cancelEffectiveAt'] as $column) {
            $row[$column] = Db::iso($row[$column] ?? null);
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
        foreach (['paidAt', 'createdAt', 'refundedAt', 'orderCancelledAt'] as $column) {
            $row[$column] = Db::iso($row[$column] ?? null);
        }
        return $row;
    }
}
